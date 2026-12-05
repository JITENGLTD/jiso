import 'dart:async';

import 'package:flutter_webrtc/flutter_webrtc.dart';

import '../../data/api/api_exception.dart';
import '../../data/api/calls_api.dart';

/// The state of a call.
enum CallState { idle, calling, ringing, connected, ended, failed }

/// A call of this device.
///
/// The protocol is the one of the web client: one call is one record and
/// one room, both sides meet in the room and exchange their offers,
/// answers and candidates through the server. Nothing but the room code
/// is needed to join a call, so a link to a call works from anywhere.
class CallService {
  CallService({required CallsApi api}) : _api = api;

  final CallsApi _api;

  RTCPeerConnection? _peer;
  MediaStream? _localStream;
  Timer? _pollTimer;
  String? _code;
  int _lastSignalId = 0;
  bool _offered = false;
  bool _isCallee = false;

  final StreamController<CallState> _states =
      StreamController<CallState>.broadcast();
  final StreamController<MediaStream?> _remoteStreams =
      StreamController<MediaStream?>.broadcast();

  /// The state of the call.
  Stream<CallState> get states => _states.stream;

  /// The stream of the other side.
  Stream<MediaStream?> get remoteStreams => _remoteStreams.stream;

  /// The stream of this phone.
  MediaStream? get localStream => _localStream;

  /// The code of the room.
  String? get code => _code;

  CallState _state = CallState.idle;

  /// The state of the call right now.
  CallState get state => _state;

  void _setState(CallState state) {
    _state = state;
    if (!_states.isClosed) _states.add(state);
  }

  /// Starts a call and returns the code of the room.
  Future<String> start({
    required int calleeId,
    required int conversationId,
    String kind = 'video',
  }) async {
    final String code = await _api.start(
      calleeId: calleeId,
      conversationId: conversationId,
      type: kind,
    );
    if (code.isEmpty) {
      _setState(CallState.failed);
      return '';
    }
    _code = code;
    _isCallee = false;
    await _enter(code);
    _setState(CallState.calling);
    return code;
  }

  /// Joins a call that somebody else started.
  Future<void> join(String code) async {
    _code = code;
    _isCallee = true;
    await _enter(code);
    _setState(CallState.ringing);
  }

  Future<void> _enter(String code) async {
    await _api.join(code);
    await _openMedia();
    await _openPeer();
    _pollTimer?.cancel();
    _pollTimer = Timer.periodic(const Duration(seconds: 2), (Timer timer) {
      unawaited(_poll());
    });
  }

  Future<void> _openMedia() async {
    try {
      _localStream = await navigator.mediaDevices.getUserMedia(<String, dynamic>{
        'audio': true,
        'video': kind == 'audio'
            ? false
            : <String, dynamic>{'facingMode': 'user', 'width': 1280, 'height': 720},
      });
    } catch (_) {
      _localStream = null;
    }
  }

  Future<void> _openPeer() async {
    List<Map<String, dynamic>> servers = <Map<String, dynamic>>[];
    try {
      servers = await _api.iceConfig();
    } on ApiException {
      servers = <Map<String, dynamic>>[
        <String, dynamic>{'urls': 'stun:stun.l.google.com:19302'},
      ];
    }
    final RTCPeerConnection peer = await createPeerConnection(
      <String, dynamic>{'iceServers': servers},
    );
    _peer = peer;

    peer.onIceCandidate = (RTCIceCandidate candidate) {
      unawaited(_signal('candidate', <String, dynamic>{
        'candidate': candidate.candidate,
        'sdpMid': candidate.sdpMid,
        'sdpMLineIndex': candidate.sdpMLineIndex,
      }));
    };

    peer.onTrack = (RTCTrackEvent event) {
      final MediaStream stream = event.streams.isNotEmpty
          ? event.streams.first
          : MediaStream(<MediaStreamTrack>[event.track]);
      if (!_remoteStreams.isClosed) _remoteStreams.add(stream);
    };

    peer.onIceConnectionState = (RTCIceConnectionState state) {
      if (state == RTCIceConnectionState.RTCIceConnectionStateConnected) {
        _setState(CallState.connected);
      }
      if (state == RTCIceConnectionState.RTCIceConnectionStateFailed) {
        _setState(CallState.failed);
      }
      if (state == RTCIceConnectionState.RTCIceConnectionStateDisconnected) {
        _setState(CallState.ended);
      }
    };

    final MediaStream? stream = _localStream;
    if (stream != null) {
      for (final MediaStreamTrack track in stream.getTracks()) {
        await peer.addTrack(track, stream);
      }
    }
  }

  /// The kind of the media, read from the local stream.
  bool get kind {
    final MediaStream? stream = _localStream;
    if (stream == null) return false;
    return stream.getVideoTracks().isNotEmpty;
  }

