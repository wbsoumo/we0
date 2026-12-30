import 'dart:convert';
import 'dart:io';
import 'package:flutter/services.dart';
import 'package:http/http.dart' as http;
import '../../core/network/api_client.dart';
import '../models/agent_user.dart';
import '../models/app_notification.dart';
import '../models/application_record.dart';
import '../models/campaign.dart';
import '../models/wallet_models.dart';

class AgentRepository {
  final ApiClient apiClient;

  AgentRepository({required this.apiClient});

  Future<String?> requestOtp(String identifier) async {
    final res = await apiClient.post('auth/otp/request', {
      'identifier': identifier,
    });
    return res['sandbox_otp']?.toString();
  }

  Future<(String token, AgentUser user)> verifyOtp(
    String identifier,
    String otp, {
    String? fcmToken,
  }) async {
    final res = await apiClient.post('auth/otp/verify', {
      'identifier': identifier,
      'otp': otp,
      if (fcmToken != null && fcmToken.isNotEmpty) 'fcm_token': fcmToken,
    });
    return (
      (res['token'] ?? '').toString(),
      AgentUser.fromJson((res['user'] as Map).cast<String, dynamic>()),
    );
  }

  Future<AgentUser> fetchMe() async {
    final res = await apiClient.get('auth/me');
    return AgentUser.fromJson((res['user'] as Map).cast<String, dynamic>());
  }

  Future<void> registerDeviceToken({
    required String deviceUuid,
    required String fcmToken,
    String platform = 'android',
    String appVersion = '1.0.0',
  }) async {
    if (fcmToken.isEmpty) return;
    await apiClient.post('devices/register', {
      'device_uuid': deviceUuid,
      'fcm_token': fcmToken,
      'platform': platform,
      'app_version': appVersion,
    });
  }

  Future<Map<String, dynamic>> fetchLiveQueue() async {
    return apiClient.get('queue');
  }

  Future<void> logout({String? deviceUuid}) async {
    try {
      await apiClient.post('auth/logout', {
        if (deviceUuid != null && deviceUuid.isNotEmpty)
          'device_uuid': deviceUuid,
      });
    } catch (_) {}
    apiClient.bearerToken = null;
  }

  Future<AgentUser> updateProfile(String fullName, String? email) async {
    final res = await apiClient.post('auth/profile', {
      'full_name': fullName,
      'email': email,
    });
    return AgentUser.fromJson((res['user'] as Map).cast<String, dynamic>());
  }

  Future<List<Campaign>> fetchLiveCampaigns() async {
    final res = await apiClient.get('campaigns', query: {'live': '1'});
    return (res['campaigns'] as List? ?? const [])
        .map((e) => Campaign.fromJson((e as Map).cast<String, dynamic>()))
        .toList();
  }

  Future<List<ApplicationRecord>> fetchApplications() async {
    final res = await apiClient.get('applications');
    return (res['applications'] as List? ?? const [])
        .map(
          (e) => ApplicationRecord.fromJson((e as Map).cast<String, dynamic>()),
        )
        .toList();
  }

  Future<ApplicationRecord> fetchApplicationDetail(
    int appId, {
    bool markRead = false,
  }) async {
    final res = await apiClient.get(
      'applications/$appId',
      query: markRead ? {'mark_read': '1'} : null,
    );
    return ApplicationRecord.fromJson(
      (res['application'] as Map).cast<String, dynamic>(),
    );
  }

  Future<String> applyForCampaign(int campaignId, {String note = ''}) async {
    final res = await apiClient.post('campaigns/$campaignId/apply', {
      if (note.isNotEmpty) 'note': note,
    });
    final access = (res['access'] as Map?)?.cast<String, dynamic>() ?? const {};
    return (access['status'] ?? 'pending').toString();
  }

  String _inferMimeType(String fileName) {
    final lower = fileName.toLowerCase();
    if (lower.endsWith('.pdf')) return 'application/pdf';
    if (lower.endsWith('.png')) return 'image/png';
    if (lower.endsWith('.webp')) return 'image/webp';
    return 'image/jpeg';
  }

