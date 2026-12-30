import 'package:flutter/material.dart';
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
import 'package:pulseflow_agent/state/agent_store.dart';
import 'package:shared_preferences/shared_preferences.dart';

class _TestAgentRepository extends AgentRepository {
  bool failNextCampaigns401 = false;
  bool failMe401 = false;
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
  Future<ApplicationRecord> sendChatMessage(
    int appId,
    String message, {
    String? filePath,
    String? fileName,
  }) async {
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
      verificationStatus: cur.verificationStatus,
      providerOtpEnabled: cur.providerOtpEnabled,
      commissionSnapshot: cur.commissionSnapshot,
      managerName: cur.managerName,
      createdAt: cur.createdAt,
      notes: [
        ...cur.notes,
        ApplicationChatNote(
          id: ++_seq,
          userId: _agent.id,
          authorName: _agent.fullName,
          authorRole: 'field_agent',
          note: message,
          createdAt: 'Just now',
        ),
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
  Future<ApplicationRecord> submitApplication({
    required Campaign campaign,
    required String customerName,
    required String customerMobile,
    String? customerEmail,
    required Map<String, String> formData,
    bool saveAsDraft = false,
    Map<String, String> filePaths = const {},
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

  @override
  Future<List<AppNotification>> fetchNotifications() async => const [
    AppNotification(
      id: 1,
      eventType: 'campaign_published',
      title: 'Campaign Live',
      body: 'Smart Broadband Fiber Lead is live.',
      isRead: false,
      createdAt: 'Just now',
    ),
  ];

  @override
  Future<void> markAllNotificationsRead() async {}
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

      await tester.tap(find.text('Proceed Saved Draft Lead'));
      await tester.pumpAndSettle();
      expect(find.text('Choose Lead to Proceed'), findsOneWidget);
      await tester.tap(find.text('Priya Sen'));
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
}
