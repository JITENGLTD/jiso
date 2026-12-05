/// The failure of one API call.
///
/// Every failure of the app is one of these, so that a view never has to
/// look at a raw response. A status of 0 means that the request never
/// reached the server: the phone is offline or the host is unreachable.
class ApiException implements Exception {
  ApiException(
    this.message, {
    this.status = 0,
    this.code = 'UNKNOWN',
    this.details = const <String, dynamic>{},
  });

  final int status;
  final String code;
  final String message;
  final Map<String, dynamic> details;

  /// The request never reached the server.
  bool get isOffline => status == 0;

  /// The access token is missing or expired.
  bool get unauthorized => status == 401;

  /// The account may not do this.
  bool get forbidden => status == 403;

  /// The thing itself does not exist.
  bool get notFound => status == 404 && !notAvailable;

  /// The endpoint is not implemented on this installation.
  bool get notAvailable =>
      code == 'ENDPOINT_NOT_AVAILABLE' || code == 'NOT_AVAILABLE';

  /// The input was refused.
  bool get validation => status == 422;

  /// Too many requests in a short time.
  bool get rateLimited => status == 429;

  /// The account has to accept the terms first.
  bool get termsRequired => code == 'TERMS_REQUIRED';

  /// The feature is switched off for this installation or account.
  bool get featureDisabled => code == 'FEATURE_DISABLED';

  /// The field errors of a validation failure.
  Map<String, dynamic> get fields {
    final Object? raw = details['fields'];
    if (raw is Map<String, dynamic>) return raw;
    if (raw is Map) return Map<String, dynamic>.from(raw);
    return const <String, dynamic>{};
  }

  /// The feature flag of a FEATURE_DISABLED failure.
  String get feature {
    final Object? raw = details['feature'];
    return raw is String ? raw : '';
  }

  @override
  String toString() => message;
}