  Future<ApplicationDocument> uploadChatAttachment(
    int appId,
    String filePath, {
    String? fileName,
    void Function(double progress)? onProgress,
  }) async {
    final f = File(filePath);
    if (!await f.exists()) {
      throw ApiException('Selected file is no longer accessible.', 422);
    }
    final bytes = await f.readAsBytes();
    if (bytes.isEmpty) {
      throw ApiException('Selected file is empty (0 bytes).', 422);
    }
    final resolvedName = (fileName != null && fileName.trim().isNotEmpty)
        ? fileName.trim()
        : f.uri.pathSegments.last;
    final mime = _inferMimeType(resolvedName);

    try {
      final res = await apiClient.uploadFileWithProgress(
        'applications/$appId/chat/upload',
        bytes,
        resolvedName,
        fieldName: 'attachment',
        mimeType: mime,
        onProgress: onProgress,
      );
      return ApplicationDocument.fromJson(
        (res['document'] as Map).cast<String, dynamic>(),
      );
    } on ApiException catch (e) {
      // Preserve auth & validation rejections; retry over JSON base64 if multipart blocked by WAF/proxy
      if (e.statusCode == 401 || e.statusCode == 403 || e.statusCode == 422) {
        rethrow;
      }
      onProgress?.call(0.55);
      final b64 = base64Encode(bytes);
      final res = await apiClient.post('applications/$appId/chat/upload', {
        'file_base64': b64,
        'file_name': resolvedName,
      });
      onProgress?.call(1.0);
      return ApplicationDocument.fromJson(
        (res['document'] as Map).cast<String, dynamic>(),
      );
    }
  }

  Future<ApplicationRecord> sendChatMessage(
    int appId,
    String message, {
    int? documentId,
    String? filePath,
    String? fileName,
  }) async {
    if (documentId != null && documentId > 0) {
      final res = await apiClient.post('applications/$appId/notes', {
        'note': message,
        'is_internal': 0,
        'document_id': documentId,
      });
      return ApplicationRecord.fromJson(
        (res['application'] as Map).cast<String, dynamic>(),
      );
    }
    if (filePath != null && filePath.isNotEmpty) {
      final f = File(filePath);
      if (!await f.exists()) {
        throw ApiException('Selected file is no longer accessible.', 422);
      }
      final bytes = await f.readAsBytes();
      if (bytes.isEmpty) {
        throw ApiException('Selected file is empty (0 bytes).', 422);
      }
      final resolvedName = (fileName != null && fileName.trim().isNotEmpty)
          ? fileName.trim()
          : f.uri.pathSegments.last;
      final mime = _inferMimeType(resolvedName);
      try {
        final res = await apiClient.uploadFileWithProgress(
          'applications/$appId/notes',
          bytes,
          resolvedName,
          fieldName: 'attachment',
          mimeType: mime,
        );
        return ApplicationRecord.fromJson(
          (res['application'] as Map).cast<String, dynamic>(),
        );
      } on ApiException catch (e) {
        if (e.statusCode == 401 || e.statusCode == 403 || e.statusCode == 422) {
          rethrow;
        }
        final res = await apiClient.post('applications/$appId/notes', {
          'note': message,
          'is_internal': 0,
          'attachment_base64': base64Encode(bytes),
          'attachment_name': resolvedName,
        });
        return ApplicationRecord.fromJson(
          (res['application'] as Map).cast<String, dynamic>(),
        );
      }
    }
    final res = await apiClient.post('applications/$appId/notes', {
      'note': message,
      'is_internal': 0,
    });
    return ApplicationRecord.fromJson(
      (res['application'] as Map).cast<String, dynamic>(),
    );
  }

  Future<ApplicationRecord> submitOtpRequest(
    int appId,
    int reqId,
    String otp,
  ) async {
    final res = await apiClient.post(
      'applications/$appId/otp-requests/$reqId/submit',
      {'otp': otp},
    );
    return ApplicationRecord.fromJson(
      (res['application'] as Map).cast<String, dynamic>(),
    );
  }

  Future<String> stageDocument({
    required String fieldKey,
    required String filePath,
    String? fileName,
    void Function(double progress)? onProgress,
  }) async {
    final file = File(filePath);
    if (!await file.exists()) {
      throw ApiException('Selected photo file is no longer accessible.', 422);
    }
    var uploadPath = filePath;
    var resolvedName = (fileName != null && fileName.trim().isNotEmpty)
        ? fileName.trim()
        : file.uri.pathSegments.last;
    var mime = _inferMimeType(resolvedName);

    // Shrink heavy scanner/camera JPEGs cleanly on Android (<250 KB) before upload
    final origLen = await file.length();
    if (origLen > 220 * 1024 && mime.startsWith('image/')) {
      try {
        const ch = MethodChannel('com.pulseflow.in/alert_sound');
        final compressedPath = await ch
            .invokeMethod<String>('compressImage', {
              'path': filePath,
              'maxDim': 1440,
              'quality': 78,
            })
            .timeout(const Duration(seconds: 6));
        if (compressedPath != null && compressedPath.isNotEmpty) {
          final cf = File(compressedPath);
          if (await cf.exists()) {
            final cLen = await cf.length();
            if (cLen > 0 && cLen < origLen) {
              uploadPath = compressedPath;
              if (!resolvedName.toLowerCase().endsWith('.jpg') &&
                  !resolvedName.toLowerCase().endsWith('.jpeg')) {
                resolvedName = '$resolvedName.jpg';
              }
              mime = 'image/jpeg';
            }
          }
        }
      } catch (_) {}
    }

    final uploadFile = File(uploadPath);
    final bytes = await uploadFile.readAsBytes();
    if (bytes.isEmpty) {
      throw ApiException('Selected photo is empty (0 bytes).', 422);
    }

    ApiException? lastErr;
    for (var attempt = 1; attempt <= 2; attempt++) {
      try {
        if (attempt > 1) {
          onProgress?.call(0.06);
          await Future<void>.delayed(const Duration(milliseconds: 400));
        }
        final res = await apiClient.uploadFileWithProgress(
          'documents/stage',
          bytes,
          resolvedName,
          fieldName: 'file',
          mimeType: mime,
          fields: {'field_key': fieldKey},
          onProgress: onProgress,
        );
        final staged = res['staged'];
        final token =
            (staged is Map ? staged['staged_token'] : res['staged_token'])
                ?.toString()
                .trim();
        if (token == null || token.isEmpty) {
          throw ApiException('Server did not return staged upload token.', 500);
        }
        return token;
      } on ApiException catch (e) {
        lastErr = e;
        if ((e.statusCode == 408 || e.statusCode == 503) && attempt < 2) {
          continue;
        }
        rethrow;
      }
    }
    throw lastErr ?? ApiException('Upload failed. Please tap retry.', 503);
  }

