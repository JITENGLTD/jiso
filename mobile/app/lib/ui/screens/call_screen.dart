import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:flutter_webrtc/flutter_webrtc.dart';

import '../../app_services.dart';
import '../../core/theme.dart';
import '../../features/calls/call_service.dart';

/// A call that is running.
class CallScreen extends StatefulWidget {
  const CallScreen({super.key, required this.roomCode});

  final String roomCode;

  @override
  State<CallScreen> createState() => _CallScreenState();
}

class _CallScreenState extends State<CallScreen> {
  final RTCVideoRenderer _remote = RTCVideoRenderer();
  final RTCVideoRenderer _local = RTCVideoRenderer();
  MediaStream? _remoteStream;
  bool _camera = true;
  bool _microphone = true;
  bool _joined = false;

  @override
  void initState() {
    super.initState();
    _remote.initialize();
    _local.initialize();
    WidgetsBinding.instance.addPostFrameCallback((_) => _join());
  }

  Future<void> _join() async {
    final CallService service = context.read<AppServices>().callService;
    service.remoteStreams.listen((MediaStream? stream) {
      if (!mounted) return;
      setState(() => _remoteStream = stream);
    });
    try {
      await service.join(widget.roomCode);
      if (!mounted) return;
      setState(() => _joined = true);
    } catch (_) {
      if (!mounted) return;
      setState(() => _joined = false);
    }
  }

  @override
  void dispose() {
    _remote.dispose();
    _local.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final CallService service = context.read<AppServices>().callService;
    return Scaffold(
      backgroundColor: const Color(0xFF12070E),
      body: Stack(
        children: <Widget>[
          Positioned.fill(
            child: _remoteStream == null
                ? Center(
                    child: Column(
                      mainAxisSize: MainAxisSize.min,
                      children: <Widget>[
                        const Icon(
                          Icons.videocam_outlined,
                          color: Colors.white70,
                          size: 52,
                        ),
                        const SizedBox(height: 12),
                        Text(
                          _joined ? 'Calling...' : 'Joining the call...',
                          style: const TextStyle(color: Colors.white70),
                        ),
                      ],
                    ),
                  )
                : RTCVideoView(
                    _remote,
                    objectFit: RTCVideoViewObjectFit.RTCVideoViewObjectFitCover,
                  ),
          ),
          Positioned(
            right: 16,
            top: 60,
            child: Container(
              width: 92,
              height: 132,
              decoration: BoxDecoration(
                color: const Color(0xFF22101A),
                borderRadius: BorderRadius.circular(12),
              ),
              clipBehavior: Clip.antiAlias,
              child: service.localStream == null
                  ? const SizedBox.shrink()
                  : RTCVideoView(
                      _local,
                      objectFit: RTCVideoViewObjectFit.RTCVideoViewObjectFitCover,
                    ),
            ),
          ),
          Positioned(
            left: 0,
            right: 0,
            bottom: 0,
            child: SafeArea(
              child: Padding(
                padding: const EdgeInsets.symmetric(horizontal: 24, vertical: 18),
                child: Row(
                  mainAxisAlignment: MainAxisAlignment.spaceEvenly,
                  children: <Widget>[
                    _CallButton(
                      icon: _microphone ? Icons.mic : Icons.mic_off,
                      label: 'Microphone',
                      onTap: () {
                        setState(() => _microphone = !_microphone);
                        service.setMicrophone(_microphone);
                      },
                    ),
                    _CallButton(
                      icon: _camera ? Icons.videocam : Icons.videocam_off,
                      label: 'Camera',
                      onTap: () {
                        setState(() => _camera = !_camera);
                        service.setCamera(_camera);
                      },
                    ),
                    _CallButton(
                      icon: Icons.switch_camera_outlined,
                      label: 'Switch',
                      onTap: service.switchCamera,
                    ),
                    _CallButton(
                      icon: Icons.call_end,
                      label: 'End',
                      danger: true,
                      onTap: () async {
                        await service.hangUp();
                        if (mounted) Navigator.of(context).pop();
                      },
                    ),
                  ],
                ),
              ),
            ),
          ),
        ],
      ),
    );
  }
}

/// One button of the call.
class _CallButton extends StatelessWidget {
  const _CallButton({
    required this.icon,
    required this.label,
    required this.onTap,
    this.danger = false,
  });

  final IconData icon;
  final String label;
  final Future<void> Function() onTap;
  final bool danger;

  @override
  Widget build(BuildContext context) {
    return Column(
      mainAxisSize: MainAxisSize.min,
      children: <Widget>[
        IconButton(
          onPressed: onTap,
          icon: Icon(icon, color: Colors.white),
          style: IconButton.styleFrom(
            backgroundColor: danger ? JiSoColors.danger : Colors.white24,
            minimumSize: const Size(56, 56),
          ),
        ),
        const SizedBox(height: 4),
        Text(label, style: const TextStyle(color: Colors.white70, fontSize: 11)),
      ],
    );
  }
}
