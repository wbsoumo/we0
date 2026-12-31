import 'dart:async';
import 'dart:io';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:pulseflow_agent/app.dart';
import 'package:pulseflow_agent/core/network/api_client.dart';
import 'package:pulseflow_agent/core/storage/secure_token_store.dart';
import 'package:pulseflow_agent/data/models/agent_user.dart';
import 'package:pulseflow_agent/data/models/app_notification.dart';
import 'package:pulseflow_agent/data/models/application_record.dart';
import 'package:pulseflow_agent/data/models/campaign.dart';
import 'package:pulseflow_agent/data/models/wallet_models.dart';
import 'package:pulseflow_agent/data/repositories/agent_repository.dart';
import 'package:pulseflow_agent/features/queue/application_chat_screen.dart';
import 'package:pulseflow_agent/features/queue/review_feedback_screen.dart';
import 'package:pulseflow_agent/state/agent_store.dart';
import 'package:shared_preferences/shared_preferences.dart';

class _TestAgentRepository extends AgentRepository {
  bool failNextCampaigns401 = false;
  bool failMe401 = false;
  Completer<ApplicationDocument>? nextUploadCompleter;
  final Map<int, ApplicationDocument> _uploadedChatDocs = {};
  int _seq = 600;

  final AgentUser _agent = const AgentUser(
    id: 101,
    agentCode: 'AG0101',
    fullName: 'Aarav Sen',
    mobile: '9876543210',
    email: 'aarav.agent@we0.site',
    role: 'field_agent',
    status: 'active',
  );

  final List<Campaign> _campaigns = [
    const Campaign(
      id: 3,
      title: 'Smart Broadband Fiber Lead',
      category: 'Telecom',
      description: 'High-speed home fiber installation lead registration.',
      status: 'published',
      allowDirectPublic: true,
      agentAccessStatus: 'approved',
      commissionAmount: 220.0,
      duplicateMobileScope: 'campaign',
      providerOtpEnabled: true,
      providerCode: 'fiber_verify',
      stages: ['Submitted', 'Queued', 'Assigned', 'Processing', 'Approved'],
      fields: [
        CampaignField(
          id: 31,
          fieldKey: 'install_address',
          label: 'Installation Address',
          fieldType: CampaignFieldType.text,
          isRequired: true,
        ),
        CampaignField(
          id: 32,
          fieldKey: 'plan_tier',
          label: 'Preferred Plan',
          fieldType: CampaignFieldType.dropdown,
          isRequired: true,
          options: ['100 Mbps Basic', '200 Mbps Pro', '500 Mbps Ultra'],
        ),
      ],
    ),
  ];

  final List<ApplicationRecord> _apps = [
    const ApplicationRecord(
      id: 501,
      appUid: 'APP8A41C2',
      campaignId: 3,
      campaignTitle: 'Smart Broadband Fiber Lead',
      customerName: 'Riya Chatterjee',
      customerMobile: '9830011223',
      status: 'Verification Pending',
      queuePosition: null,
      verificationStatus: 'pending',
      providerOtpEnabled: true,
      providerRef: 'prv_live_9021',
      commissionSnapshot: 220.0,
      managerName: 'Priya Nair',
      createdAt: '2026-12-29 11:20:00',
    ),
  ];

  _TestAgentRepository() : super(apiClient: ApiClient());

  @override
  Future<String?> requestOtp(String identifier) async => '123456';

  @override
  Future<(String, AgentUser)> verifyOtp(
    String identifier,
    String otp, {
    String? fcmToken,
  }) async {
    return ('test_bearer_token', _agent);
  }

  @override
  Future<AgentUser> fetchMe() async {
    if (failMe401) throw ApiException('Session expired.', 401);
    return _agent;
  }

  @override
  Future<void> logout({String? deviceUuid}) async {
    apiClient.bearerToken = null;
  }

  @override
  Future<void> registerDeviceToken({
    required String deviceUuid,
    required String fcmToken,
    String platform = 'android',
    String appVersion = '1.0.0',
  }) async {}

  @override
  Future<Map<String, dynamic>> fetchLiveQueue() async => {
    'queue': _apps,
    'sync_token': 'tok_${_apps.length}',
    'poll_interval': 15,
  };

  @override
  Future<List<Campaign>> fetchLiveCampaigns() async {
    if (failNextCampaigns401) {
      failNextCampaigns401 = false;
      throw ApiException('Transient 401', 401);
    }
    return List.unmodifiable(_campaigns);
  }

  @override
  Future<List<ApplicationRecord>> fetchApplications() async =>
      List.unmodifiable(_apps);

  @override
  Future<ApplicationRecord> fetchApplicationDetail(
    int appId, {
    bool markRead = false,
  }) async => _apps.firstWhere((a) => a.id == appId);