  Future<ApplicationRecord> submitApplication({
    required Campaign campaign,
    required String customerName,
    required String customerMobile,
    String? customerEmail,
    required Map<String, String> formData,
    bool saveAsDraft = false,
    Map<String, String> filePaths = const {},
    Map<String, String> stagedTokens = const {},
  }) async {
    if (filePaths.isNotEmpty) {
      final fields = <String, String>{
        'campaign_id': campaign.id.toString(),
        'customer_name': customerName,
        'customer_mobile': customerMobile,
        'save_as_draft': saveAsDraft ? '1' : '0',
        if (customerEmail != null && customerEmail.isNotEmpty)
          'customer_email': customerEmail,
        'form_data': jsonEncode(formData),
        if (stagedTokens.isNotEmpty)
          'staged_documents': jsonEncode(stagedTokens),
      };
      final multipartFiles = <http.MultipartFile>[];
      for (final entry in filePaths.entries) {
        multipartFiles.add(
          await http.MultipartFile.fromPath('doc_${entry.key}', entry.value),
        );
      }
      final res = await apiClient.postMultipart(
        'applications',
        fields,
        multipartFiles,
      );
      return ApplicationRecord.fromJson(
        (res['application'] as Map).cast<String, dynamic>(),
      );
    }

    final res = await apiClient.post('applications', {
      'campaign_id': campaign.id,
      'customer_name': customerName,
      'customer_mobile': customerMobile,
      'customer_email': customerEmail,
      'save_as_draft': saveAsDraft ? 1 : 0,
      'form_data': formData,
      if (stagedTokens.isNotEmpty) 'staged_documents': stagedTokens,
    });
    return ApplicationRecord.fromJson(
      (res['application'] as Map).cast<String, dynamic>(),
    );
  }

  Future<ApplicationRecord> launchDraftApplication(int appId) async {
    final res = await apiClient.post('applications/$appId/submit-draft');
    return ApplicationRecord.fromJson(
      (res['application'] as Map).cast<String, dynamic>(),
    );
  }

  Future<ApplicationRecord> updateDraftApplication({
    required int appId,
    required String customerName,
    required String customerMobile,
    String? customerEmail,
    required Map<String, String> formData,
    Map<String, String> filePaths = const {},
    Map<String, String> stagedTokens = const {},
  }) async {
    if (filePaths.isNotEmpty) {
      final fields = <String, String>{
        'customer_name': customerName,
        'customer_mobile': customerMobile,
        if (customerEmail != null && customerEmail.isNotEmpty)
          'customer_email': customerEmail,
        'form_data': jsonEncode(formData),
        if (stagedTokens.isNotEmpty)
          'staged_documents': jsonEncode(stagedTokens),
      };
      final multipartFiles = <http.MultipartFile>[];
      for (final entry in filePaths.entries) {
        multipartFiles.add(
          await http.MultipartFile.fromPath('doc_${entry.key}', entry.value),
        );
      }
      final res = await apiClient.postMultipart(
        'applications/$appId/draft',
        fields,
        multipartFiles,
      );
      return ApplicationRecord.fromJson(
        (res['application'] as Map).cast<String, dynamic>(),
      );
    }

    final res = await apiClient.post('applications/$appId/draft', {
      'customer_name': customerName,
      'customer_mobile': customerMobile,
      'customer_email': customerEmail,
      'form_data': formData,
      if (stagedTokens.isNotEmpty) 'staged_documents': stagedTokens,
    });
    return ApplicationRecord.fromJson(
      (res['application'] as Map).cast<String, dynamic>(),
    );
  }

