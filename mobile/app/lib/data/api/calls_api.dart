import '../models.dart';
import 'api_client.dart';
import 'api_exception.dart';

/// One signal of a call.
class CallSignal {
  const CallSignal({
    required this.id,
    required this.type,
    required this.payload,
  });

  final int id;
  final String type;
  final Map<String, dynamic> payload;

  factory CallSignal.fromJson(Map<String, dynamic> json) {
    final Object? raw = json['payload'];
    return CallSignal(
      id: Json.asInt(json['id']),
      type: Json.asString(json['type']),
      payload:
          raw is Map ? Map<String, dynamic>.from(raw) : const <String, dynamic>{},
    );
  }
}

/// The state of a room.
class CallRoom {
  const CallRoom({
    this.code = '',
    this.status = '',
    this.endReason = '',
    this.role = 'caller',
    this.peerId = 0,
  });

  final String code;
  final String status;
  final String endReason;
  final String role;
  final int peerId;

  bool get isEnded => status == 'ended';
  bool get isCallee => role == 'callee';

  factory CallRoom.fromJson(Map<String, dynamic> json) {
    return CallRoom(
      code: Json.asString(Json.pick(json, 'code', 'room_code')),
      status: Json.asString(json['status']),
      endReason: Json.asString(Json.pick(json, 'end_reason', 'reason')),
      role: Json.asString(json['role'], 'caller'),
      peerId: Json.asInt(Json.pick(json, 'peer_id', 'other_user_id')),
    );
  }
}

/// The endpoints of the calls.
///
/// The same protocol as the web client: one call is one record and one
/// room, both sides meet in the room and exchange their signals through
/// the server.
class CallsApi {
  CallsApi(this._api);

  final ApiClient _api;

  /// Starts a call and returns the code of the room.
  Future<String> start({
    required int calleeId,
    required int conversationId,
    String type = 'video',
  }) async {
    final ApiResponse response = await _api.post(
      '/calls',
      <String, dynamic>{
        'type': type,
        'callee_id': calleeId,
        'conversation_id': conversationId,
      },
    );
    final Map<String, dynamic> data = response.map;
    final String code = data['room_code']?.toString() ??
        data['webrtc_room_id']?.toString() ??
        '';
    if (code.isNotEmpty) return code;
    final Object? call = data['call'];
    if (call is Map) {
      return Map<String, dynamic>.from(call)['room_code']?.toString() ?? '';
    }
    return '';
  }

  /// The calls that are waiting for this account.
  Future<List<Map<String, dynamic>>> incoming() async {
    final ApiResponse response = await _api.get('/calls/incoming');
    return _list(response.items);
  }

  /// The call log.
  Future<List<CallRecord>> history({int limit = 50}) async {
    final ApiResponse response =
        await _api.get('/calls/history', query: <String, dynamic>{'limit': limit});
    return response.items
        .whereType<Map>()
        .map((Map item) => CallRecord.fromJson(Map<String, dynamic>.from(item)))
        .toList();
  }

  /// The state of a room.
  Future<CallRoom> room(String code) async {
    final ApiResponse response = await _api.get('/rooms/$code');
    return CallRoom.fromJson(response.map);
  }

  /// Joins a room.
  Future<void> join(String code) async {
    await _api.post('/rooms/$code/join', <String, dynamic>{});
  }

  /// Sends a signal: offer, answer, candidate or bye.
  Future<void> signal(String code, String type, Map<String, dynamic> payload) async {
    await _api.post(
      '/rooms/$code/signal',
      <String, dynamic>{'type': type, 'payload': payload},
    );
  }

  /// The signals that arrived since the last one.
  Future<List<CallSignal>> signals(String code, {int? sinceId}) async {
    final ApiResponse response = await _api.get(
      '/rooms/$code/signals',
      query: <String, dynamic>{
        if (sinceId != null && sinceId > 0) 'since_id': sinceId,
      },
    );
    return response.items
        .whereType<Map>()
        .map((Map item) => CallSignal.fromJson(Map<String, dynamic>.from(item)))
        .toList();
  }

  /// Ends a call.
  Future<void> end(String code, {String reason = 'hangup'}) async {
    await _api.post('/rooms/$code/end', <String, dynamic>{'reason': reason});
  }

  /// The ICE servers of the installation.
  Future<List<Map<String, dynamic>>> iceConfig() async {
    final ApiResponse response = await _api.get('/ice-config');
    final Object? raw = response.map['iceServers'] ??
        response.map['ice_servers'] ??
        response.map['servers'];
    if (raw is List) return _list(raw);
    return <Map<String, dynamic>>[
      <String, dynamic>{'urls': 'stun:stun.l.google.com:19302'},
    ];
  }

  List<Map<String, dynamic>> _list(Object? raw) {
    if (raw is! List) return const <Map<String, dynamic>>[];
    final List<Map<String, dynamic>> out = <Map<String, dynamic>>[];
    for (final Object? entry in raw) {
      if (entry is Map) out.add(Map<String, dynamic>.from(entry));
    }
    return out;
  }
}
