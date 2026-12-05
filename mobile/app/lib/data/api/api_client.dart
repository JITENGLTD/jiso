import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:http/http.dart' as http;

import '../../core/config.dart';
import '../local/preferences.dart';
import '../local/secure_store.dart';
import 'api_exception.dart';

/// The answer of the API.
///
/// The backend answers with one envelope:
///
///     { "ok": true,  "data": {...}, "meta": {...} }
///     { "ok": false, "error": { "code": "...", "message": "...", "details": {} } }
///
/// The same envelope is used by the web client, so both speak to the same
/// server without a translation layer.
class ApiResponse {
  const ApiResponse({
    this.data,
    this.meta = const <String, dynamic>{},
  });

  final Object? data;
  final Map<String, dynamic> meta;

  /// The body as a map. Empty when the endpoint answered with a list.
  Map<String, dynamic> get map {
    if (data is Map) return Map<String, dynamic>.from(data as Map);
    return <String, dynamic>{};
  }

  /// The items of a list, whether the endpoint answered with a bare list
  /// or with an object that carries an "items" key.
  List<dynamic> get items {
    if (data is List) return List<dynamic>.from(data as List);
    final Object? raw = map['items'];
    if (raw is List) return List<dynamic>.from(raw);
    return const <dynamic>[];
  }

  /// The id of the newest row of a paged collection.
  int? get lastId {
    final Object? raw = meta['last_id'];
    if (raw is int) return raw;
    if (raw is num) return raw.toInt();
    if (raw is String) return int.tryParse(raw);
    return null;
  }
}

/// The client of the JSON API.
///
/// It owns the bearer token, the refresh handshake and the mapping of the
/// HTTP failures onto ApiException, so that no view ever looks at a raw
/// response.
class ApiClient {
  ApiClient({
    http.Client? httpClient,
    SecureStore? store,
    Preferences? preferences,
    String? baseUrl,
  })  : _http = httpClient ?? http.Client(),
        _store = store ?? SecureStore(),
        _preferences = preferences ?? Preferences(),
        _baseUrl = baseUrl ?? AppConfig.apiBaseUrl;

  final http.Client _http;
  final SecureStore _store;
  final Preferences _preferences;
  final String _baseUrl;

  String? _accessToken;
  String? _refreshToken;
  Future<bool>? _refreshFuture;

  final StreamController<ApiException> _failures =
      StreamController<ApiException>.broadcast();

  /// The failures that ended the session, so that the app can go back to
  /// the sign-in screen.
  Stream<ApiException> get failures => _failures.stream;

  /// Reads the session of a previous run from the keychain.
  Future<void> restore() async {
    _accessToken = await _store.readAccessToken();
    _refreshToken = await _store.readRefreshToken();
  }

  /// True when there is a session that can be used.
  bool get hasSession => (_accessToken ?? '').isNotEmpty;

  String? get accessToken => _accessToken;

  /// Keeps the tokens of a successful sign-in.
  Future<void> setTokens({
    required String accessToken,
    String? refreshToken,
  }) async {
    _accessToken = accessToken;
    _refreshToken = refreshToken;
    await _store.writeTokens(
      accessToken: accessToken,
      refreshToken: refreshToken,
    );
  }

  /// Forgets the session.
  Future<void> clearTokens() async {
    _accessToken = null;
    _refreshToken = null;
    await _store.clear();
  }

  Uri _uri(String path, Map<String, dynamic>? query) {
    final Uri base = Uri.parse(_baseUrl);
    final String prefix = base.path.endsWith('/')
        ? base.path.substring(0, base.path.length - 1)
        : base.path;
    final Map<String, String> values = <String, String>{};
    query?.forEach((String key, Object? value) {
      if (value == null) return;
      if (value is List) {
        for (final Object? entry in value) {
          if (entry == null) continue;
          values[key + '[]'] = entry.toString();
        }
        return;
      }
      final String text = value.toString();
      if (text.isEmpty) return;
      values[key] = text;
    });
    return base.replace(
      path: prefix + (path.startsWith('/') ? path : '/' + path),
      queryParameters: values.isEmpty ? null : values,
    );
  }

  Future<ApiResponse> get(String path, {Map<String, dynamic>? query}) =>
      request('GET', path, query: query);

  Future<ApiResponse> post(String path, [Object? body]) =>
      request('POST', path, body: body);

  Future<ApiResponse> put(String path, [Object? body]) =>
      request('PUT', path, body: body);

  Future<ApiResponse> patch(String path, [Object? body]) =>
      request('PATCH', path, body: body);

  Future<ApiResponse> delete(String path, {Map<String, dynamic>? query}) =>
      request('DELETE', path, query: query);

  /// Sends a file to an endpoint that takes multipart form data.
  Future<ApiResponse> upload(
    String path,
    String filePath, {
    Map<String, String>? fields,
    String fieldName = 'file',
  }) async {
    final Uri uri = _uri(path, null);
    final http.MultipartRequest request = http.MultipartRequest('POST', uri);
    final String? token = _accessToken;
    if (token != null && token.isNotEmpty) {
      request.headers['Authorization'] = 'Bearer ' + token;
    }
    request.headers['Accept'] = 'application/json';
    fields?.forEach((String key, String value) {
      request.fields[key] = value;
    });
    request.files.add(
      await http.MultipartFile.fromPath(fieldName, filePath),
    );
    try {
      final http.StreamedResponse streamed = await request.send().timeout(
            Duration(seconds: AppConfig.requestTimeoutSeconds),
          );
      final http.Response response = await http.Response.fromStream(streamed);
      return _read(response);
    } on SocketException catch (error) {
      throw _offline(error);
    } on http.ClientException catch (error) {
      throw _offline(error);
    } on TimeoutException catch (error) {
      throw _offline(error);
    }
  }