  Future<ApplicationRecord> resubmitDocuments({
    required int appId,
    required String customerName,
    required String customerMobile,
    String? customerEmail,
    required Map<String, String> formData,
    Map<String, String> filePaths = const {},
    Map<String, String> fileNames = const {},
    String note = '',
  }) async {
    if (filePaths.isNotEmpty) {
      final fields = <String, String>{
        'customer_name': customerName,
        'customer_mobile': customerMobile,
        if (customerEmail != null && customerEmail.isNotEmpty)
          'customer_email': customerEmail,
        'form_data': jsonEncode(formData),
        if (note.isNotEmpty) 'note': note,
      };
      final multipartFiles = <http.MultipartFile>[];
      for (final entry in filePaths.entries) {
        final f = File(entry.value);
        if (!await f.exists()) continue;
        final bytes = await f.readAsBytes();
        if (bytes.isEmpty) continue;
        final fname = fileNames[entry.key]?.trim();
        multipartFiles.add(
          http.MultipartFile.fromBytes(
            'doc_${entry.key}',
            bytes,
            filename: (fname != null && fname.isNotEmpty)
                ? fname
                : f.uri.pathSegments.last,
          ),
        );
      }
      if (multipartFiles.isNotEmpty) {
        final res = await apiClient.postMultipart(
          'applications/$appId/resubmit-documents',
          fields,
          multipartFiles,
        );
        return ApplicationRecord.fromJson(
          (res['application'] as Map).cast<String, dynamic>(),
        );
      }
    }

    final res = await apiClient.post('applications/$appId/resubmit-documents', {
      'customer_name': customerName,
      'customer_mobile': customerMobile,
      'customer_email': customerEmail,
      'form_data': formData,
      if (note.isNotEmpty) 'note': note,
    });
    return ApplicationRecord.fromJson(
      (res['application'] as Map).cast<String, dynamic>(),
    );
  }

  Future<void> deleteDraftApplication(int appId) async {
    await apiClient.delete('applications/$appId');
  }

  Future<ApplicationRecord> confirmProviderOtp(int appId, String otp) async {
    final res = await apiClient.post('applications/$appId/otp/confirm', {
      'otp': otp,
    });
    return ApplicationRecord.fromJson(
      (res['application'] as Map).cast<String, dynamic>(),
    );
  }

  Future<(WalletSummary, List<WalletTransaction>, List<WithdrawalRequest>)>
  fetchWallet() async {
    final res = await apiClient.get('wallet');
    final txs = (res['transactions'] as List? ?? const [])
        .map(
          (e) => WalletTransaction.fromJson((e as Map).cast<String, dynamic>()),
        )
        .toList();
    final wdrs = (res['withdrawals'] as List? ?? const [])
        .map(
          (e) => WithdrawalRequest.fromJson((e as Map).cast<String, dynamic>()),
        )
        .toList();
    return (
      WalletSummary.fromJson((res['summary'] as Map).cast<String, dynamic>()),
      txs,
      wdrs,
    );
  }

  Future<void> requestWithdrawal(
    double amount,
    String method,
    String account,
  ) async {
    await apiClient.post('withdrawals', {
      'amount': amount,
      'payout_method': method,
      'payout_account': account,
    });
  }

  Future<List<AppNotification>> fetchNotifications() async {
    final res = await apiClient.get('notifications');
    return (res['notifications'] as List? ?? const [])
        .map(
          (e) => AppNotification.fromJson((e as Map).cast<String, dynamic>()),
        )
        .toList();
  }

  Future<void> markAllNotificationsRead() async {
    await apiClient.post('notifications/read-all');
  }

  Future<void> markNotificationRead(int notifId) async {
    if (notifId <= 0) return;
    await apiClient.post('notifications/$notifId/read');
  }

  Future<ApplicationRecord> markSessionCompleted(int appId) async {
    final res = await apiClient.post('applications/$appId/agent-complete');
    return ApplicationRecord.fromJson(
      (res['application'] as Map).cast<String, dynamic>(),
    );
  }

  Future<ApplicationRecord> submitApplicationReview({
    required int appId,
    required int overallRating,
    required int qBehavior,
    required int qProfessionalism,
    required int qCommunication,
    required int qSpeed,
    String adminMessage = '',
  }) async {
    final res = await apiClient.post('applications/$appId/review', {
      'overall_rating': overallRating,
      'q_behavior': qBehavior,
      'q_professionalism': qProfessionalism,
      'q_communication': qCommunication,
      'q_speed': qSpeed,
      'admin_message': adminMessage,
    });
    return ApplicationRecord.fromJson(
      (res['application'] as Map).cast<String, dynamic>(),
    );
  }
}
