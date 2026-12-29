import 'package:flutter/services.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Persists bearer tokens in Android Keystore via `flutter_secure_storage`
/// with a durable preference fallback so active sessions survive app upgrades
/// or Keystore hiccups until the user explicitly signs out.
class SecureTokenStore {
  static const _tokenKey = 'pulseflow_bearer_token';
  static const _persistFallbackKey = 'pf_persist_token';
  static const _deviceUuidKey = 'pulseflow_device_uuid';

  final FlutterSecureStorage _secureStorage;
  final bool usePlatformStorage;

  SecureTokenStore({
    FlutterSecureStorage? storage,
    this.usePlatformStorage = true,
  }) : _secureStorage =
           storage ??
           const FlutterSecureStorage(
             aOptions: AndroidOptions(resetOnError: true),
           );

  Future<String?> readToken() async {
    final prefs = await SharedPreferences.getInstance();
    if (usePlatformStorage) {
      try {
        final val = await _secureStorage
            .read(key: _tokenKey)
            .timeout(const Duration(seconds: 6));
        if (val != null && val.isNotEmpty) return val;
      } on MissingPluginException {
        // Fallback for widget test VM
      } catch (_) {}
    }
    final fallback =
        prefs.getString(_persistFallbackKey) ?? prefs.getString('bearer_token');
    if (fallback != null && fallback.isNotEmpty && usePlatformStorage) {
      // Re-seed secure storage silently if Keystore was cleared
      try {
        await _secureStorage
            .write(key: _tokenKey, value: fallback)
            .timeout(const Duration(seconds: 4));
      } catch (_) {}
    }
    return fallback;
  }

  Future<void> writeToken(String token) async {
    final prefs = await SharedPreferences.getInstance();
    await prefs.setString(_persistFallbackKey, token);
    await prefs.remove('bearer_token');
    if (usePlatformStorage) {
      try {
        await _secureStorage
            .write(key: _tokenKey, value: token)
            .timeout(const Duration(seconds: 6));
      } on MissingPluginException {
        // Fallback for widget test VM
      } catch (_) {}
    }
  }

  Future<void> clearToken() async {
    final prefs = await SharedPreferences.getInstance();
    await prefs.remove(_persistFallbackKey);
    await prefs.remove('bearer_token');
    if (usePlatformStorage) {
      try {
        await _secureStorage
            .delete(key: _tokenKey)
            .timeout(const Duration(seconds: 6));
      } on MissingPluginException {
        // Fallback
      } catch (_) {}
    }
  }

  Future<String> getOrCreateDeviceUuid() async {
    if (usePlatformStorage) {
      try {
        final existing = await _secureStorage
            .read(key: _deviceUuidKey)
            .timeout(const Duration(seconds: 6));
        if (existing != null && existing.isNotEmpty) return existing;
      } on MissingPluginException {
        // Fallback
      } catch (_) {}
    }

    final prefs = await SharedPreferences.getInstance();
    final prefUuid = prefs.getString(_deviceUuidKey);
    if (prefUuid != null && prefUuid.isNotEmpty) return prefUuid;

    final generated = 'pf-and-${DateTime.now().microsecondsSinceEpoch}';
    await prefs.setString(_deviceUuidKey, generated);
    if (usePlatformStorage) {
      try {
        await _secureStorage
            .write(key: _deviceUuidKey, value: generated)
            .timeout(const Duration(seconds: 6));
      } catch (_) {}
    }
    return generated;
  }
}
