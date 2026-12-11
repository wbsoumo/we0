import 'dart:async';
import 'package:flutter/foundation.dart';
import 'package:shared_preferences/shared_preferences.dart';
import '../core/network/api_client.dart';
import '../data/models/agent_user.dart';
import '../data/models/app_notification.dart';
import '../data/models/application_record.dart';
import '../data/models/campaign.dart';
import '../data/models/wallet_models.dart';
import '../data/repositories/agent_repository.dart';

class AgentStore extends ChangeNotifier {
  final ApiClient apiClient;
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

  AgentStore({bool previewMode = false})
      : apiClient = ApiClient() {
    repository = AgentRepository(apiClient: apiClient, previewMode: previewMode);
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

    final savedToken = prefs.getString('bearer_token');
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
      startPolling();
    }
    initialized = true;
    notifyListeners();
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
    final (token, loggedUser) = await repository.verifyOtp(mobile, otp);
    apiClient.bearerToken = token;
    user = loggedUser;
    authenticated = true;

    final prefs = await SharedPreferences.getInstance();
    await prefs.setString('bearer_token', token);
    await prefs.setInt('user_id', loggedUser.id);
    await prefs.setString('user_name', loggedUser.fullName);
    await prefs.setString('user_mobile', loggedUser.mobile);
    if (loggedUser.email != null) {
      await prefs.setString('user_email', loggedUser.email!);
    }

    await refreshAll();
    startPolling();
    notifyListeners();
  }

  Future<void> logout() async {
    stopPolling();
    await repository.logout();
    authenticated = false;
    user = null;
    final prefs = await SharedPreferences.getInstance();
    await prefs.remove('bearer_token');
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
    } catch (e) {
      errorMessage = e.toString();
    } finally {
      loading = false;
      notifyListeners();
    }
  }

  Future<ApplicationRecord> submitApplication({
    required Campaign campaign,
    required String customerName,
    required String customerMobile,
    String? customerEmail,
    required Map<String, String> formData,
    required Map<String, Map<String, String>> documentsBase64,
  }) async {
    final rec = await repository.submitApplication(
      campaign: campaign,
      customerName: customerName,
      customerMobile: customerMobile,
      customerEmail: customerEmail,
      formData: formData,
      documentsBase64: documentsBase64,
    );
    await refreshAll(silent: true);
    return rec;
  }

  Future<ApplicationRecord> confirmProviderOtp(int appId, String otp) async {
    final updated = await repository.confirmProviderOtp(appId, otp);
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

  void startPolling() {
    stopPolling();
    _pollTimer = Timer.periodic(const Duration(seconds: 4), (_) {
      if (authenticated && !repository.previewMode) {
        refreshAll(silent: true);
      }
    });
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
