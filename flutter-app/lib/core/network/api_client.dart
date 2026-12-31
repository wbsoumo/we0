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
    : _client = client ?? _createDefaultClient();

  static http.Client _createDefaultClient() {
    // Cap concurrent TLS connections per host to avoid tripping cPanel/LiteSpeed
    // per-IP connection rate limits while keeping Keep-Alive sockets warm.
    final ioHttp = HttpClient()
      ..connectionTimeout = const Duration(seconds: 12)
      ..idleTimeout = const Duration(seconds: 12)
      ..maxConnectionsPerHost = 2;
    return IOClient(ioHttp);
  }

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
      'User-Agent': 'PulseFlowAgent/1.0 (Android)',
    };
    if (bearerToken != null && bearerToken!.isNotEmpty) {
      h['Authorization'] = 'Bearer $bearerToken';
      h['X-Auth-Token'] = bearerToken!;
    }
    return h;
  }

  String _socketMessage(SocketException e, String offlineMsg) {
    final msg = '${e.message} ${e.osError?.message ?? ''}'.toLowerCase();
    final looksOffline =
        msg.contains('failed host lookup') ||
        msg.contains('network is unreachable') ||
        msg.contains('no route to host') ||
        msg.contains('name or service not known') ||
        msg.contains('nodename nor servname');
    if (looksOffline) return offlineMsg;
    final detail = e.message.trim().isNotEmpty
        ? e.message.trim()
        : (e.osError?.message ?? 'socket reset');
    return 'Connection interrupted ($detail). Please retry.';
  }

  Future<Map<String, dynamic>> get(
    String path, {
    Map<String, String>? query,
  }) async {
    for (var attempt = 1; attempt <= 2; attempt++) {
      try {
        final resp = await _client
            .get(_uri(path, query), headers: _headers())
            .timeout(const Duration(seconds: 18));
        return _parse(resp);
      } on TimeoutException {
        if (attempt < 2) {
          await Future<void>.delayed(const Duration(milliseconds: 350));
          continue;
        }
        throw ApiException('Connection timed out. Please try again.', 408);
      } on SocketException catch (e) {
        if (attempt < 2) {
          await Future<void>.delayed(const Duration(milliseconds: 350));
          continue;
        }
        throw ApiException(
          _socketMessage(e, 'No internet connection. Check your network.'),
          503,
        );
      } on http.ClientException catch (e) {
        if (attempt < 2) {
          await Future<void>.delayed(const Duration(milliseconds: 350));
          continue;
        }
        throw ApiException('Network error: ${e.message}', 503);
      }
    }
    throw ApiException('Connection timed out. Please try again.', 408);
  }

  Future<Uint8List> getBytes(String path) async {
    try {
      final h = <String, String>{'User-Agent': 'PulseFlowAgent/1.0 (Android)'};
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
    } on SocketException catch (e) {
      throw ApiException(
        _socketMessage(e, 'No internet connection. Check your network.'),
        503,
      );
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
    } on SocketException catch (e) {
      throw ApiException(
        _socketMessage(e, 'No internet connection. Check your network.'),
        503,
      );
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
    } on SocketException catch (e) {
      throw ApiException(
        _socketMessage(e, 'No internet connection. Check your network.'),
        503,
      );
    } on http.ClientException catch (e) {
      throw ApiException('Network error: ${e.message}', 503);
    }
  }

  Future<Map<String, dynamic>> postMultipart(
    String path,
    Map<String, String> fields,
    List<http.MultipartFile> files,
  ) async {
    final ioHttp = HttpClient()
      ..connectionTimeout = const Duration(seconds: 15)
      ..idleTimeout = const Duration(seconds: 8);
    final uploadClient = IOClient(ioHttp);
    try {
      final req = http.MultipartRequest('POST', _uri(path));
      req.headers['Accept'] = 'application/json';
      req.headers['User-Agent'] = 'PulseFlowAgent/1.0 (Android)';
      if (bearerToken != null && bearerToken!.isNotEmpty) {
        req.headers['Authorization'] = 'Bearer $bearerToken';
        req.headers['X-Auth-Token'] = bearerToken!;
      }
      req.fields.addAll(fields);
      req.files.addAll(files);

      final resp = await () async {
        final streamed = await uploadClient.send(req);
        return http.Response.fromStream(streamed);
      }().timeout(const Duration(seconds: 45));
      return _parse(resp);
    } on TimeoutException {
      throw ApiException('Upload timed out after 45s. Please retry.', 408);
    } on SocketException catch (e) {
      throw ApiException(
        _socketMessage(e, 'No internet connection during upload.'),
        503,
      );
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
    final ioHttp = HttpClient()
      ..connectionTimeout = const Duration(seconds: 12)
      ..idleTimeout = const Duration(seconds: 8);
    final uploadClient = IOClient(ioHttp);
    try {
      final req = _ProgressMultipartRequest(
        'POST',
        _uri(path),
        onProgress: (sent, total) {
          if (total > 0) {
            onProgress?.call((sent / total).clamp(0.08, 0.90));
          }
        },
      );
      req.headers['Accept'] = 'application/json';
      req.headers['User-Agent'] = 'PulseFlowAgent/1.0 (Android)';
      if (bearerToken != null && bearerToken!.isNotEmpty) {
        req.headers['Authorization'] = 'Bearer $bearerToken';
        req.headers['X-Auth-Token'] = bearerToken!;
      }
      if (fields != null && fields.isNotEmpty) {
        req.fields.addAll(fields);
      }
      final safeName = fileName.replaceAll(RegExp(r'["\r\n\\]'), '_');
      req.files.add(
        http.MultipartFile.fromBytes(
          fieldName,
          bytes,
          filename: safeName,
          contentType: _parseMediaType(mimeType),
        ),
      );

      onProgress?.call(0.08);
      final resp = await () async {
        final streamed = await uploadClient.send(req);
        onProgress?.call(0.94);
        return http.Response.fromStream(streamed);
      }().timeout(const Duration(seconds: 28));
      onProgress?.call(1.0);
      return _parse(resp);
    } on TimeoutException {
      throw ApiException('Upload timed out (28s). Please tap retry.', 408);
    } on SocketException catch (e) {
      throw ApiException(
        _socketMessage(e, 'No internet connection during upload.'),
        503,
      );
    } on HttpException catch (e) {
      throw ApiException('Upload connection error: ${e.message}', 503);
    } on http.ClientException catch (e) {
      throw ApiException('Upload failed: ${e.message}', 503);
    } finally {
      uploadClient.close();
    }
  }

  http.MediaType _parseMediaType(String mime) {
    final parts = mime.split('/');
    if (parts.length == 2 && parts[0].isNotEmpty && parts[1].isNotEmpty) {
      return http.MediaType(parts[0].trim(), parts[1].trim());
    }
    return http.MediaType('application', 'octet-stream');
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

class _ProgressMultipartRequest extends http.MultipartRequest {
  final void Function(int sent, int total) onProgress;

  _ProgressMultipartRequest(
    super.method,
    super.url, {
    required this.onProgress,
  });

  @override
  http.ByteStream finalize() {
    final byteStream = super.finalize();
    final total = contentLength;
    var sent = 0;
    return http.ByteStream(
      byteStream.map((chunk) {
        sent += chunk.length;
        onProgress(sent, total);
        return chunk;
      }),
    );
  }
}
