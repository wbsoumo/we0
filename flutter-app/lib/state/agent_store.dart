import 'dart:async';
import 'package:flutter/foundation.dart';
import 'package:shared_preferences/shared_preferences.dart';
import '../core/network/api_client.dart';
import '../core/notifications/fcm_service.dart';
import '../core/storage/secure_token_store.dart';
import '../data/models/agent_user.dart';
import '../data/models/app_notification.dart';
import '../data/models/application_record.dart';
import '../data/models/campaign.dart';
import '../data/models/wallet_models.dart';
import '../data/repositories/agent_repository.dart';

class AgentStore extends ChangeNotifier {
  final ApiClient apiClient;
  final SecureTokenStore tokenStore;
  late final AgentRepository repository;

  bool initialized = false;
  bool onboardingSeen = false;
  bool authenticated = false;
  bool loading = false;
  String? errorMessage;

  AgentUser? user;
  List<Campaign> campaigns = [];
  List<ApplicationRecord> applications = [];
  WalletSummary? walletSummary;
  List<WalletTransaction> transactions = [];
  List<WithdrawalRequest> withdrawals = [];
  List<AppNotification> notifications = [];

  Timer? _pollTimer;
  int pollIntervalSeconds = 4;
  String _lastSyncToken = '';
  String? pendingDeepLink;
  void Function(String deepLink)? onDeepLinkRequested;

  AgentStore({bool previewMode = false, SecureTokenStore? tokenStoreOverride})
      : apiClient = ApiClient(),
        tokenStore = tokenStoreOverride ?? SecureTokenStore(usePlatformStorage: !previewMode) {
    repository = AgentRepository(apiClient: apiClient, previewMode: previewMode);
    FcmService.instance.onTokenRegistered = (token) => syncDeviceToken(token);
    FcmService.instance.onForegroundMessage = () => refreshAll(silent: true);
    FcmService.instance.onDeepLink = (dl) => dispatchDeepLink(dl);
  }

  void dispatchDeepLink(String deepLink) {
    if (deepLink.isEmpty) return;
    if (onDeepLinkRequested != null && authenticated) {
      onDeepLinkRequested!(deepLink);
    } else {
      pendingDeepLink = deepLink;
    }
  }

  bool get previewMode => repository.previewMode;
  String get baseUrl => apiClient.baseUrl;

  int get unreadNotificationCount => notifications.where((n) => !n.isRead).length;
  List<ApplicationRecord> get queuedAndActiveApplications => applications
      .where((a) => const [
            'Submitted',
            'Queued',
            'Assigned',
            'Processing',
            'Verification Pending',
            'Verification Successful',
            'Verification Failed',
            'In Review',
          ].contains(a.status))
      .toList();

  Future<void> bootstrap() async {
    final prefs = await SharedPreferences.getInstance();
    onboardingSeen = prefs.getBool('onboarding_seen') ?? false;
    final savedUrl = prefs.getString('api_base_url');
    if (savedUrl != null && savedUrl.isNotEmpty) {
      apiClient.baseUrl = savedUrl;
    }
    repository.previewMode = prefs.getBool('preview_mode') ?? false;

    final savedToken = await tokenStore.readToken();
    if (savedToken != null && savedToken.isNotEmpty) {
      apiClient.bearerToken = savedToken;
      authenticated = true;
      user = AgentUser(
        id: prefs.getInt('user_id') ?? 101,
        fullName: prefs.getString('user_name') ?? 'Aarav Sen',
        mobile: prefs.getString('user_mobile') ?? '9876543210',
        email: prefs.getString('user_email'),
        role: 'field_agent',
        status: 'active',
      );
      await refreshAll();
      await syncDeviceToken();
      startPolling();
    }
    initialized = true;
    notifyListeners();
  }

  Future<void> syncDeviceToken([String? explicitToken]) async {
    if (!authenticated || repository.previewMode) return;
    final token = explicitToken ?? await FcmService.instance.fetchToken();
    if (token == null || token.isEmpty) return;
    try {
      final uuid = await tokenStore.getOrCreateDeviceUuid();
      await repository.registerDeviceToken(deviceUuid: uuid, fcmToken: token);
    } catch (_) {}
  }

  Future<void> completeOnboarding() async {
    onboardingSeen = true;
    final prefs = await SharedPreferences.getInstance();
    await prefs.setBool('onboarding_seen', true);
    notifyListeners();
  }

  Future<void> updateBackendConfig({required bool usePreview, required String url}) async {
    repository.previewMode = usePreview;
    apiClient.baseUrl = url.trim().isEmpty ? apiClient.baseUrl : url.trim();
    final prefs = await SharedPreferences.getInstance();
    await prefs.setBool('preview_mode', usePreview);
    await prefs.setString('api_base_url', apiClient.baseUrl);
    notifyListeners();
  }

  Future<String?> requestOtp(String mobile) async {
    return repository.requestOtp(mobile);
  }