  Future<void> _poll() async {
    final String? code = _code;
    if (code == null) return;
    try {
      final List<CallSignal> signals = await _api.signals(code, sinceId: _lastSignalId);
      for (final CallSignal signal in signals) {
        _lastSignalId = signal.id > _lastSignalId ? signal.id : _lastSignalId;
        await _handle(signal);
      }

      final CallRoom room = await _api.room(code);
      if (room.isEnded) {
        _setState(CallState.ended);
        await _teardown(notifyServer: false);
        return;
      }
      if (!_isCallee && !_offered && _peerJoined(room)) {
        _offered = true;
        await _sendOffer();
      }
    } on ApiException {
      // The next round tries again.
    }
  }

  bool _peerJoined(CallRoom room) {
    // The room tells the caller that the other side is there.
    return room.status == 'active' || room.status == 'connected';
  }

  Future<void> _handle(CallSignal signal) async {
    final RTCPeerConnection? peer = _peer;
    if (peer == null) return;
    switch (signal.type) {
      case 'offer':
        final RTCSessionDescription offer = RTCSessionDescription(
          signal.payload['sdp']?.toString() ?? '',
          signal.payload['type']?.toString() ?? 'offer',
        );
        await peer.setRemoteDescription(offer);
        final RTCSessionDescription answer = await peer.createAnswer();
        await peer.setLocalDescription(answer);
        await _signal('answer', <String, dynamic>{
          'sdp': answer.sdp,
          'type': answer.type,
        });
        break;
      case 'answer':
        final RTCSessionDescription answer = RTCSessionDescription(
          signal.payload['sdp']?.toString() ?? '',
          signal.payload['type']?.toString() ?? 'answer',
        );
        await peer.setRemoteDescription(answer);
        break;
      case 'candidate':
        final String? candidate = signal.payload['candidate']?.toString();
        if (candidate == null || candidate.isEmpty) return;
        try {
          await peer.addCandidate(RTCIceCandidate(
            candidate,
            signal.payload['sdpMid']?.toString(),
            signal.payload['sdpMLineIndex']?.toString(),
          ));
        } catch (_) {
          // A candidate that does not fit is dropped.
        }
        break;
      case 'bye':
        _setState(CallState.ended);
        await _teardown(notifyServer: false);
        break;
      default:
        break;
    }
  }

  Future<void> _sendOffer() async {
    final RTCPeerConnection? peer = _peer;
    if (peer == null) return;
    final RTCSessionDescription offer = await peer.createOffer();
    await peer.setLocalDescription(offer);
    await _signal('offer', <String, dynamic>{
      'sdp': offer.sdp,
      'type': offer.type,
    });
  }

  Future<void> _signal(String type, Map<String, dynamic> payload) async {
    final String? code = _code;
    if (code == null) return;
    try {
      await _api.signal(code, type, payload);
    } on ApiException {
      // A lost signal is not fatal; the room is polled again.
    }
  }

  /// Turns the camera on or off.
  Future<void> setCamera(bool on) async {
    final MediaStream? stream = _localStream;
    if (stream == null) return;
    for (final MediaStreamTrack track in stream.getVideoTracks()) {
      await track.enabled = on;
    }
  }

  /// Turns the microphone on or off.
  Future<void> setMicrophone(bool on) async {
    final MediaStream? stream = _localStream;
    if (stream == null) return;
    for (final MediaStreamTrack track in stream.getAudioTracks()) {
      await track.enabled = on;
    }
  }

  /// Switches the camera between the front and the back one.
  Future<void> switchCamera() async {
    final MediaStream? stream = _localStream;
    if (stream == null) return;
    final List<MediaStreamTrack> tracks = stream.getVideoTracks();
    if (tracks.isEmpty) return;
    final HelperSwitchCamera switchCamera = HelperSwitchCamera(tracks.first);
    await switchCamera.switchCamera();
  }

  /// Ends the call.
  Future<void> hangUp() async {
    final String? code = _code;
    if (code != null) {
      try {
        await _api.signal(code, 'bye', <String, dynamic>{'reason': 'hangup'});
        await _api.end(code, reason: 'hangup');
      } on ApiException {
        // The room may already be gone.
      }
    }
    await _teardown(notifyServer: false);
    _setState(CallState.ended);
  }

  /// Refuses a call.
  Future<void> decline() async {
    final String? code = _code;
    if (code != null) {
      try {
        await _api.end(code, reason: 'declined');
      } on ApiException {
        // The room may already be gone.
      }
    }
    await _teardown(notifyServer: false);
    _setState(CallState.ended);
  }

  Future<void> _teardown({bool notifyServer = true}) async {
    _pollTimer?.cancel();
    _pollTimer = null;
    final MediaStream? stream = _localStream;
    if (stream != null) {
      for (final MediaStreamTrack track in stream.getTracks()) {
        await track.stop();
      }
    }
    _localStream = null;
    await _peer?.close();
    _peer = null;
  }

  void dispose() {
    _pollTimer?.cancel();
    _states.close();
    _remoteStreams.close();
  }
}
