import 'package:flutter/material.dart';

import '../../core/theme.dart';

/// The picture of a contact, with the initial as a fallback.
class Avatar extends StatelessWidget {
  const Avatar({
    super.key,
    required this.name,
    this.url = '',
    this.size = 46,
    this.online = false,
  });

  final String name;
  final String url;
  final double size;
  final bool online;

  @override
  Widget build(BuildContext context) {
    final String initial = name.trim().isEmpty ? '?' : name.trim()[0].toUpperCase();
    return Stack(
      children: <Widget>[
        Container(
          width: size,
          height: size,
          decoration: BoxDecoration(
            color: JiSoColors.accentSoft,
            borderRadius: BorderRadius.circular(size / 3),
          ),
          clipBehavior: Clip.antiAlias,
          child: url.isEmpty
              ? Center(
                  child: Text(
                    initial,
                    style: TextStyle(
                      fontSize: size * 0.42,
                      fontWeight: FontWeight.w700,
                      color: context.tokens.accentInk,
                    ),
                  ),
                )
              : Image.network(
                  url,
                  width: size,
                  height: size,
                  fit: BoxFit.cover,
                  errorBuilder: (BuildContext context, Object error, StackTrace? stack) {
                    return Center(
                      child: Text(
                        initial,
                        style: TextStyle(
                          fontSize: size * 0.42,
                          fontWeight: FontWeight.w700,
                          color: context.tokens.accentInk,
                        ),
                      ),
                    );
                  },
                ),
        ),
        if (online)
          Positioned(
            right: 0,
            bottom: 0,
            child: Container(
              width: size * 0.26,
              height: size * 0.26,
              decoration: BoxDecoration(
                color: JiSoColors.success,
                shape: BoxShape.circle,
                border: Border.all(color: context.scheme.surface, width: 2),
              ),
            ),
          ),
      ],
    );
  }
}
