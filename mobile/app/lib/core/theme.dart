import 'package:flutter/material.dart';

/// The JiSo colour system.
///
/// The rule that makes it work: the vivid brand magenta is for *fills*
/// (buttons, active tabs, the brand square), while #C4006B carries every
/// piece of brand *text* and every link, because white on #FC037F is only
/// 3.85:1. The dark theme is a plum - the brand colour taken down to
/// near-black - and never the grey of the app this product replaced.
class JiSoColors {
  const JiSoColors._();

  // Brand.
  static const Color accent = Color(0xFFFC037F);
  static const Color accentHover = Color(0xFFE6006F);
  static const Color accentInk = Color(0xFFC4006B);
  static const Color accentSoft = Color(0xFFFFE6F2);

  // Dark theme.
  static const Color darkAccent = Color(0xFFFF3D93);
  static const Color darkAccentHover = Color(0xFFFF6CAB);
  static const Color darkAccentInk = Color(0xFFFF6CAB);
  static const Color darkAccentSoft = Color(0xFF3A0D26);
  static const Color darkAccentContrast = Color(0xFF2A001A);

  // Meaning.
  static const Color danger = Color(0xFFD32F2F);
  static const Color dangerSoft = Color(0xFFFDEAEA);
  static const Color warning = Color(0xFF8A6100);
  static const Color warningSoft = Color(0xFFFDF1D6);
  static const Color success = Color(0xFF167A3C);
  static const Color successSoft = Color(0xFFDFF3E5);
  static const Color shield = Color(0xFF15803D);
  static const Color shieldSoft = Color(0xFFDCF3E4);
}

/// The surfaces of the light theme.
class JiSoSurfaces {
  const JiSoSurfaces._();

  static const Color bg = Color(0xFFF0F2F5);
  static const Color surface = Color(0xFFFFFFFF);
  static const Color surface2 = Color(0xFFF7F8FA);
  static const Color surface3 = Color(0xFFECEEF1);
  static const Color elevated = Color(0xFFFFFFFF);
  static const Color text = Color(0xFF10151C);
  static const Color textMuted = Color(0xFF5B6674);
  static const Color textFaint = Color(0xFF8B95A3);
  static const Color border = Color(0xFFDFE3E8);
  static const Color borderStrong = Color(0xFFC8CED6);
  static const Color bubbleIn = Color(0xFFFFFFFF);
  static const Color bubbleOut = Color(0xFFFFE6F2);
}

/// The surfaces of the dark theme.
class JiSoDarkSurfaces {
  const JiSoDarkSurfaces._();

  static const Color bg = Color(0xFF12070E);
  static const Color surface = Color(0xFF1C0D16);
  static const Color surface2 = Color(0xFF26121E);
  static const Color surface3 = Color(0xFF331A26);
  static const Color elevated = Color(0xFF22101A);
  static const Color text = Color(0xFFF7EEF3);
  static const Color textMuted = Color(0xFFC3A7B7);
  static const Color textFaint = Color(0xFF9A7D8D);
  static const Color border = Color(0xFF3A1F2D);
  static const Color borderStrong = Color(0xFF4D2B3C);
  static const Color bubbleIn = Color(0xFF26121E);
  static const Color bubbleOut = Color(0xFF4A0F2C);
}

/// The theme of the app.
class JiSoTheme {
  const JiSoTheme._();

  static ThemeData light() {
    return _build(
      brightness: Brightness.light,
      background: JiSoSurfaces.bg,
      surface: JiSoSurfaces.surface,
      surface2: JiSoSurfaces.surface2,
      surface3: JiSoSurfaces.surface3,
      elevated: JiSoSurfaces.elevated,
      text: JiSoSurfaces.text,
      textMuted: JiSoSurfaces.textMuted,
      textFaint: JiSoSurfaces.textFaint,
      border: JiSoSurfaces.border,
      borderStrong: JiSoSurfaces.borderStrong,
      accent: JiSoColors.accent,
      accentHover: JiSoColors.accentHover,
      accentInk: JiSoColors.accentInk,
      accentSoft: JiSoColors.accentSoft,
      accentContrast: Colors.white,
      bubbleIn: JiSoSurfaces.bubbleIn,
      bubbleOut: JiSoSurfaces.bubbleOut,
      danger: JiSoColors.danger,
      dangerSoft: JiSoColors.dangerSoft,
      warning: JiSoColors.warning,
      warningSoft: JiSoColors.warningSoft,
      success: JiSoColors.success,
      successSoft: JiSoColors.successSoft,
      shield: JiSoColors.shield,
      shieldSoft: JiSoColors.shieldSoft,
    );
  }

