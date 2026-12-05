import 'package:flutter/foundation.dart';

import '../../data/api/api_exception.dart';
import '../../data/models.dart';
import '../auth/auth_repository.dart';

/// The state of the session.
class AuthController extends ChangeNotifier {
  AuthController(this._repository);

  final AuthRepository _repository;

  Account? _account;
  bool _busy = false;
  bool _restored = false;
  String? _error;
  Map<String, dynamic> _features = <String, dynamic>{};

  /// The account of this device, or null when nobody is signed in.
  Account? get account => _account;

  /// True while the app is talking to the server.
  bool get busy => _busy;

  /// True when the session of the phone was read.
  bool get restored => _restored;

  /// The last failure, if there was one.
  String? get error => _error;

  /// The features that are switched on for this installation.
  Map<String, dynamic> get features => _features;

  /// True when a feature is switched on.
  bool hasFeature(String name) {
    final Object? value = _features[name];
    if (value is bool) return value;
    if (value is Map) {
      final Object? enabled = value['enabled'];
      if (enabled is bool) return enabled;
    }
    return false;
  }

  /// Reads the session of the phone and the account behind it.
  Future<void> restore() async {
    _restored = true;
    try {
      if (!await _repository.hasSession()) {
        notifyListeners();
        return;
      }
      _account = await _repository.me();
      await _loadFeatures();
    } on ApiException catch (error) {
      if (error.unauthorized) {
        await _repository.logout();
        _account = null;
      }
    }
    notifyListeners();
  }

  /// Signs in.
  Future<bool> signIn(String identifier, String password) async {
    _busy = true;
    _error = null;
    notifyListeners();
    try {
      _account = await _repository.login(identifier, password);
      await _loadFeatures();
      _busy = false;
      notifyListeners();
      return true;
    } on ApiException catch (error) {
      _error = error.message;
      _busy = false;
      notifyListeners();
      return false;
    }
  }

  /// Creates an account.
  Future<bool> register({
    required String email,
    required String password,
    String? name,
    String? phone,
    String? username,
  }) async {
    _busy = true;
    _error = null;
    notifyListeners();
    try {
      _account = await _repository.register(
        email: email,
        password: password,
        name: name,
        phone: phone,
        username: username,
      );
      await _loadFeatures();
      _busy = false;
      notifyListeners();
      return true;
    } on ApiException catch (error) {
      _error = error.message;
      _busy = false;
      notifyListeners();
      return false;
    }
  }

  /// Ends the session.
  Future<void> signOut() async {
    await _repository.logout();
    _account = null;
    notifyListeners();
  }

  Future<void> _loadFeatures() async {
    try {
      _features = await _repository.features();
    } on ApiException {
      _features = <String, dynamic>{};
    }
  }
}
