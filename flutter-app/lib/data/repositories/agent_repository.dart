import 'dart:convert';
import 'package:http/http.dart' as http;
import '../../core/network/api_client.dart';
import '../models/agent_user.dart';
import '../models/app_notification.dart';
import '../models/application_record.dart';
import '../models/campaign.dart';
import '../models/wallet_models.dart';
import 'sample_data.dart';

class AgentRepository {
  final ApiClient apiClient;
  bool previewMode;

  // Ephemeral in-memory preview state (for dev/UI testing prior to backend connection)
  AgentUser _previewUser = SamplePreviewData.agent;
  final List<Campaign> _previewCampaigns = List.of(SamplePreviewData.campaigns);
  final List<ApplicationRecord> _previewApps = List.of(
    SamplePreviewData.applications,
  );
  final List<WalletTransaction> _previewTxs = List.of(
    SamplePreviewData.transactions,
  );
  final List<WithdrawalRequest> _previewWithdrawals = List.of(
    SamplePreviewData.withdrawals,
  );
  final List<AppNotification> _previewNotifs = List.of(
    SamplePreviewData.notifications,
  );
  int _nextId = 600;

  AgentRepository({required this.apiClient, this.previewMode = false});

  Future<String?> requestOtp(String identifier) async {
    if (previewMode) {
      await Future.delayed(const Duration(milliseconds: 350));
      return '123456'; // Development preview OTP
    }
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
    if (previewMode) {
      await Future.delayed(const Duration(milliseconds: 350));
      if (otp.trim().length < 4) {
        throw ApiException('Enter a valid OTP code.', 422);
      }
      final looksLikeCode = RegExp(r'^[A-Za-z]').hasMatch(identifier.trim());
      _previewUser = AgentUser(
        id: 101,
        agentCode: looksLikeCode ? identifier.trim().toUpperCase() : 'AG0101',
        fullName: SamplePreviewData.agent.fullName,
        mobile: looksLikeCode
            ? SamplePreviewData.agent.mobile
            : identifier.trim(),
        email: SamplePreviewData.agent.email,
        role: 'field_agent',
        status: 'active',
      );
      return ('preview_session_token', _previewUser);
    }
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

  Future<void> registerDeviceToken({
    required String deviceUuid,
    required String fcmToken,
    String platform = 'android',
    String appVersion = '1.0.0',
  }) async {
    if (previewMode || fcmToken.isEmpty) return;
    await apiClient.post('devices/register', {
      'device_uuid': deviceUuid,
      'fcm_token': fcmToken,
      'platform': platform,
      'app_version': appVersion,
    });
  }

  Future<Map<String, dynamic>> fetchLiveQueue() async {
    if (previewMode) {
      return {
        'queue': _previewApps
            .where(
              (a) => const [
                'Submitted',
                'Queued',
                'Assigned',
                'Processing',
                'Verification Pending',
              ].contains(a.status),
            )
            .toList(),
        'sync_token': 'preview_${_previewApps.length}',
        'poll_interval': 10,
      };
    }
    return apiClient.get('queue');
  }

  Future<void> logout() async {
    if (!previewMode) {
      try {
        await apiClient.post('auth/logout');
      } catch (_) {}
    }
    apiClient.bearerToken = null;
  }

  Future<AgentUser> updateProfile(String fullName, String? email) async {
    if (previewMode) {
      _previewUser = _previewUser.copyWith(fullName: fullName, email: email);
      return _previewUser;
    }
    final res = await apiClient.post('auth/profile', {
      'full_name': fullName,
      'email': email,
    });
    return AgentUser.fromJson((res['user'] as Map).cast<String, dynamic>());
  }

  Future<List<Campaign>> fetchLiveCampaigns() async {
    if (previewMode) {
      return List.unmodifiable(_previewCampaigns);
    }
    final res = await apiClient.get('campaigns', query: {'live': '1'});
    return (res['campaigns'] as List? ?? const [])
        .map((e) => Campaign.fromJson((e as Map).cast<String, dynamic>()))
        .toList();
  }

  Future<List<ApplicationRecord>> fetchApplications() async {
    if (previewMode) {
      return List.unmodifiable(_previewApps);
    }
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
    if (previewMode) {
      return _previewApps.firstWhere((a) => a.id == appId);
    }
    final res = await apiClient.get(
      'applications/$appId',
      query: markRead ? {'mark_read': '1'} : null,
    );
    return ApplicationRecord.fromJson(
      (res['application'] as Map).cast<String, dynamic>(),
    );
  }

  Future<String> applyForCampaign(int campaignId, {String note = ''}) async {
    if (previewMode) {
      await Future.delayed(const Duration(milliseconds: 300));
      final idx = _previewCampaigns.indexWhere((c) => c.id == campaignId);
      if (idx != -1) {
        _previewCampaigns[idx] = _previewCampaigns[idx].copyWith(
          agentAccessStatus: 'pending',
        );
      }
      return 'pending';
    }
    final res = await apiClient.post('campaigns/$campaignId/apply', {
      if (note.isNotEmpty) 'note': note,
    });
    final access = (res['access'] as Map?)?.cast<String, dynamic>() ?? const {};
    return (access['status'] ?? 'pending').toString();
  }

  Future<ApplicationRecord> sendChatMessage(
    int appId,
    String message, {
    String? filePath,
    String? fileName,
  }) async {
    if (previewMode) {
      await Future.delayed(const Duration(milliseconds: 200));
      final idx = _previewApps.indexWhere((a) => a.id == appId);
      if (idx == -1) throw ApiException('Application not found.', 404);
      final cur = _previewApps[idx];
      final hasDoc = filePath != null && filePath.isNotEmpty;
      final updated = ApplicationRecord(
        id: cur.id,
        appUid: cur.appUid,
        campaignId: cur.campaignId,
        campaignTitle: cur.campaignTitle,
        customerName: cur.customerName,
        customerMobile: cur.customerMobile,
        customerEmail: cur.customerEmail,
        status: cur.status,
        queuePosition: cur.queuePosition,
        priority: cur.priority,
        verificationStatus: cur.verificationStatus,
        providerOtpEnabled: cur.providerOtpEnabled,
        providerRef: cur.providerRef,
        commissionSnapshot: cur.commissionSnapshot,
        managerName: cur.managerName,
        createdAt: cur.createdAt,
        formData: cur.formData,
        documents: cur.documents,
        history: cur.history,
        otpRequests: cur.otpRequests,
        notes: [
          ...cur.notes,
          ApplicationChatNote(
            id: ++_nextId,
            userId: _previewUser.id,
            authorName: _previewUser.fullName,
            authorRole: 'field_agent',
            messageType: hasDoc ? 'document' : 'text',
            note: message.isEmpty && hasDoc
                ? 'Shared document: ${fileName ?? 'file'}'
                : message,
            documentId: hasDoc ? _nextId : null,
            attachmentName: hasDoc
                ? (fileName ?? filePath.split('/').last)
                : null,
            attachmentMime:
                hasDoc && (fileName ?? filePath).toLowerCase().endsWith('.pdf')
                ? 'application/pdf'
                : (hasDoc ? 'image/jpeg' : null),
            createdAt: 'Just now',
          ),
        ],
      );
      _previewApps[idx] = updated;
      return updated;
    }
    if (filePath != null && filePath.isNotEmpty) {
      final file = await http.MultipartFile.fromPath('attachment', filePath);
      final res = await apiClient.postMultipart(
        'applications/$appId/notes',
        {'note': message, 'is_internal': '0'},
        [file],
      );
      return ApplicationRecord.fromJson(
        (res['application'] as Map).cast<String, dynamic>(),
      );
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
    if (previewMode) {
      await Future.delayed(const Duration(milliseconds: 250));
      final idx = _previewApps.indexWhere((a) => a.id == appId);
      if (idx == -1) throw ApiException('Application not found.', 404);
      final cur = _previewApps[idx];
      final updatedReqs = cur.otpRequests
          .map(
            (r) => r.id == reqId
                ? OtpRequestItem(
                    id: r.id,
                    requestUid: r.requestUid,
                    applicationId: r.applicationId,
                    sequenceNo: r.sequenceNo,
                    purposeLabel: r.purposeLabel,
                    status: 'submitted',
                    otpMasked: '******',
                    requestedByName: r.requestedByName,
                    createdAt: r.createdAt,
                  )
                : r,
          )
          .toList();
      final updated = ApplicationRecord(
        id: cur.id,
        appUid: cur.appUid,
        campaignId: cur.campaignId,
        campaignTitle: cur.campaignTitle,
        customerName: cur.customerName,
        customerMobile: cur.customerMobile,
        customerEmail: cur.customerEmail,
        status: 'Processing',
        queuePosition: cur.queuePosition,
        priority: cur.priority,
        verificationStatus: 'pending',
        providerOtpEnabled: cur.providerOtpEnabled,
        providerRef: cur.providerRef,
        commissionSnapshot: cur.commissionSnapshot,
        managerName: cur.managerName,
        createdAt: cur.createdAt,
        formData: cur.formData,
        documents: cur.documents,
        history: cur.history,
        otpRequests: updatedReqs,
        notes: [
          ...cur.notes,
          ApplicationChatNote(
            id: ++_nextId,
            userId: _previewUser.id,
            authorName: 'System',
            authorRole: 'field_agent',
            messageType: 'otp_event',
            note:
                'OTP received for ${cur.campaignTitle}, Customer: ${cur.customerName}.',
            createdAt: 'Just now',
          ),
        ],
      );
      _previewApps[idx] = updated;
      return updated;
    }

    final res = await apiClient.post(
      'applications/$appId/otp-requests/$reqId/submit',
      {'otp': otp},
    );
    return ApplicationRecord.fromJson(
      (res['application'] as Map).cast<String, dynamic>(),
    );
  }

  Future<ApplicationRecord> submitApplication({
    required Campaign campaign,
    required String customerName,
    required String customerMobile,
    String? customerEmail,
    required Map<String, String> formData,
    bool saveAsDraft = false,
    Map<String, String> filePaths = const {},
    Map<String, Map<String, String>> documentsBase64 = const {},
  }) async {
    if (previewMode) {
      await Future.delayed(const Duration(milliseconds: 350));
      if (!saveAsDraft && campaign.duplicateMobileScope != 'none') {
        final dup = _previewApps.any(
          (a) =>
              a.customerMobile == customerMobile &&
              a.status != 'Rejected' &&
              a.status != 'Draft' &&
              (campaign.duplicateMobileScope == 'global' ||
                  a.campaignId == campaign.id),
        );
        if (dup) {
          throw ApiException(
            'Duplicate customer mobile number restricted by campaign rules.',
            409,
          );
        }
      }
      _nextId++;
      final pos = saveAsDraft
          ? null
          : _previewApps
                    .where(
                      (a) =>
                          a.status == 'Queued' && a.campaignId == campaign.id,
                    )
                    .length +
                1;
      final uid = 'APP${_nextId}P';
      final docs = <ApplicationDocument>[
        ...filePaths.entries.map(
          (e) => ApplicationDocument(
            id: _nextId,
            fieldKey: e.key,
            originalName: e.value.split('/').last,
            mimeType: 'image/jpeg',
          ),
        ),
        ...documentsBase64.entries.map(
          (e) => ApplicationDocument(
            id: _nextId,
            fieldKey: e.key,
            originalName: e.value['name'] ?? '${e.key}.jpg',
            mimeType: 'image/jpeg',
          ),
        ),
      ];
      final rec = ApplicationRecord(
        id: _nextId,
        appUid: uid,
        campaignId: campaign.id,
        campaignTitle: campaign.title,
        customerName: customerName,
        customerMobile: customerMobile,
        customerEmail: customerEmail,
        status: saveAsDraft ? 'Draft' : 'Queued',
        queuePosition: pos,
        priority: campaign.priorityWeight,
        verificationStatus: 'none',
        providerOtpEnabled: campaign.providerOtpEnabled,
        commissionSnapshot: campaign.commissionAmount,
        createdAt: 'Just now',
        formData: formData,
        documents: docs,
        history: [
          ApplicationHistoryItem(
            fromStatus: saveAsDraft ? null : 'Submitted',
            toStatus: saveAsDraft ? 'Draft' : 'Queued',
            actorName: _previewUser.fullName,
            note: saveAsDraft
                ? 'Saved as Draft for later'
                : 'Queued at position #$pos',
            createdAt: 'Just now',
          ),
        ],
      );
      _previewApps.insert(0, rec);
      if (!saveAsDraft) {
        _previewNotifs.insert(
          0,
          AppNotification(
            id: _nextId,
            eventType: 'application_submitted',
            title: 'Application Queued: $uid',
            body: '${campaign.title} • $customerName (Queue #$pos)',
            deepLink: 'pulseflow://queue/$_nextId',
            isRead: false,
            createdAt: 'Just now',
          ),
        );
      }
      return rec;
    }

    if (filePaths.isNotEmpty) {
      final fields = <String, String>{
        'campaign_id': campaign.id.toString(),
        'customer_name': customerName,
        'customer_mobile': customerMobile,
        'save_as_draft': saveAsDraft ? '1' : '0',
        if (customerEmail != null && customerEmail.isNotEmpty)
          'customer_email': customerEmail,
        'form_data': jsonEncode(formData),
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
      if (documentsBase64.isNotEmpty) 'documents_base64': documentsBase64,
    });
    return ApplicationRecord.fromJson(
      (res['application'] as Map).cast<String, dynamic>(),
    );
  }

  Future<ApplicationRecord> launchDraftApplication(int appId) async {
    if (previewMode) {
      await Future.delayed(const Duration(milliseconds: 250));
      final idx = _previewApps.indexWhere((a) => a.id == appId);
      if (idx == -1) throw ApiException('Draft lead not found.', 404);
      final cur = _previewApps[idx];
      final camp = _previewCampaigns.firstWhere((c) => c.id == cur.campaignId);
      if (!camp.isLive) {
        throw ApiException('Campaign is not live yet.', 422);
      }
      final pos =
          _previewApps
              .where(
                (a) => a.status == 'Queued' && a.campaignId == cur.campaignId,
              )
              .length +
          1;
      final updated = ApplicationRecord(
        id: cur.id,
        appUid: cur.appUid,
        campaignId: cur.campaignId,
        campaignTitle: cur.campaignTitle,
        customerName: cur.customerName,
        customerMobile: cur.customerMobile,
        customerEmail: cur.customerEmail,
        status: 'Queued',
        queuePosition: pos,
        priority: cur.priority,
        verificationStatus: cur.verificationStatus,
        providerOtpEnabled: cur.providerOtpEnabled,
        providerRef: cur.providerRef,
        commissionSnapshot: cur.commissionSnapshot,
        managerName: cur.managerName,
        createdAt: cur.createdAt,
        formData: cur.formData,
        documents: cur.documents,
        notes: cur.notes,
        history: [
          ApplicationHistoryItem(
            fromStatus: 'Draft',
            toStatus: 'Queued',
            actorName: _previewUser.fullName,
            note: 'Draft lead launched to queue #$pos',
            createdAt: 'Just now',
          ),
          ...cur.history,
        ],
      );
      _previewApps[idx] = updated;
      return updated;
    }

    final res = await apiClient.post('applications/$appId/submit-draft');
    return ApplicationRecord.fromJson(
      (res['application'] as Map).cast<String, dynamic>(),
    );
  }

  Future<ApplicationRecord> confirmProviderOtp(int appId, String otp) async {
    if (previewMode) {
      await Future.delayed(const Duration(milliseconds: 350));
      final idx = _previewApps.indexWhere((a) => a.id == appId);
      if (idx == -1) throw ApiException('Application not found.', 404);
      final cur = _previewApps[idx];
      final ok = otp.trim().length >= 4;
      final nextStatus = ok ? 'Verification Successful' : 'Verification Failed';
      final updated = ApplicationRecord(
        id: cur.id,
        appUid: cur.appUid,
        campaignId: cur.campaignId,
        campaignTitle: cur.campaignTitle,
        customerName: cur.customerName,
        customerMobile: cur.customerMobile,
        customerEmail: cur.customerEmail,
        status: nextStatus,
        queuePosition: null,
        verificationStatus: ok ? 'successful' : 'failed',
        providerOtpEnabled: cur.providerOtpEnabled,
        providerRef: cur.providerRef,
        commissionSnapshot: cur.commissionSnapshot,
        managerName: cur.managerName,
        createdAt: cur.createdAt,
        formData: cur.formData,
        documents: cur.documents,
        history: [
          ApplicationHistoryItem(
            fromStatus: cur.status,
            toStatus: nextStatus,
            actorName: 'Official Provider',
            note: ok
                ? 'Provider API confirmed verification'
                : 'Provider rejected OTP',
            createdAt: 'Just now',
          ),
          ...cur.history,
        ],
      );
      _previewApps[idx] = updated;
      return updated;
    }

    final res = await apiClient.post('applications/$appId/otp/confirm', {
      'otp': otp,
    });
    return ApplicationRecord.fromJson(
      (res['application'] as Map).cast<String, dynamic>(),
    );
  }

  Future<(WalletSummary, List<WalletTransaction>, List<WithdrawalRequest>)>
  fetchWallet() async {
    if (previewMode) {
      double credits = 0;
      double debits = 0;
      for (final tx in _previewTxs) {
        if (tx.txType == 'credit') credits += tx.amount;
        if (tx.txType == 'debit') debits += tx.amount;
      }
      double pending = 0;
      for (final w in _previewWithdrawals) {
        if (w.status == 'pending' || w.status == 'approved') {
          pending += w.amount;
        }
      }
      // Keep baseline sample credits aligned with SamplePreviewData
      if (_previewTxs.length == SamplePreviewData.transactions.length) {
        credits = SamplePreviewData.walletSummary.totalCredits;
      }
      final summary = WalletSummary(
        currency: 'INR',
        totalCredits: credits,
        totalDebits: debits,
        pendingWithdrawals: pending,
        availableBalance: (credits - debits - pending).clamp(
          0.0,
          double.infinity,
        ),
      );
      return (
        summary,
        List<WalletTransaction>.unmodifiable(_previewTxs),
        List<WithdrawalRequest>.unmodifiable(_previewWithdrawals),
      );
    }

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
    if (previewMode) {
      final (summary, _, _) = await fetchWallet();
      if (amount < 100) {
        throw ApiException('Minimum withdrawal is 100.00.', 422);
      }
      if (amount > summary.availableBalance) {
        throw ApiException('Insufficient available balance.', 422);
      }
      _nextId++;
      _previewWithdrawals.insert(
        0,
        WithdrawalRequest(
          id: _nextId,
          requestUid: 'WDR${_nextId}X',
          amount: amount,
          payoutMethod: method,
          payoutAccount: account,
          status: 'pending',
          createdAt: 'Just now',
        ),
      );
      _previewNotifs.insert(
        0,
        AppNotification(
          id: _nextId,
          eventType: 'withdrawal_requested',
          title: 'Withdrawal Requested: WDR${_nextId}X',
          body: 'Amount ${amount.toStringAsFixed(2)} queued for admin review.',
          isRead: false,
          createdAt: 'Just now',
        ),
      );
      return;
    }

    await apiClient.post('withdrawals', {
      'amount': amount,
      'payout_method': method,
      'payout_account': account,
    });
  }

  Future<List<AppNotification>> fetchNotifications() async {
    if (previewMode) {
      return List.unmodifiable(_previewNotifs);
    }
    final res = await apiClient.get('notifications');
    return (res['notifications'] as List? ?? const [])
        .map(
          (e) => AppNotification.fromJson((e as Map).cast<String, dynamic>()),
        )
        .toList();
  }

  Future<void> markAllNotificationsRead() async {
    if (previewMode) {
      for (var i = 0; i < _previewNotifs.length; i++) {
        _previewNotifs[i] = _previewNotifs[i].copyWith(isRead: true);
      }
      return;
    }
    await apiClient.post('notifications/read-all');
  }

  Future<bool> testConnection() async {
    final res = await apiClient.get('health');
    return res['ok'] == true;
  }
}
