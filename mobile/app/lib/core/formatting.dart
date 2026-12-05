import 'package:intl/intl.dart';

/// Small helpers that keep the time and the money in one place.
class Fmt {
  const Fmt._();

  static final DateFormat _day = DateFormat('d MMM');
  static final DateFormat _dayTime = DateFormat('d MMM, HH:mm');
  static final DateFormat _time = DateFormat('HH:mm');
  static final DateFormat _weekdayTime = DateFormat('EEE, HH:mm');

  /// The label of a timestamp in a chat list.
  static String chatStamp(DateTime? value) {
    if (value == null) return '';
    final DateTime now = DateTime.now();
    final DateTime local = value.toLocal();
    final Duration diff = now.difference(local);
    if (diff.inMinutes < 1) return 'now';
    if (diff.inHours < 24 && local.day == now.day) return _time.format(local);
    if (diff.inDays < 7) return _weekdayTime.format(local);
    if (local.year == now.year) return _day.format(local);
    return DateFormat('d MMM yyyy').format(local);
  }

  /// The label of a timestamp inside a conversation.
  static String messageStamp(DateTime? value) {
    if (value == null) return '';
    final DateTime now = DateTime.now();
    final DateTime local = value.toLocal();
    if (local.day == now.day) return _time.format(local);
    return _dayTime.format(local);
  }

  /// The label that separates the days inside a conversation.
  static String daySeparator(DateTime value) {
    final DateTime local = value.toLocal();
    final DateTime now = DateTime.now();
    if (local.year == now.year && local.month == now.month && local.day == now.day) {
      return 'Today';
    }
    final DateTime yesterday = now.subtract(const Duration(days: 1));
    if (local.year == yesterday.year && local.month == yesterday.month && local.day == yesterday.day) {
      return 'Yesterday';
    }
    if (local.year == now.year) return _day.format(local);
    return DateFormat('d MMM yyyy').format(local);
  }

  /// The label of a duration in seconds, as a call log shows it.
  static String duration(int seconds) {
    final int minutes = seconds ~/ 60;
    final int rest = seconds % 60;
    if (minutes == 0) return rest.toString() + 's';
    return minutes.toString() + 'm ' + rest.toString().padLeft(2, '0') + 's';
  }

  /// The label of a sum of coins.
  static String coins(num value) {
    final String text = value == value.roundToDouble()
        ? value.round().toString()
        : value.toStringAsFixed(2);
    return text + ' coins';
  }

  /// Parses the timestamps of the API. The backend writes both a Unix
  /// timestamp and an ISO string, and the order of the two depends on the
  /// endpoint, so both are understood.
  static DateTime? parse(Object? value) {
    if (value == null) return null;
    if (value is int) {
      return DateTime.fromMillisecondsSinceEpoch(value < 100000000000 ? value * 1000 : value);
    }
    if (value is double) {
      return DateTime.fromMillisecondsSinceEpoch(value < 100000000000 ? value * 1000 : value.toInt());
    }
    if (value is String) {
      final String text = value.trim();
      if (text.isEmpty) return null;
      final int? number = int.tryParse(text);
      if (number != null) return parse(number);
      try {
        return DateTime.parse(text.replaceFirst(' ', 'T'));
      } catch (_) {
        return null;
      }
    }
    return null;
  }
}