  static ThemeData dark() {
    return _build(
      brightness: Brightness.dark,
      background: JiSoDarkSurfaces.bg,
      surface: JiSoDarkSurfaces.surface,
      surface2: JiSoDarkSurfaces.surface2,
      surface3: JiSoDarkSurfaces.surface3,
      elevated: JiSoDarkSurfaces.elevated,
      text: JiSoDarkSurfaces.text,
      textMuted: JiSoDarkSurfaces.textMuted,
      textFaint: JiSoDarkSurfaces.textFaint,
      border: JiSoDarkSurfaces.border,
      borderStrong: JiSoDarkSurfaces.borderStrong,
      accent: JiSoColors.darkAccent,
      accentHover: JiSoColors.darkAccentHover,
      accentInk: JiSoColors.darkAccentInk,
      accentSoft: JiSoColors.darkAccentSoft,
      accentContrast: JiSoColors.darkAccentContrast,
      bubbleIn: JiSoDarkSurfaces.bubbleIn,
      bubbleOut: JiSoDarkSurfaces.bubbleOut,
      danger: const Color(0xFFFF6B6B),
      dangerSoft: const Color(0xFF3A1620),
      warning: const Color(0xFFE3B341),
      warningSoft: const Color(0xFF3A2F14),
      success: const Color(0xFF3BA55D),
      successSoft: const Color(0xFF16301F),
      shield: const Color(0xFF4ADE80),
      shieldSoft: const Color(0xFF123524),
    );
  }

