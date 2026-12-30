import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';
import 'package:http/http.dart' as http;
import 'package:http/io_client.dart';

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
    // Dedicated fresh HTTP client + explicit socket/idle timeouts prevents stale keep-alive
    // or mobile carrier sockets from stalling indefinitely during multipart uploads.
    final ioHttp = HttpClient()
      ..connectionTimeout = const Duration(seconds: 20)
      ..idleTimeout = const Duration(seconds: 8);
    final uploadClient = IOClient(ioHttp);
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
      }().timeout(const Duration(seconds: 60));
      return _parse(resp);
    } on TimeoutException {
      throw ApiException(
        'Upload timed out after 60s. Please retry.',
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

  Future<Map<String, dynamic>> uploadFileWithProgress(
    String path,
    Uint8List bytes,
    String fileName, {
    String fieldName = 'attachment',
    String mimeType = 'application/octet-stream',
    Map<String, String>? fields,
    void Function(double progress)? onProgress,
  }) async {
    final ioClient = HttpClient()
      ..connectionTimeout = const Duration(seconds: 15)
      ..idleTimeout = const Duration(seconds: 5);
    try {
      final boundary =
          '----PulseFlowBoundary${DateTime.now().microsecondsSinceEpoch}';
      final fieldBuf = BytesBuilder(copy: false);
      if (fields != null && fields.isNotEmpty) {
        for (final entry in fields.entries) {
          final safeKey = entry.key.replaceAll(RegExp(r'["\r\n\\]'), '_');
          fieldBuf.add(
            utf8.encode(
              '--$boundary\r\n'
              'Content-Disposition: form-data; name="$safeKey"\r\n\r\n'
              '${entry.value}\r\n',
            ),
          );
        }
      }
      final fieldsBytes = fieldBuf.takeBytes();
      final safeName = fileName.replaceAll(RegExp(r'["\r\n\\]'), '_');
      final headerBytes = utf8.encode(
        '--$boundary\r\n'
        'Content-Disposition: form-data; name="$fieldName"; filename="$safeName"\r\n'
        'Content-Type: $mimeType\r\n\r\n',
      );
      final footerBytes = utf8.encode('\r\n--$boundary--\r\n');
      final totalLen =
          fieldsBytes.length + headerBytes.length + bytes.length + footerBytes.length;

      final req = await ioClient
          .postUrl(_uri(path))
          .timeout(const Duration(seconds: 18));
      req.headers.set(HttpHeaders.acceptHeader, 'application/json');
      req.headers.set(HttpHeaders.connectionHeader, 'close');
      req.headers.set(
        HttpHeaders.contentTypeHeader,
        'multipart/form-data; boundary=$boundary',
      );
      if (bearerToken != null && bearerToken!.isNotEmpty) {
        req.headers.set(HttpHeaders.authorizationHeader, 'Bearer $bearerToken');
        req.headers.set('X-Auth-Token', bearerToken!);
      }
      req.contentLength = totalLen;
      req.bufferOutput = totalLen <= 64 * 1024;

      Stream<List<int>> bodyStream() async* {
        if (fieldsBytes.isNotEmpty) {
          yield fieldsBytes;
        }
        yield headerBytes;
        var sent = fieldsBytes.length + headerBytes.length;
        const chunkSize = 16 * 1024;
        for (var offset = 0; offset < bytes.length; offset += chunkSize) {
          final end = (offset + chunkSize) > bytes.length
              ? bytes.length
              : (offset + chunkSize);
          yield bytes.sublist(offset, end);
          sent += (end - offset);
          onProgress?.call((sent / totalLen).clamp(0.05, 0.90));
        }
        yield footerBytes;
      }

      onProgress?.call(0.05);
      await req.addStream(bodyStream()).timeout(const Duration(seconds: 40));
      onProgress?.call(0.92);

      final httpResp = await req.close().timeout(const Duration(seconds: 30));
      onProgress?.call(0.97);
      final respBody = await utf8
          .decodeStream(httpResp)
          .timeout(const Duration(seconds: 20));
      onProgress?.call(1.0);
      return _parse(http.Response(respBody, httpResp.statusCode));
    } on TimeoutException {
      throw ApiException('Upload timed out. Please tap retry.', 408);
    } on SocketException {
      throw ApiException('No internet connection during upload.', 503);
    } on HttpException catch (e) {
      throw ApiException('Upload error: ${e.message}', 503);
    } finally {
      ioClient.close(force: true);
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
