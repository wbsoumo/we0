import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'package:http/http.dart' as http;

class ApiException implements Exception {
  final String message;
  final int statusCode;

  ApiException(this.message, [this.statusCode = 400]);

  @override
  String toString() => message;
}

class ApiClient {
  static const String defaultBaseUrl = 'https://we0.site/api/v1';

  String baseUrl;
  String? bearerToken;

  ApiClient({String baseUrl = defaultBaseUrl, this.bearerToken})
    : baseUrl = normalizeBaseUrl(baseUrl);

  /// Normalizes a root website URL (e.g. `https://we0.site/`) to `/api/v1`.
  static String normalizeBaseUrl(String raw) {
    final trimmed = raw.trim().replaceAll(RegExp(r'/+$'), '');
    if (trimmed.isEmpty) return defaultBaseUrl;
    final parsed = Uri.tryParse(trimmed);
    if (parsed == null) return defaultBaseUrl;
    if (parsed.path.isEmpty || parsed.path == '/') {
      return '$trimmed/api/v1';
    }
    return trimmed;
  }

  Uri _uri(String path, [Map<String, String>? query]) {
    final cleanBase = baseUrl.replaceAll(RegExp(r'/+$'), '');
    final cleanPath = path.replaceAll(RegExp(r'^/+'), '');
    final uri = Uri.parse('$cleanBase/$cleanPath');
    return query != null && query.isNotEmpty
        ? uri.replace(queryParameters: query)
        : uri;
  }

  Map<String, String> _headers() {
    final h = <String, String>{
      'Accept': 'application/json',
      'Content-Type': 'application/json',
    };
    if (bearerToken != null && bearerToken!.isNotEmpty) {
      h['Authorization'] = 'Bearer $bearerToken';
    }
    return h;
  }

  Future<Map<String, dynamic>> get(
    String path, {
    Map<String, String>? query,
  }) async {
    try {
      final resp = await http
          .get(_uri(path, query), headers: _headers())
          .timeout(const Duration(seconds: 12));
      return _parse(resp);
    } on TimeoutException {
      throw ApiException('Connection timed out. Please try again.', 408);
    } on SocketException {
      throw ApiException('No internet connection. Check your network.', 503);
    } on http.ClientException catch (e) {
      throw ApiException('Network error: ${e.message}', 503);
    }
  }

  Future<Map<String, dynamic>> post(
    String path, [
    Map<String, dynamic>? body,
  ]) async {
    try {
      final resp = await http
          .post(
            _uri(path),
            headers: _headers(),
            body: jsonEncode(body ?? const {}),
          )
          .timeout(const Duration(seconds: 18));
      return _parse(resp);
    } on TimeoutException {
      throw ApiException('Request timed out. Please try again.', 408);
    } on SocketException {
      throw ApiException('No internet connection. Check your network.', 503);
    } on http.ClientException catch (e) {
      throw ApiException('Network error: ${e.message}', 503);
    }
  }

  Future<Map<String, dynamic>> postMultipart(
    String path,
    Map<String, String> fields,
    List<http.MultipartFile> files,
  ) async {
    try {
      final req = http.MultipartRequest('POST', _uri(path));
      req.headers['Accept'] = 'application/json';
      if (bearerToken != null && bearerToken!.isNotEmpty) {
        req.headers['Authorization'] = 'Bearer $bearerToken';
      }
      req.fields.addAll(fields);
      req.files.addAll(files);

      final streamed = await req.send().timeout(const Duration(seconds: 45));
      final resp = await http.Response.fromStream(streamed);
      return _parse(resp);
    } on TimeoutException {
      throw ApiException(
        'Upload timed out. Check connection speed and retry.',
        408,
      );
    } on SocketException {
      throw ApiException('No internet connection during upload.', 503);
    } on http.ClientException catch (e) {
      throw ApiException('Upload network error: ${e.message}', 503);
    }
  }

  Map<String, dynamic> _parse(http.Response resp) {
    Map<String, dynamic> map = <String, dynamic>{};
    if (resp.body.isNotEmpty) {
      try {
        final dynamic decoded = jsonDecode(resp.body);
        if (decoded is Map) {
          map = decoded.cast<String, dynamic>();
        }
      } on FormatException {
        throw ApiException(
          'Unexpected server response (HTTP ${resp.statusCode}).',
          resp.statusCode,
        );
      }
    }
    if (resp.statusCode >= 400 || map['ok'] == false) {
      throw ApiException(
        (map['message'] ?? 'Request failed (${resp.statusCode})').toString(),
        resp.statusCode,
      );
    }
    return map;
  }
}