  Future<void> verifyOtp(String mobile, String otp) async {
    final fcm = await FcmService.instance.fetchToken();
    final (token, loggedUser) = await repository.verifyOtp(mobile, otp, fcmToken: fcm);
    apiClient.bearerToken = token;
    user = loggedUser;
    authenticated = true;

    await tokenStore.writeToken(token);
    final prefs = await SharedPreferences.getInstance();
    await prefs.setInt('user_id', loggedUser.id);
    await prefs.setString('user_name', loggedUser.fullName);
    await prefs.setString('user_mobile', loggedUser.mobile);
    if (loggedUser.email != null) {
      await prefs.setString('user_email', loggedUser.email!);
    }

    await refreshAll();
    await syncDeviceToken(fcm);
    startPolling();
    notifyListeners();
  }

  Future<void> logout() async {
    stopPolling();
    await repository.logout();
    authenticated = false;
    user = null;
    await tokenStore.clearToken();
    notifyListeners();
  }

  Future<void> refreshAll({bool silent = false}) async {
    if (!authenticated) return;
    if (!silent) {
      loading = true;
      errorMessage = null;
      notifyListeners();
    }
    try {
      final results = await Future.wait([
        repository.fetchLiveCampaigns(),
        repository.fetchApplications(),
        repository.fetchWallet(),
        repository.fetchNotifications(),
      ]);
      campaigns = results[0] as List<Campaign>;
      applications = results[1] as List<ApplicationRecord>;
      final walletTuple = results[2] as (WalletSummary, List<WalletTransaction>, List<WithdrawalRequest>);
      walletSummary = walletTuple.$1;
      transactions = walletTuple.$2;
      withdrawals = walletTuple.$3;
      notifications = results[3] as List<AppNotification>;
      errorMessage = null;
      _updateAdaptiveInterval();
    } catch (e) {
      errorMessage = e.toString();
    } finally {
      loading = false;
      notifyListeners();
    }
  }

  Future<void> _adaptiveQueueTick() async {
    if (!authenticated || repository.previewMode) return;
    try {
      final res = await repository.fetchLiveQueue();
      final nextSec = (res['poll_interval'] as num?)?.toInt() ?? 4;
      final token = (res['sync_token'] ?? '').toString();
      if (nextSec != pollIntervalSeconds) {
        pollIntervalSeconds = nextSec.clamp(3, 15);
      }
      if (token.isEmpty || token != _lastSyncToken) {
        _lastSyncToken = token;
        await refreshAll(silent: true);
      }
    } catch (_) {}
  }

  void _updateAdaptiveInterval() {
    final hasActive = queuedAndActiveApplications.isNotEmpty;
    pollIntervalSeconds = hasActive ? 3 : 10;
  }

  Future<ApplicationRecord> submitApplication({
    required Campaign campaign,
    required String customerName,
    required String customerMobile,
    String? customerEmail,
    required Map<String, String> formData,
    Map<String, String> filePaths = const {},
    Map<String, Map<String, String>> documentsBase64 = const {},
  }) async {
    final rec = await repository.submitApplication(
      campaign: campaign,
      customerName: customerName,
      customerMobile: customerMobile,
      customerEmail: customerEmail,
      formData: formData,
      filePaths: filePaths,
      documentsBase64: documentsBase64,
    );
    _lastSyncToken = '';
    await refreshAll(silent: true);
    return rec;
  }

  Future<ApplicationRecord> confirmProviderOtp(int appId, String otp) async {
    final updated = await repository.confirmProviderOtp(appId, otp);
    _lastSyncToken = '';
    await refreshAll(silent: true);
    return updated;
  }

  Future<void> requestWithdrawal(double amount, String method, String account) async {
    await repository.requestWithdrawal(amount, method, account);
    await refreshAll(silent: true);
  }

  Future<void> markAllNotificationsRead() async {
    await repository.markAllNotificationsRead();
    await refreshAll(silent: true);
  }

  Future<void> updateProfile(String fullName, String? email) async {
    user = await repository.updateProfile(fullName, email);
    final prefs = await SharedPreferences.getInstance();
    await prefs.setString('user_name', user!.fullName);
    if (user!.email != null) {
      await prefs.setString('user_email', user!.email!);
    }
    notifyListeners();
  }

  void _schedulePoll() {
    stopPolling();
    _pollTimer = Timer(Duration(seconds: pollIntervalSeconds), () async {
      await _adaptiveQueueTick();
      if (authenticated && !repository.previewMode) {
        _schedulePoll();
      }
    });
  }

  void startPolling() {
    if (!authenticated || repository.previewMode) return;
    _updateAdaptiveInterval();
    _schedulePoll();
  }

  void stopPolling() {
    _pollTimer?.cancel();
    _pollTimer = null;
  }

  @override
  void dispose() {
    stopPolling();
    super.dispose();
  }
}