  @override
  Future<ApplicationDocument> uploadChatAttachment(
    int appId,
    String filePath, {
    String? fileName,
    void Function(double progress)? onProgress,
  }) async {
    onProgress?.call(0.6);
    if (nextUploadCompleter != null) {
      final res = await nextUploadCompleter!.future;
      nextUploadCompleter = null;
      _uploadedChatDocs[res.id] = res;
      onProgress?.call(1.0);
      return res;
    }
    final resolvedName = fileName ?? filePath.split('/').last;
    final doc = ApplicationDocument(
      id: ++_seq,
      fieldKey: 'chat_attachment',
      originalName: resolvedName,
      mimeType: resolvedName.endsWith('.pdf') ? 'application/pdf' : 'image/jpeg',
      fileSize: 2048,
    );
    _uploadedChatDocs[doc.id] = doc;
    onProgress?.call(1.0);
    return doc;
  }

  @override
  Future<ApplicationRecord> sendChatMessage(
    int appId,
    String message, {
    int? documentId,
    String? filePath,
    String? fileName,
  }) async {
    final idx = _apps.indexWhere((a) => a.id == appId);
    final cur = _apps[idx];
    final staged = documentId != null ? _uploadedChatDocs[documentId] : null;
    final effectiveDocId = staged?.id ?? ((filePath != null && filePath.isNotEmpty) ? ++_seq : null);
    final effectiveName = staged?.originalName ?? fileName;
    final effectiveMime = staged?.mimeType ?? ((effectiveName ?? '').endsWith('.pdf') ? 'application/pdf' : 'image/jpeg');
    final updated = ApplicationRecord(
      id: cur.id,
      appUid: cur.appUid,
      campaignId: cur.campaignId,
      campaignTitle: cur.campaignTitle,
      customerName: cur.customerName,
      customerMobile: cur.customerMobile,
      status: cur.status,
      verificationStatus: cur.verificationStatus,
      providerOtpEnabled: cur.providerOtpEnabled,
      commissionSnapshot: cur.commissionSnapshot,
      managerName: cur.managerName,
      createdAt: cur.createdAt,
      formData: cur.formData,
      documents: cur.documents,
      history: cur.history,
      fields: cur.fields,
      coreFields: cur.coreFields,
      notes: [
        ...cur.notes,
        ApplicationChatNote(
          id: ++_seq,
          userId: _agent.id,
          authorName: _agent.fullName,
          authorRole: 'field_agent',
          messageType: effectiveDocId != null ? 'document' : 'text',
          note: message.isNotEmpty
              ? message
              : 'Shared document: ${effectiveName ?? 'attachment'}',
          documentId: effectiveDocId,
          attachmentName: effectiveName,
          attachmentMime: effectiveMime,
          createdAt: 'Just now',
        ),
      ],
    );
    _apps[idx] = updated;
    return updated;
  }