  static ThemeData _build({
    required Brightness brightness,
    required Color background,
    required Color surface,
    required Color surface2,
    required Color surface3,
    required Color elevated,
    required Color text,
    required Color textMuted,
    required Color textFaint,
    required Color border,
    required Color borderStrong,
    required Color accent,
    required Color accentHover,
    required Color accentInk,
    required Color accentSoft,
    required Color accentContrast,
    required Color bubbleIn,
    required Color bubbleOut,
    required Color danger,
    required Color dangerSoft,
    required Color warning,
    required Color warningSoft,
    required Color success,
    required Color successSoft,
    required Color shield,
    required Color shieldSoft,
  }) {
    final ColorScheme scheme = ColorScheme(
      brightness: brightness,
      primary: accent,
      onPrimary: accentContrast,
      secondary: accentInk,
      onSecondary: Colors.white,
      error: danger,
      onError: Colors.white,
      surface: surface,
      onSurface: text,
      outline: borderStrong,
      outlineVariant: border,
    );

    final TextTheme textTheme = TextTheme(
      displaySmall: TextStyle(fontSize: 30, fontWeight: FontWeight.w700, color: text),
      headlineSmall: TextStyle(fontSize: 24, fontWeight: FontWeight.w700, color: text),
      titleLarge: TextStyle(fontSize: 20, fontWeight: FontWeight.w700, color: text),
      titleMedium: TextStyle(fontSize: 16, fontWeight: FontWeight.w600, color: text),
      titleSmall: TextStyle(fontSize: 14, fontWeight: FontWeight.w600, color: text),
      bodyLarge: TextStyle(fontSize: 16, height: 1.35, color: text),
      bodyMedium: TextStyle(fontSize: 14, height: 1.35, color: text),
      bodySmall: TextStyle(fontSize: 12.5, color: textMuted),
      labelLarge: TextStyle(fontSize: 14, fontWeight: FontWeight.w600, color: text),
      labelMedium: TextStyle(fontSize: 12, fontWeight: FontWeight.w600, color: textMuted),
      labelSmall: TextStyle(fontSize: 11, color: textFaint),
    );

    return ThemeData(
      useMaterial3: true,
      brightness: brightness,
      colorScheme: scheme,
      scaffoldBackgroundColor: background,
      canvasColor: background,
      dividerColor: border,
      textTheme: textTheme,
      appBarTheme: AppBarTheme(
        backgroundColor: surface,
        foregroundColor: text,
        elevation: 0,
        scrolledUnderElevation: 0.5,
        centerTitle: false,
        titleTextStyle: TextStyle(fontSize: 19, fontWeight: FontWeight.w700, color: text),
      ),
      listTileTheme: ListTileThemeData(iconColor: accentInk, textColor: text),
      inputDecorationTheme: InputDecorationTheme(
        filled: true,
        fillColor: surface2,
        contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 14),
        border: OutlineInputBorder(
          borderRadius: BorderRadius.circular(12),
          borderSide: BorderSide(color: border),
        ),
        enabledBorder: OutlineInputBorder(
          borderRadius: BorderRadius.circular(12),
          borderSide: BorderSide(color: border),
        ),
        focusedBorder: OutlineInputBorder(
          borderRadius: BorderRadius.circular(12),
          borderSide: const BorderSide(color: JiSoColors.accent, width: 1.6),
        ),
        labelStyle: TextStyle(color: textMuted),
        hintStyle: TextStyle(color: textFaint),
      ),
      filledButtonTheme: FilledButtonThemeData(
        style: FilledButton.styleFrom(
          backgroundColor: accent,
          foregroundColor: accentContrast,
          minimumSize: const Size(0, 48),
          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
          textStyle: const TextStyle(fontSize: 15, fontWeight: FontWeight.w600),
        ),
      ),
      outlinedButtonTheme: OutlinedButtonThemeData(
        style: OutlinedButton.styleFrom(
          foregroundColor: accentInk,
          minimumSize: const Size(0, 48),
          side: BorderSide(color: borderStrong),
          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
        ),
      ),
      textButtonTheme: TextButtonThemeData(
        style: TextButton.styleFrom(foregroundColor: accentInk),
      ),
      chipTheme: ChipThemeData(
        backgroundColor: surface2,
        selectedColor: accentSoft,
        labelStyle: TextStyle(color: text, fontSize: 13),
        side: BorderSide(color: border),
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(999)),
      ),
      snackBarTheme: SnackBarThemeData(
        backgroundColor: elevated,
        contentTextStyle: TextStyle(color: text),
        behavior: SnackBarBehavior.floating,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
      ),
      bottomSheetTheme: BottomSheetThemeData(
        backgroundColor: elevated,
        shape: const RoundedRectangleBorder(
          borderRadius: BorderRadius.vertical(top: Radius.circular(20)),
        ),
      ),
      navigationBarTheme: NavigationBarThemeData(
        backgroundColor: surface,
        indicatorColor: accentSoft,
        elevation: 0,
      ),
      dividerTheme: DividerThemeData(color: border, thickness: 1, space: 1),
      extensions: <ThemeExtension<dynamic>>[
        JiSoTokens(
          textMuted: textMuted,
          textFaint: textFaint,
          border: border,
          borderStrong: borderStrong,
          surface2: surface2,
          surface3: surface3,
          accentSoft: accentSoft,
          accentInk: accentInk,
          bubbleIn: bubbleIn,
          bubbleOut: bubbleOut,
          danger: danger,
          dangerSoft: dangerSoft,
          warning: warning,
          warningSoft: warningSoft,
          success: success,
          successSoft: successSoft,
          shield: shield,
          shieldSoft: shieldSoft,
        ),
      ],
    );
  }
}

/// The tokens of the theme that Material does not know about.
class JiSoTokens extends ThemeExtension<JiSoTokens> {
  const JiSoTokens({
    required this.textMuted,
    required this.textFaint,
    required this.border,
    required this.borderStrong,
    required this.surface2,
    required this.surface3,
    required this.accentSoft,
    required this.accentInk,
    required this.bubbleIn,
    required this.bubbleOut,
    required this.danger,
    required this.dangerSoft,
    required this.warning,
    required this.warningSoft,
    required this.success,
    required this.successSoft,
    required this.shield,
    required this.shieldSoft,
  });

