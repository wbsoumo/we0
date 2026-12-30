import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';
import 'package:http/http.dart' as http;

class ApiException implements Exception {
  final String message;
  final int statusCode;

  ApiException(this.message, [this.statusCode = 400]);

  @override
  String toString() => message;
}

class ApiClient {
  static const String baseUrl = 'https://we0.site/api/v1';

  String? bearerToken;
  final http.Client _client;

  ApiClient({this.bearerToken, http.Client? client})
    : _client = client ?? http.Client();

  Uri _uri(String path, [Map<String, String>? query]) {
    final cleanPath = path.replaceAll(RegExp(r'^/+'), '');
    final uri = Uri.parse('$baseUrl/$cleanPath');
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
      h['X-Auth-Token'] = bearerToken!;
    }
    return h;
  }

  Future<Map<String, dynamic>> get(
    String path, {
    Map<String, String>? query,
  }) async {
    try {
      final resp = await _client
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

  Future<Uint8List> getBytes(String path) async {
    try {
      final h = <String, String>{};
      if (bearerToken != null && bearerToken!.isNotEmpty) {
        h['Authorization'] = 'Bearer $bearerToken';
        h['X-Auth-Token'] = bearerToken!;
      }
      final resp = await _client
          .get(_uri(path), headers: h)
          .timeout(const Duration(seconds: 30));
      if (resp.statusCode >= 400) {
        throw ApiException(
          'Unable to download file (${resp.statusCode}).',
          resp.statusCode,
        );
      }
      return resp.bodyBytes;
    } on TimeoutException {
      throw ApiException('Download timed out. Please try again.', 408);
    } on SocketException {
      throw ApiException('No internet connection. Check your network.', 503);
    } on http.ClientException catch (e) {
      throw ApiException('Download error: ${e.message}', 503);
    }
  }

  Future<Map<String, dynamic>> post(
    String path, [
    Map<String, dynamic>? body,
  ]) async {
    try {
      final resp = await _client
          .post(
            _uri(path),
            headers: _headers(),
            body: jsonEncode(body ?? const {}),
          )
          .timeout(const Duration(seconds: 25));
      return _parse(resp);
    } on TimeoutException {
      throw ApiException('Request timed out. Please try again.', 408);
    } on SocketException {
      throw ApiException('No internet connection. Check your network.', 503);
    } on http.ClientException catch (e) {
      throw ApiException('Network error: ${e.message}', 503);
    }
  }

  Future<Map<String, dynamic>> delete(String path) async {
    try {
      final resp = await _client
          .delete(_uri(path), headers: _headers())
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
    // Dedicated fresh HTTP client + Connection: close prevents stale keep-alive sockets
    // on mobile networks / LiteSpeed from stalling large multipart lead uploads.
    final uploadClient = http.Client();
    try {
      final req = http.MultipartRequest('POST', _uri(path));
      req.headers['Accept'] = 'application/json';
      req.headers['Connection'] = 'close';
      if (bearerToken != null && bearerToken!.isNotEmpty) {
        req.headers['Authorization'] = 'Bearer $bearerToken';
        req.headers['X-Auth-Token'] = bearerToken!;
      }
      req.fields.addAll(fields);
      req.files.addAll(files);

      final resp = await () async {
        final streamed = await uploadClient.send(req);
        return http.Response.fromStream(streamed);
      }().timeout(const Duration(seconds: 120));
      return _parse(resp);
    } on TimeoutException {
      throw ApiException(
        'Upload timed out after 120s. Please try smaller photos or a stronger signal.',
        408,
      );
    } on SocketException {
      throw ApiException('No internet connection during upload.', 503);
    } on http.ClientException catch (e) {
      throw ApiException('Upload network error: ${e.message}', 503);
    } finally {
      uploadClient.close();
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
          resp.statusCode >= 500
              ? 'Server error (${resp.statusCode}). Please try again shortly.'
              : 'Unexpected server response (${resp.statusCode}).',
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