  @override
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
    final idx = _apps.indexWhere((a) => a.id == appId);
    final cur = _apps[idx];
    final updatedDocs = [
      for (final entry in filePaths.entries)
        ApplicationDocument(
          id: ++_seq,
          fieldKey: entry.key,
          originalName: fileNames[entry.key] ?? 'updated_${entry.key}.pdf',
          mimeType: 'application/pdf',
          fileSize: 1024,
        ),
    ];
    final updated = ApplicationRecord(
      id: cur.id,
      appUid: cur.appUid,
      campaignId: cur.campaignId,
      campaignTitle: cur.campaignTitle,
      customerName: customerName,
      customerMobile: customerMobile,
      customerEmail: customerEmail,
      status: 'Processing',
      verificationStatus: 'pending',
      providerOtpEnabled: cur.providerOtpEnabled,
      commissionSnapshot: cur.commissionSnapshot,
      managerName: cur.managerName,
      createdAt: cur.createdAt,
      formData: formData,
      documents: updatedDocs.isNotEmpty ? updatedDocs : cur.documents,
      fields: cur.fields,
      notes: cur.notes,
      history: [
        ApplicationHistoryItem(
          fromStatus: 'Documents Required',
          toStatus: 'Processing',
          actorName: _agent.fullName,
          note: note.isNotEmpty ? note : 'Documents re-submitted',
          createdAt: 'Just now',
        ),
        ...cur.history,
      ],
    );
    _apps[idx] = updated;
    return updated;
  }

  @override
  Future<ApplicationRecord> confirmProviderOtp(int appId, String otp) async {
    final idx = _apps.indexWhere((a) => a.id == appId);
    final cur = _apps[idx];
    final updated = ApplicationRecord(
      id: cur.id,
      appUid: cur.appUid,
      campaignId: cur.campaignId,
      campaignTitle: cur.campaignTitle,
      customerName: cur.customerName,
      customerMobile: cur.customerMobile,
      status: 'Verification Successful',
      verificationStatus: 'successful',
      providerOtpEnabled: cur.providerOtpEnabled,
      commissionSnapshot: cur.commissionSnapshot,
      managerName: cur.managerName,
      createdAt: cur.createdAt,
    );
    _apps[idx] = updated;
    return updated;
  }

  @override
  Future<ApplicationRecord> markSessionCompleted(int appId) async {
    final idx = _apps.indexWhere((a) => a.id == appId);
    final cur = _apps[idx];
    final updated = ApplicationRecord(
      id: cur.id,
      appUid: cur.appUid,
      campaignId: cur.campaignId,
      campaignTitle: cur.campaignTitle,
      customerName: cur.customerName,
      customerMobile: cur.customerMobile,
      status: cur.status,
      sessionAction: cur.sessionAction ?? 'push_admin_review',
      verificationStatus: cur.verificationStatus,
      providerOtpEnabled: cur.providerOtpEnabled,
      commissionSnapshot: cur.commissionSnapshot,
      managerName: cur.managerName,
      completedAt: '2026-12-30 14:30:00',
      agentCompletedAt: '2026-12-30 14:30:00',
      reviewUrl: 'https://we0.site/review.php?token=testtoken123456',
      canAgentMarkComplete: false,
      hasMyReview: false,
      createdAt: cur.createdAt,
      notes: [
        ApplicationChatNote(
          id: ++_seq,
          userId: _agent.id,
          authorName: _agent.fullName,
          authorRole: 'field_agent',
          note:
              'Session marked as completed. Submit your review here: https://we0.site/review.php?token=testtoken123456',
          messageType: 'system',
          createdAt: '2026-12-30 14:30:00',
        ),
        ...cur.notes,
      ],
    );
    _apps[idx] = updated;
    return updated;
  }

  @override
  Future<ApplicationRecord> submitApplicationReview({
    required int appId,
    required int overallRating,
    required int qBehavior,
    required int qProfessionalism,
    required int qCommunication,
    required int qSpeed,
    String adminMessage = '',
  }) async {
    final idx = _apps.indexWhere((a) => a.id == appId);
    final cur = _apps[idx];
    final rev = ApplicationReview(
      id: ++_seq,
      applicationId: appId,
      overallRating: overallRating,
      qBehavior: qBehavior,
      qProfessionalism: qProfessionalism,
      qCommunication: qCommunication,
      qSpeed: qSpeed,
      adminMessage: adminMessage,
      reviewerName: _agent.fullName,
      revieweeName: cur.managerName,
      createdAt: '2026-12-30 14:31:00',
    );
    final updated = ApplicationRecord(
      id: cur.id,
      appUid: cur.appUid,
      campaignId: cur.campaignId,
      campaignTitle: cur.campaignTitle,
      customerName: cur.customerName,
      customerMobile: cur.customerMobile,
      status: cur.status,
      sessionAction: cur.sessionAction,
      verificationStatus: cur.verificationStatus,
      providerOtpEnabled: cur.providerOtpEnabled,
      commissionSnapshot: cur.commissionSnapshot,
      managerName: cur.managerName,
      completedAt: cur.completedAt,
      agentCompletedAt: cur.agentCompletedAt,
      reviewUrl: cur.reviewUrl,
      canAgentMarkComplete: false,
      hasMyReview: true,
      myReview: rev,
      createdAt: cur.createdAt,
      notes: cur.notes,
    );
    _apps[idx] = updated;
    return updated;
  }

  @override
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
    _seq++;
    final rec = ApplicationRecord(
      id: _seq,
      appUid: 'APP$_seq',
      campaignId: campaign.id,
      campaignTitle: campaign.title,
      customerName: customerName,
      customerMobile: customerMobile,
      customerEmail: customerEmail,
      status: saveAsDraft ? 'Draft' : 'Queued',
      queuePosition: saveAsDraft ? null : 1,
      verificationStatus: 'none',
      providerOtpEnabled: campaign.providerOtpEnabled,
      commissionSnapshot: campaign.commissionAmount,
      createdAt: 'Just now',
      formData: formData,
    );
    _apps.insert(0, rec);
    return rec;
  }

  @override
  Future<ApplicationRecord> launchDraftApplication(int appId) async {
    final idx = _apps.indexWhere((a) => a.id == appId);
    final cur = _apps[idx];
    final updated = ApplicationRecord(
      id: cur.id,
      appUid: cur.appUid,
      campaignId: cur.campaignId,
      campaignTitle: cur.campaignTitle,
      customerName: cur.customerName,
      customerMobile: cur.customerMobile,
      status: 'Queued',
      queuePosition: 1,
      verificationStatus: cur.verificationStatus,
      providerOtpEnabled: cur.providerOtpEnabled,
      commissionSnapshot: cur.commissionSnapshot,
      createdAt: cur.createdAt,
      formData: cur.formData,
    );
    _apps[idx] = updated;
    return updated;
  }

  @override
  Future<(WalletSummary, List<WalletTransaction>, List<WithdrawalRequest>)>
  fetchWallet() async {
    return (
      const WalletSummary(
        currency: 'INR',
        totalCredits: 1240.00,
        totalDebits: 0.0,
        pendingWithdrawals: 0.0,
        availableBalance: 1240.00,
      ),
      const <WalletTransaction>[],
      const <WithdrawalRequest>[],
    );
  }

  final List<AppNotification> _notifications = [
    const AppNotification(
      id: 1,
      eventType: 'campaign_published',
      title: 'Campaign Live',
      body: 'Smart Broadband Fiber Lead is live.',
      isRead: false,
      createdAt: 'Just now',
    ),
  ];

  @override
  Future<List<AppNotification>> fetchNotifications() async =>
      List.unmodifiable(_notifications);

  @override
  Future<void> markAllNotificationsRead() async {
    for (var i = 0; i < _notifications.length; i++) {
      _notifications[i] = _notifications[i].copyWith(isRead: true);
    }
  }

  @override
  Future<void> markNotificationRead(int notifId) async {
    for (var i = 0; i < _notifications.length; i++) {
      if (_notifications[i].id == notifId) {
        _notifications[i] = _notifications[i].copyWith(isRead: true);
      }
    }
  }
}