  final Color textMuted;
  final Color textFaint;
  final Color border;
  final Color borderStrong;
  final Color surface2;
  final Color surface3;
  final Color accentSoft;
  final Color accentInk;
  final Color bubbleIn;
  final Color bubbleOut;
  final Color danger;
  final Color dangerSoft;
  final Color warning;
  final Color warningSoft;
  final Color success;
  final Color successSoft;
  final Color shield;
  final Color shieldSoft;

  @override
  JiSoTokens copyWith({
    Color? textMuted,
    Color? textFaint,
    Color? border,
    Color? borderStrong,
    Color? surface2,
    Color? surface3,
    Color? accentSoft,
    Color? accentInk,
    Color? bubbleIn,
    Color? bubbleOut,
    Color? danger,
    Color? dangerSoft,
    Color? warning,
    Color? warningSoft,
    Color? success,
    Color? successSoft,
    Color? shield,
    Color? shieldSoft,
  }) {
    return JiSoTokens(
      textMuted: textMuted ?? this.textMuted,
      textFaint: textFaint ?? this.textFaint,
      border: border ?? this.border,
      borderStrong: borderStrong ?? this.borderStrong,
      surface2: surface2 ?? this.surface2,
      surface3: surface3 ?? this.surface3,
      accentSoft: accentSoft ?? this.accentSoft,
      accentInk: accentInk ?? this.accentInk,
      bubbleIn: bubbleIn ?? this.bubbleIn,
      bubbleOut: bubbleOut ?? this.bubbleOut,
      danger: danger ?? this.danger,
      dangerSoft: dangerSoft ?? this.dangerSoft,
      warning: warning ?? this.warning,
      warningSoft: warningSoft ?? this.warningSoft,
      success: success ?? this.success,
      successSoft: successSoft ?? this.successSoft,
      shield: shield ?? this.shield,
      shieldSoft: shieldSoft ?? this.shieldSoft,
    );
  }

  @override
  JiSoTokens lerp(ThemeExtension<JiSoTokens>? other, double t) {
    if (other is! JiSoTokens) return this;
    return JiSoTokens(
      textMuted: Color.lerp(textMuted, other.textMuted, t)!,
      textFaint: Color.lerp(textFaint, other.textFaint, t)!,
      border: Color.lerp(border, other.border, t)!,
      borderStrong: Color.lerp(borderStrong, other.borderStrong, t)!,
      surface2: Color.lerp(surface2, other.surface2, t)!,
      surface3: Color.lerp(surface3, other.surface3, t)!,
      accentSoft: Color.lerp(accentSoft, other.accentSoft, t)!,
      accentInk: Color.lerp(accentInk, other.accentInk, t)!,
      bubbleIn: Color.lerp(bubbleIn, other.bubbleIn, t)!,
      bubbleOut: Color.lerp(bubbleOut, other.bubbleOut, t)!,
      danger: Color.lerp(danger, other.danger, t)!,
      dangerSoft: Color.lerp(dangerSoft, other.dangerSoft, t)!,
      warning: Color.lerp(warning, other.warning, t)!,
      warningSoft: Color.lerp(warningSoft, other.warningSoft, t)!,
      success: Color.lerp(success, other.success, t)!,
      successSoft: Color.lerp(successSoft, other.successSoft, t)!,
      shield: Color.lerp(shield, other.shield, t)!,
      shieldSoft: Color.lerp(shieldSoft, other.shieldSoft, t)!,
    );
  }
}

/// The tokens of the running theme.
extension JiSoThemeContext on BuildContext {
  JiSoTokens get tokens => Theme.of(this).extension<JiSoTokens>()!;
  ColorScheme get scheme => Theme.of(this).colorScheme;
  TextTheme get texts => Theme.of(this).textTheme;
}