  /// Performs one call and returns the answer of the envelope.
  Future<ApiResponse> request(
    String method,
    String path, {
    Map<String, dynamic>? query,
    Object? body,
    bool retry = true,
    bool authenticated = true,
  }) async {
    final Uri uri = _uri(path, query);
    final Map<String, String> headers = <String, String>{
      'Accept': 'application/json',
    };
    String? payload;
    if (body != null) {
      headers['Content-Type'] = 'application/json';
      payload = jsonEncode(body);
    }
    final String? token = _accessToken;
    if (authenticated && token != null && token.isNotEmpty) {
      headers['Authorization'] = 'Bearer ' + token;
    }

    http.Response response;
    try {
      final http.Request request = http.Request(method, uri)..headers.addAll(headers);
      if (payload != null) {
        request.body = payload;
      }
      final http.StreamedResponse streamed = await _http.send(request).timeout(
            Duration(seconds: AppConfig.requestTimeoutSeconds),
          );
      response = await http.Response.fromStream(streamed);
    } on SocketException catch (error) {
      throw _offline(error);
    } on http.ClientException catch (error) {
      throw _offline(error);
    } on TimeoutException catch (error) {
      throw _offline(error);
    } on FormatException catch (error) {
      throw _offline(error);
    }

    final ApiResponse parsed = _read(response);

    if (response.statusCode == 401 && authenticated && retry) {
      final bool refreshed = await _refresh();
      if (refreshed) {
        return request(
          method,
          path,
          query: query,
          body: body,
          retry: false,
          authenticated: authenticated,
        );
      }
      await clearTokens();
      _failures.add(
        ApiException(
          'Your session has expired. Please sign in again.',
          status: 401,
          code: 'SESSION_EXPIRED',
        ),
      );
    }

    return parsed;
  }

  ApiResponse _read(http.Response response) {
    Object? envelope;
    if (response.body.isNotEmpty) {
      try {
        envelope = jsonDecode(response.body);
      } catch (_) {
        envelope = null;
      }
    }
    Map<String, dynamic> map = <String, dynamic>{};
    if (envelope is Map) {
      map = Map<String, dynamic>.from(envelope);
    }

    final bool ok = response.statusCode >= 200 && response.statusCode < 300;
    if (ok && (map.isEmpty || map['ok'] != false)) {
      final Object? data = map['data'];
      final Object? rawMeta = map['meta'];
      return ApiResponse(
        data: data,
        meta: rawMeta is Map
            ? Map<String, dynamic>.from(rawMeta)
            : const <String, dynamic>{},
      );
    }

    final Object? rawError = map['error'];
    final Map<String, dynamic> error =
        rawError is Map ? Map<String, dynamic>.from(rawError) : <String, dynamic>{};
    throw ApiException(
      error['message'] as String? ?? _defaultMessage(response.statusCode),
      status: response.statusCode,
      code: error['code'] as String? ?? 'HTTP_' + response.statusCode.toString(),
      details: error,
    );
  }

  ApiException _offline(Object error) {
    return ApiException(
      'You appear to be offline. Reconnect to continue.',
      status: 0,
      code: 'OFFLINE',
      details: <String, dynamic>{'cause': error.toString()},
    );
  }

  String _defaultMessage(int status) {
    if (status == 401) return 'Your session has expired. Please sign in again.';
    if (status == 403) return 'You are not allowed to do that.';
    if (status == 404) return 'That endpoint is not available yet.';
    if (status == 429) return 'You are going a bit fast. Please try again shortly.';
    if (status >= 500) return 'Something went wrong on our side. Please try again.';
    return 'The request could not be completed.';
  }

  /// One refresh handshake at a time, so that parallel calls do not spend
  /// the refresh token more than once.
  Future<bool> _refresh() async {
    final String? refreshToken = _refreshToken;
    if (refreshToken == null || refreshToken.isEmpty) return false;
    if (_refreshFuture != null) return _refreshFuture!;
    _refreshFuture = _doRefresh(refreshToken);
    final bool result = await _refreshFuture!;
    _refreshFuture = null;
    return result;
  }

  Future<bool> _doRefresh(String refreshToken) async {
    try {
      final String deviceId = await _preferences.deviceId();
      final ApiResponse response = await request(
        'POST',
        '/auth/refresh',
        body: <String, dynamic>{
          'refresh_token': refreshToken,
          'device_id': deviceId,
        },
        retry: false,
        authenticated: false,
      );
      final Object? raw = response.map['tokens'];
      if (raw is! Map) return false;
      final String access = raw['access_token'] as String? ?? '';
      if (access.isEmpty) return false;
      final String refresh = raw['refresh_token'] as String? ?? refreshToken;
      await setTokens(accessToken: access, refreshToken: refresh);
      return true;
    } on ApiException {
      return false;
    }
  }

  void dispose() {
    _failures.close();
    _http.close();
  }
}