void main() {
  setUp(() {
    SharedPreferences.setMockInitialValues({});
  });

  testWidgets(
    'Full Agent Onboarding, OTP Login, Navigation, Queue, OTP & Wallet Flow',
    (tester) async {
      final store = AgentStore(
        repositoryOverride: _TestAgentRepository(),
        tokenStoreOverride: SecureTokenStore(usePlatformStorage: false),
      );
      store.initialized = true;
      store.onboardingSeen = false;

      await tester.pumpWidget(
        PulseFlowAgentApp(storeOverride: store, skipSplash: true),
      );
      await tester.pumpAndSettle();

      // 1. Onboarding screen
      expect(find.text('Live Campaigns'), findsOneWidget);
      await tester.tap(find.text('Skip'));
      await tester.pumpAndSettle();

      // 2. OTP Login screen via Agent ID (no test mode or URL settings)
      expect(find.text('Agent Sign In'), findsOneWidget);
      expect(find.text('Preview Mode'), findsNothing);
      expect(find.text('API Endpoint'), findsNothing);

      await tester.enterText(find.byType(TextField).first, 'AG0101');
      await tester.tap(find.text('Send OTP'));
      await tester.pumpAndSettle();

      await tester.enterText(find.byType(TextField).at(1), '123456');
      await tester.tap(find.text('Verify & Continue'));
      await tester.pumpAndSettle();

      // 3. Home Dashboard
      expect(find.textContaining('Hello,'), findsOneWidget);
      expect(find.textContaining('1240.00'), findsOneWidget);

      // 4. Campaigns -> Details -> Join Queue -> Add New Lead
      await tester.tap(find.text('Campaigns'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Smart Broadband Fiber Lead'));
      await tester.pumpAndSettle();
      expect(find.text('Campaign Details'), findsOneWidget);

      await tester.ensureVisible(find.text('Join Queue'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Join Queue'));
      await tester.pumpAndSettle();
      expect(find.text('Join Campaign Queue'), findsOneWidget);
      await tester.tap(find.text('Add New Lead'));
      await tester.pumpAndSettle();
      expect(find.text('Customer Details'), findsOneWidget);

      final textFields = find.byType(TextFormField);
      await tester.enterText(textFields.at(0), 'Ananya Roy');
      await tester.enterText(textFields.at(1), '9830099887');
      await tester.enterText(textFields.at(3), 'Sector V Salt Lake');
      await tester.ensureVisible(find.byType(DropdownButtonFormField<String>));
      await tester.tap(find.byType(DropdownButtonFormField<String>));
      await tester.pumpAndSettle();
      await tester.tap(find.text('200 Mbps Pro').last);
      await tester.pumpAndSettle();

      await tester.scrollUntilVisible(
        find.text('Submit to Queue'),
        200,
        scrollable: find
            .descendant(
              of: find.byType(Form),
              matching: find.byType(Scrollable),
            )
            .first,
      );
      await tester.tap(find.text('Submit to Queue'));
      await tester.pumpAndSettle();
      expect(find.text('Application Queued'), findsOneWidget);

      await tester.tap(find.text('Track Live Queue'));
      await tester.pumpAndSettle();

      // 5. Live Queue & Provider OTP verification
      expect(find.text('Live Queue'), findsOneWidget);
      await tester.scrollUntilVisible(
        find.text('Verify Provider OTP'),
        200,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.ensureVisible(find.text('Verify Provider OTP'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Verify Provider OTP'));
      await tester.pumpAndSettle();
      expect(find.text('Provider OTP Verification'), findsOneWidget);

      await tester.enterText(
        find.descendant(
          of: find.byType(AlertDialog),
          matching: find.byType(TextField),
        ),
        '654321',
      );
      await tester.tap(find.text('Verify OTP'));
      await tester.pumpAndSettle();
      expect(find.text('Campaign Verified'), findsOneWidget);
      await tester.tap(find.text('Dismiss'));
      await tester.pumpAndSettle();
      expect(find.text('Verified'), findsWidgets);

      await tester.pump(const Duration(seconds: 5));
      await tester.pumpAndSettle();

      // 5b. Open Chat Screen & send agent message
      await tester.scrollUntilVisible(
        find.text('Open Chat').first,
        200,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.ensureVisible(find.text('Open Chat').first);
      await tester.pumpAndSettle();
      await tester.tap(find.text('Open Chat').first);
      await tester.pumpAndSettle();
      await tester.enterText(
        find.byType(TextField).last,
        'Customer KYC completed cleanly',
      );
      await tester.tap(find.byIcon(Icons.send_rounded));
      await tester.pumpAndSettle();
      expect(find.text('Customer KYC completed cleanly'), findsOneWidget);
      await tester.pageBack();
      await tester.pumpAndSettle();

      // 5c. Save Draft -> Join Queue -> Select Existing Pending Lead
      await tester.tap(find.text('Campaigns'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Smart Broadband Fiber Lead'));
      await tester.pumpAndSettle();
      await tester.ensureVisible(find.text('Join Queue'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Join Queue'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Add New Lead'));
      await tester.pumpAndSettle();

      final draftFields = find.byType(TextFormField);
      await tester.enterText(draftFields.at(0), 'Priya Sen');
      await tester.enterText(draftFields.at(1), '9830011223');
      await tester.scrollUntilVisible(
        find.text('Save for Later (Draft)'),
        200,
        scrollable: find
            .descendant(
              of: find.byType(Form),
              matching: find.byType(Scrollable),
            )
            .first,
      );
      await tester.tap(find.text('Save for Later (Draft)'));
      await tester.pumpAndSettle();
      expect(find.text('Saved for Later (Draft)'), findsOneWidget);
      await tester.tap(find.text('Go to Queue & Drafts'));
      await tester.pumpAndSettle();

      await tester.scrollUntilVisible(
        find.text('Proceed Saved Draft Lead'),
        -200,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.tap(find.text('Proceed Saved Draft Lead'));
      await tester.pumpAndSettle();
      expect(find.text('Choose Lead to Proceed'), findsOneWidget);
      await tester.tap(find.text('Priya Sen'));
      await tester.pumpAndSettle();
      await tester.scrollUntilVisible(
        find.text('Send to Queue'),
        200,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.ensureVisible(find.text('Send to Queue'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Send to Queue'));
      await tester.pumpAndSettle();
      expect(find.text('Priya Sen • 9830011223'), findsWidgets);

      // 6. Wallet & Withdrawal
      await tester.tap(find.text('Wallet'));
      await tester.pumpAndSettle();
      expect(find.text('Wallet & Earnings'), findsOneWidget);
      await tester.tap(find.text('Withdraw Funds'));
      await tester.pumpAndSettle();
      expect(find.text('Request Withdrawal'), findsOneWidget);
      Navigator.of(tester.element(find.text('Request Withdrawal'))).pop();
      await tester.pumpAndSettle();

      // 7. Profile -> Notifications (no Preview/Backend Integration settings)
      await tester.tap(find.text('Profile'));
      await tester.pumpAndSettle();
      expect(find.text('Profile & Settings'), findsOneWidget);
      expect(find.text('Account is Active'), findsOneWidget);
      expect(find.text('Backend Integration'), findsNothing);
      await tester.ensureVisible(find.text('Notifications'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Notifications'));
      await tester.pumpAndSettle();
      expect(find.text('Notifications'), findsOneWidget);

      store.dispose();
    },
  );

  test('Handles PDO stringified numeric JSON fields safely', () {
    final c = Campaign.fromJson({
      'id': '12',
      'title': 'Stringified Campaign',
      'category': 'Finance',
      'commission_amount': '275.50',
      'provider_otp_enabled': '1',
      'priority_weight': '4',
      'visibility': 'need_approval',
      'agent_access_status': 'approved',
    });
    expect(c.id, 12);
    expect(c.commissionAmount, 275.50);
    expect(c.providerOtpEnabled, isTrue);

    final doc = ApplicationDocument.fromJson({
      'id': '21',
      'field_key': 'pan_front',
      'original_name': 'pan.jpg',
      'mime_type': 'image/jpeg',
      'file_size': '20480',
    });
    expect(doc.fileSize, 20480);
  });

  test(
    'Hardcoded https://we0.site/api/v1 endpoint & persistent login durability',
    () async {
      expect(ApiClient.baseUrl, 'https://we0.site/api/v1');

      final tokenStore = SecureTokenStore(usePlatformStorage: false);
      await tokenStore.writeToken('persistent_tok_123');
      expect(await tokenStore.readToken(), 'persistent_tok_123');

      final repo = _TestAgentRepository();
      final store = AgentStore(
        repositoryOverride: repo,
        tokenStoreOverride: tokenStore,
      );
      await store.bootstrap();
      expect(store.authenticated, isTrue);

      // Transient 401 on a non-auth endpoint must NOT log user out if /auth/me succeeds
      repo.failNextCampaigns401 = true;
      await store.refreshAll(silent: true);
      expect(store.authenticated, isTrue);

      // Confirmed 401 on /auth/me DOES log user out cleanly
      repo.failNextCampaigns401 = true;
      repo.failMe401 = true;
      await store.refreshAll(silent: true);
      expect(store.authenticated, isFalse);

      await tokenStore.writeToken('another_tok');
      await tokenStore.clearToken();
      expect(await tokenStore.readToken(), isNull);
      store.dispose();
    },
  );

  testWidgets(
    'Chat attachment upload and Documents Required re-upload & re-verify flow',
    (tester) async {
      final tmpDir = Directory.systemTemp.createTempSync('pf_widget_doc_');
      final samplePdf = File('${tmpDir.path}/pan_reupload.pdf');
      samplePdf.writeAsBytesSync('%PDF-1.4\n%%EOF\n'.codeUnits);

      const channel = MethodChannel('com.pulseflow.in/alert_sound');
      TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
          .setMockMethodCallHandler(channel, (call) async {
            if (call.method == 'pickDocument') {
              return <String, dynamic>{
                'path': samplePdf.path,
                'name': 'pan_reupload.pdf',
              };
            }
            return true;
          });

      try {
        final repo = _TestAgentRepository();
        const docsApp = ApplicationRecord(
          id: 502,
          appUid: 'APPDOCS01',
          campaignId: 3,
          campaignTitle: 'Smart Broadband Fiber Lead',
          customerName: 'Rohan Roy',
          customerMobile: '9830011224',
          status: 'Documents Required',
          verificationStatus: 'pending',
          providerOtpEnabled: false,
          commissionSnapshot: 220.0,
          managerName: 'Priya Nair',
          createdAt: '2026-12-30 10:00:00',
          formData: {'install_address': 'Salt Lake Sector V', 'plan_tier': '200 Mbps Pro'},
          documents: [
            ApplicationDocument(
              id: 701,
              fieldKey: 'kyc_pdf',
              originalName: 'blurry_pan.pdf',
              mimeType: 'application/pdf',
              fileSize: 2048,
            ),
          ],
          history: [
            ApplicationHistoryItem(
              fromStatus: 'Processing',
              toStatus: 'Documents Required',
              actorName: 'Priya Nair',
              note: 'Please upload clear PAN PDF',
              createdAt: '2026-12-30 10:05:00',
            ),
          ],
          fields: [
            CampaignField(
              id: 31,
              fieldKey: 'install_address',
              label: 'Installation Address',
              fieldType: CampaignFieldType.text,
              isRequired: true,
            ),
            CampaignField(
              id: 33,
              fieldKey: 'kyc_pdf',
              label: 'KYC Document',
              fieldType: CampaignFieldType.file,
              isRequired: true,
            ),
          ],
        );
        repo._apps.add(docsApp);

        final store = AgentStore(
          repositoryOverride: repo,
          tokenStoreOverride: SecureTokenStore(usePlatformStorage: false),
        );
        store.authenticated = true;
        store.initialized = true;
        store.onboardingSeen = true;
        store.applications = List<ApplicationRecord>.from(repo._apps);

        // 1. Test Chat attachment pre-upload progress + send lock + send
        await tester.pumpWidget(
          MaterialApp(
            home: ApplicationChatScreen(store: store, application: docsApp),
          ),
        );
        await tester.pumpAndSettle();
        expect(find.text('Re-Upload Required Documents'), findsOneWidget);

        final uploadGate = Completer<ApplicationDocument>();
        repo.nextUploadCompleter = uploadGate;

        await tester.tap(find.byIcon(Icons.attach_file_rounded));
        await tester.pumpAndSettle();
        await tester.tap(find.text('PDF or Document File'));
        await tester.pump();
        await tester.pump(const Duration(milliseconds: 50));

        expect(find.text('pan_reupload.pdf'), findsOneWidget);
        expect(find.text('Uploading 60%...'), findsOneWidget);
        expect(find.byType(LinearProgressIndicator), findsOneWidget);

        // Send button MUST be disabled while file upload is in progress
        final sendBtnUploading = tester.widget<FilledButton>(
          find.byType(FilledButton).last,
        );
        expect(sendBtnUploading.onPressed, isNull);

        // Finish upload -> Ready to send & Send button enabled
        uploadGate.complete(
          const ApplicationDocument(
            id: 901,
            fieldKey: 'chat_attachment',
            originalName: 'pan_reupload.pdf',
            mimeType: 'application/pdf',
            fileSize: 2048,
          ),
        );
        await tester.pumpAndSettle();
        expect(find.text('Uploaded • Ready to send'), findsOneWidget);

        final sendBtnReady = tester.widget<FilledButton>(
          find.byType(FilledButton).last,
        );
        expect(sendBtnReady.onPressed, isNotNull);

        await tester.tap(find.byIcon(Icons.send_rounded));
        await tester.pumpAndSettle();
        expect(find.text('pan_reupload.pdf'), findsWidgets);

        // 2. Test DocumentResubmitScreen re-upload & submit for re-verification
        await tester.tap(find.text('Re-Upload Required Documents'));
        await tester.pumpAndSettle();
        expect(find.text('Re-Upload Documents'), findsOneWidget);
        expect(find.textContaining('Please upload clear PAN PDF'), findsOneWidget);

        await tester.tap(find.text('Re-Upload Document'));
        await tester.pumpAndSettle();
        await tester.tap(find.text('Choose PDF / Document File'));
        await tester.pumpAndSettle();
        expect(find.text('New File Ready'), findsOneWidget);

        await tester.scrollUntilVisible(
          find.text('Submit for Re-Verification'),
          200,
          scrollable: find
              .descendant(
                of: find.byType(Form),
                matching: find.byType(Scrollable),
              )
              .first,
        );
        await tester.ensureVisible(find.text('Submit for Re-Verification'));
        await tester.pumpAndSettle();
        await tester.tap(find.text('Submit for Re-Verification'));
        await tester.pumpAndSettle();
        expect(find.text('Documents Re-Submitted'), findsOneWidget);
        expect(find.text('Open Live Chat'), findsOneWidget);

        store.dispose();
      } finally {
        TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
            .setMockMethodCallHandler(channel, null);
        tmpDir.deleteSync(recursive: true);
      }
    },
  );

  testWidgets(
    'Commission credited popup shows only once across restarts and marks notification read',
    (tester) async {
      SharedPreferences.setMockInitialValues({
        'onboarding_seen': true,
        'user_id': 101,
      });
      final tokenStore = SecureTokenStore(usePlatformStorage: false);
      await tokenStore.writeToken('persistent_tok_456');

      final repo = _TestAgentRepository();
      repo._notifications.add(
        const AppNotification(
          id: 99,
          eventType: 'commission_credited',
          title: 'Commission Credited',
          body: 'HDFC Digital Savings • +INR 300 added',
          deepLink: 'pulseflow://wallet',
          isRead: false,
          createdAt: 'Just now',
        ),
      );

      final store1 = AgentStore(
        repositoryOverride: repo,
        tokenStoreOverride: tokenStore,
      );
      await store1.bootstrap();

      await tester.pumpWidget(
        PulseFlowAgentApp(storeOverride: store1, skipSplash: true),
      );
      await tester.pumpAndSettle();

      // Popup appears once when unread commission_credited notification arrives
      expect(find.text('Commission Credited'), findsOneWidget);
      expect(find.text('Open Wallet'), findsOneWidget);

      // Tapping Open Wallet dismisses popup, switches to Wallet, and marks #99 read
      await tester.tap(find.text('Open Wallet'));
      await tester.pumpAndSettle();

      expect(find.text('Open Wallet'), findsNothing);
      expect(find.text('Wallet & Earnings'), findsOneWidget);
      expect(repo._notifications.firstWhere((n) => n.id == 99).isRead, isTrue);
      expect(store1.activeOutcomePrompt, isNull);

      // Subsequent refreshes must NOT reopen the popup
      await store1.refreshAll(silent: true);
      await tester.pumpAndSettle();
      expect(find.text('Open Wallet'), findsNothing);
      store1.dispose();

      // Reopening the app fresh (cold start) even with a new AgentStore must NOT reopen
      final store2 = AgentStore(
        repositoryOverride: repo,
        tokenStoreOverride: tokenStore,
      );
      store2.onboardingSeen = true;
      await store2.bootstrap();
      await tester.pumpWidget(
        PulseFlowAgentApp(storeOverride: store2, skipSplash: true),
      );
      await tester.pumpAndSettle();
      expect(find.text('Open Wallet'), findsNothing);
      store2.dispose();
    },
  );

  testWidgets(
    'Chat hidden before manager starts application & Back returns Home before double-tap exit',
    (tester) async {
      SharedPreferences.setMockInitialValues({
        'onboarding_seen': true,
        'user_id': 101,
      });
      final tokenStore = SecureTokenStore(usePlatformStorage: false);
      await tokenStore.writeToken('persistent_tok_789');

      final repo = _TestAgentRepository();
      repo._apps
        ..clear()
        ..addAll(const [
          ApplicationRecord(
            id: 601,
            appUid: 'APPQ01',
            campaignId: 3,
            campaignTitle: 'Smart Broadband Fiber Lead',
            customerName: 'Queued Lead',
            customerMobile: '9830000001',
            status: 'Queued',
            queuePosition: 1,
            verificationStatus: 'none',
            providerOtpEnabled: false,
            commissionSnapshot: 220.0,
            createdAt: '2026-12-30 12:00:00',
          ),
          ApplicationRecord(
            id: 602,
            appUid: 'APPA02',
            campaignId: 3,
            campaignTitle: 'Smart Broadband Fiber Lead',
            customerName: 'Assigned Lead',
            customerMobile: '9830000002',
            status: 'Assigned',
            verificationStatus: 'none',
            providerOtpEnabled: false,
            commissionSnapshot: 220.0,
            managerName: 'Priya Nair',
            createdAt: '2026-12-30 12:05:00',
          ),
          ApplicationRecord(
            id: 603,
            appUid: 'APPP03',
            campaignId: 3,
            campaignTitle: 'Smart Broadband Fiber Lead',
            customerName: 'Started Lead',
            customerMobile: '9830000003',
            status: 'Processing',
            verificationStatus: 'none',
            providerOtpEnabled: false,
            commissionSnapshot: 220.0,
            managerName: 'Priya Nair',
            createdAt: '2026-12-30 12:10:00',
          ),
        ]);

      final store = AgentStore(
        repositoryOverride: repo,
        tokenStoreOverride: tokenStore,
      );
      await store.bootstrap();
      await store.refreshAll();

      await tester.pumpWidget(
        PulseFlowAgentApp(storeOverride: store, skipSplash: true),
      );
      await tester.pumpAndSettle();

      // Switch to Queue tab
      await tester.tap(find.text('Queue'));
      await tester.pumpAndSettle();

      // Queued & Assigned must NOT show Open Chat; Processing MUST show Open Chat (exact 1 widget)
      await tester.scrollUntilVisible(
        find.text('Open Chat'),
        200,
        scrollable: find.byType(Scrollable).first,
      );
      expect(find.text('Open Chat'), findsOneWidget);

      // System Back from Queue tab navigates to Home first (Hello, ... visible)
      await TestWidgetsFlutterBinding.instance.handlePopRoute();
      await tester.pumpAndSettle();
      expect(find.textContaining('Hello,'), findsOneWidget);

      // System Back on Home asks for double tap instead of closing immediately
      await TestWidgetsFlutterBinding.instance.handlePopRoute();
      await tester.pumpAndSettle();
      expect(find.text('Press back again to exit PulseFlow'), findsOneWidget);
      await tester.pump(const Duration(seconds: 4));

      store.dispose();
    },
  );

  testWidgets(
    'Session action unlocks Mark Completed -> clickable Review hyperlink opens survey & saves 1-5 ratings',
    (tester) async {
      SharedPreferences.setMockInitialValues({
        'onboarding_seen': true,
        'user_id': 101,
      });
      final tokenStore = SecureTokenStore(usePlatformStorage: false);
      await tokenStore.writeToken('test_token_ok');
      final repo = _TestAgentRepository();
      repo._apps
        ..clear()
        ..addAll(const [
          ApplicationRecord(
            id: 710,
            appUid: 'APPR710',
            campaignId: 3,
            campaignTitle: 'Smart Broadband Fiber Lead',
            customerName: 'Vikram Roy',
            customerMobile: '9831112233',
            status: 'Pending Admin Review',
            sessionAction: 'push_admin_review',
            verificationStatus: 'none',
            providerOtpEnabled: false,
            commissionSnapshot: 220.0,
            managerName: 'Priya Nair',
            canAgentMarkComplete: true,
            createdAt: '2026-12-30 14:20:00',
          ),
        ]);

      final store = AgentStore(
        repositoryOverride: repo,
        tokenStoreOverride: tokenStore,
      );
      await store.bootstrap();
      await store.refreshAll();

      await tester.pumpWidget(
        MaterialApp(
          home: ApplicationChatScreen(
            store: store,
            application: store.applications.first,
          ),
        ),
      );
      await tester.pumpAndSettle();

      // Mark as Completed button visible once manager picked session action
      expect(find.text('Mark as Completed'), findsOneWidget);
      await tester.tap(find.text('Mark as Completed'));
      await tester.pumpAndSettle();

      // Review hyperlink appears inside completion card & chat composer is closed
      expect(find.text('Session Completed — Chat Closed'), findsOneWidget);
      expect(find.text('Tap here to Review & Rate Agent →'), findsOneWidget);
      await tester.tap(find.text('Tap here to Review & Rate Agent →'));
      await tester.pumpAndSettle();

      // Dedicated Review page opens with 1-5 overall rating, 4 questions & admin message
      expect(find.byType(ReviewFeedbackScreen), findsOneWidget);
      expect(find.text('Overall Rating (1 to 5)'), findsOneWidget);
      expect(
        find.text('1. How was the behavior & politeness?'),
        findsOneWidget,
      );
      expect(
        find.text('2. How professional was the handling?'),
        findsOneWidget,
      );

      // Select 4 stars for overall & scroll to Additional Message for Admin + Submit
      await tester.tap(find.byKey(const ValueKey('overall_4')));
      await tester.pump();
      await tester.scrollUntilVisible(
        find.text('Submit Review'),
        250,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.pumpAndSettle();
      await tester.enterText(
        find.byType(TextFormField),
        'Very polite and smooth verification.',
      );
      await tester.tap(find.text('Submit Review'));
      await tester.pumpAndSettle();

      expect(store.applications.first.hasMyReview, isTrue);
      expect(store.applications.first.myReview?.overallRating, 4);
      expect(
        store.applications.first.myReview?.adminMessage,
        'Very polite and smooth verification.',
      );
      await tester.pump(const Duration(seconds: 4));

      store.dispose();
    },
  );

  testWidgets(
    'Processing started triggers LIVE DESK banner with Open Live Chat CTA',
    (tester) async {
      SharedPreferences.setMockInitialValues({
        'onboarding_seen': true,
        'user_id': 101,
      });
      final tokenStore = SecureTokenStore(usePlatformStorage: false);
      await tokenStore.writeToken('live_desk_tok');

      final repo = _TestAgentRepository();
      repo._notifications.add(
        const AppNotification(
          id: 145,
          eventType: 'processing_started',
          title: 'LIVE NOW · Manager Started Session',
          body: 'Riya Chatterjee desk is open — tap now to join live chat!',
          deepLink: 'pulseflow://application/501/chat',
          isRead: false,
          createdAt: 'Just now',
        ),
      );

      final store = AgentStore(
        repositoryOverride: repo,
        tokenStoreOverride: tokenStore,
      );
      await store.bootstrap();

      await tester.pumpWidget(
        PulseFlowAgentApp(storeOverride: store, skipSplash: true),
      );
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 250));

      expect(find.text('LIVE DESK'), findsOneWidget);
      expect(find.text('Open Live Chat'), findsOneWidget);

      await tester.tap(find.text('Skip'));
      await tester.pumpAndSettle();

      expect(find.text('LIVE DESK'), findsNothing);
      store.dispose();
    },
  );
}
