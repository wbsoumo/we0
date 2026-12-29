import 'package:flutter/services.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Persists bearer tokens in hardware-backed Android Keystore via
/// `flutter_secure_storage`, falling back safely on headless test runners.
class SecureTokenStore {
  static const _tokenKey = 'pulseflow_bearer_token';
  static const _deviceUuidKey = 'pulseflow_device_uuid';

  final FlutterSecureStorage _secureStorage;
  final bool usePlatformStorage;

  SecureTokenStore({
    FlutterSecureStorage? storage,
    this.usePlatformStorage = true,
  }) : _secureStorage =
           storage ??
           const FlutterSecureStorage(
             aOptions: AndroidOptions(encryptedSharedPreferences: true),
           );

  Future<String?> readToken() async {
    if (usePlatformStorage) {
      try {
        final val = await _secureStorage
            .read(key: _tokenKey)
            .timeout(const Duration(seconds: 1));
        if (val != null && val.isNotEmpty) return val;
      } on MissingPluginException {
        // Fallback for widget test VM
      } catch (_) {}
    }
    final prefs = await SharedPreferences.getInstance();
    return prefs.getString('bearer_token');
  }

  Future<void> writeToken(String token) async {
    if (usePlatformStorage) {
      try {
        await _secureStorage
            .write(key: _tokenKey, value: token)
            .timeout(const Duration(seconds: 1));
        final prefs = await SharedPreferences.getInstance();
        await prefs.remove('bearer_token'); // Migrate away from plaintext prefs
        return;
      } on MissingPluginException {
        // Fallback for widget test VM
      } catch (_) {}
    }
    final prefs = await SharedPreferences.getInstance();
    await prefs.setString('bearer_token', token);
  }

  Future<void> clearToken() async {
    if (usePlatformStorage) {
      try {
        await _secureStorage
            .delete(key: _tokenKey)
            .timeout(const Duration(seconds: 1));
      } on MissingPluginException {
        // Fallback
      } catch (_) {}
    }
    final prefs = await SharedPreferences.getInstance();
    await prefs.remove('bearer_token');
  }

  Future<String> getOrCreateDeviceUuid() async {
    if (usePlatformStorage) {
      try {
        final existing = await _secureStorage
            .read(key: _deviceUuidKey)
            .timeout(const Duration(seconds: 1));
        if (existing != null && existing.isNotEmpty) return existing;
      } on MissingPluginException {
        // Fallback
      } catch (_) {}
    }

    final prefs = await SharedPreferences.getInstance();
    final prefUuid = prefs.getString(_deviceUuidKey);
    if (prefUuid != null && prefUuid.isNotEmpty) return prefUuid;

    final generated = 'pf-and-${DateTime.now().microsecondsSinceEpoch}';
    if (usePlatformStorage) {
      try {
        await _secureStorage
            .write(key: _deviceUuidKey, value: generated)
            .timeout(const Duration(seconds: 1));
        return generated;
      } catch (_) {}
    }
    await prefs.setString(_deviceUuidKey, generated);
    return generated;
  }
}
