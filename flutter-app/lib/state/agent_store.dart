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
  Map<String, dynamic>? activeLiveBanner;
  final Set<int> _seenBannerNotifIds = {};

  AgentStore({bool previewMode = false, SecureTokenStore? tokenStoreOverride})
      : apiClient = ApiClient(),
        tokenStore = tokenStoreOverride ?? SecureTokenStore(usePlatformStorage: !previewMode) {
    repository = AgentRepository(apiClient: apiClient, previewMode: previewMode);
    FcmService.instance.onTokenRegistered = (token) => syncDeviceToken(token);
    FcmService.instance.onForegroundMessage = () => refreshAll(silent: true);
    FcmService.instance.onLiveBannerEvent = (data) {
      activeLiveBanner = data;
      notifyListeners();
    };
    FcmService.instance.onDeepLink = (dl) => dispatchDeepLink(dl);
  }

  void dismissLiveBanner() {
    activeLiveBanner = null;
    notifyListeners();
  }

  void triggerLiveBanner(Map<String, dynamic> data) {
    activeLiveBanner = data;
    FcmService.instance.playAlertBell();
    notifyListeners();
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
  List<ApplicationRecord> get draftApplications =>
      applications.where((a) => a.status == 'Draft').toList();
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
      initialized = true;
      notifyListeners();
      unawaited(refreshAll());
      unawaited(syncDeviceToken());
      startPolling();
      return;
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
    String? firstError;
    var unauthorized = false;

    Future<T?> safeCall<T>(Future<T> Function() fn) async {
      try {
        return await fn();
      } on ApiException catch (e) {
        if (e.statusCode == 401) {
          unauthorized = true;
        }
        firstError ??= e.message;
        return null;
      } catch (e) {
        firstError ??= e.toString();
        return null;
      }
    }

    final cFuture = safeCall(repository.fetchLiveCampaigns);
    final aFuture = safeCall(repository.fetchApplications);
    final wFuture = safeCall(repository.fetchWallet);
    final nFuture = safeCall(repository.fetchNotifications);

    final cRes = await cFuture;
    final aRes = await aFuture;
    final wRes = await wFuture;
    final nRes = await nFuture;

    if (unauthorized && !repository.previewMode) {
      await logout();
      loading = false;
      notifyListeners();
      return;
    }

    if (cRes != null) campaigns = cRes;
    if (aRes != null) applications = aRes;
    if (wRes != null) {
      walletSummary = wRes.$1;
      transactions = wRes.$2;
      withdrawals = wRes.$3;
    }
    if (nRes != null) {
      notifications = nRes;
      // Show Uber-style bottom alert for newly arrived unread campaign launch/approval
      for (final n in notifications) {
        if (!n.isRead &&
            (n.eventType == 'campaign_published' || n.eventType == 'campaign_access_approved') &&
            !_seenBannerNotifIds.contains(n.id)) {
          _seenBannerNotifIds.add(n.id);
          if (activeLiveBanner == null && n.deepLink != null && n.deepLink!.isNotEmpty) {
            activeLiveBanner = {
              'title': n.title,
              'body': n.body,
              'deep_link': n.deepLink!,
              'event_type': n.eventType,
            };
            FcmService.instance.playAlertBell();
          }
          break;
        }
      }
    }

    errorMessage = firstError;
    _updateAdaptiveInterval();
    loading = false;
    notifyListeners();
  }

  Future<String> applyForCampaign(int campaignId, {String note = ''}) async {
    final status = await repository.applyForCampaign(campaignId, note: note);
    await refreshAll(silent: true);
    return status;
  }

  Future<ApplicationRecord> fetchApplicationDetail(int appId, {bool markRead = false}) async {
    final detail = await repository.fetchApplicationDetail(appId, markRead: markRead);
    final idx = applications.indexWhere((a) => a.id == appId);
    if (idx != -1) {
      applications = [
        ...applications.sublist(0, idx),
        detail,
        ...applications.sublist(idx + 1),
      ];
      notifyListeners();
    }
    return detail;
  }

  Future<ApplicationRecord> sendChatMessage(int appId, String message) async {
    final detail = await repository.sendChatMessage(appId, message);
    final idx = applications.indexWhere((a) => a.id == appId);
    if (idx != -1) {
      applications = [
        ...applications.sublist(0, idx),
        detail,
        ...applications.sublist(idx + 1),
      ];
    }
    notifyListeners();
    return detail;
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
    bool saveAsDraft = false,
    Map<String, String> filePaths = const {},
    Map<String, Map<String, String>> documentsBase64 = const {},
  }) async {
    final rec = await repository.submitApplication(
      campaign: campaign,
      customerName: customerName,
      customerMobile: customerMobile,
      customerEmail: customerEmail,
      formData: formData,
      saveAsDraft: saveAsDraft,
      filePaths: filePaths,
      documentsBase64: documentsBase64,
    );
    _lastSyncToken = '';
    unawaited(refreshAll(silent: true));
    return rec;
  }

  Future<ApplicationRecord> launchDraftApplication(int appId) async {
    final rec = await repository.launchDraftApplication(appId);
    _lastSyncToken = '';
    unawaited(refreshAll(silent: true));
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
