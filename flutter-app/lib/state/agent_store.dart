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
  int pollIntervalSeconds = 6;
  bool _inForeground = true;
  bool _isRefreshing = false;
  Future<void>? _activeRefreshFuture;
  String? sessionNotice;
  String _lastSyncToken = '';
  DateTime? _lastSlowSyncAt;
  int _consecutiveSyncFailures = 0;
  String? pendingDeepLink;
  void Function(String deepLink)? onDeepLinkRequested;
  void Function(ApplicationRecord application)? onAutoOpenChatRequested;
  void Function(ApplicationRecord application)? onDocumentsRequiredRequested;
  Map<String, dynamic>? activeLiveBanner;
  Map<String, dynamic>? activeOtpPrompt;
  Map<String, dynamic>? activeOutcomePrompt;
  final Set<int> _seenBannerNotifIds = {};
  final Set<int> _seenOutcomeNotifIds = {};
  final Set<String> _seenOutcomeAppKeys = {};
  final Set<int> _promptedOtpReqIds = {};
  final Map<int, String> _prevAppStatuses = {};
  final Set<int> _autoOpenedAssignedAppIds = {};
  final Set<int> _autoOpenedDocsAppIds = {};

  AgentStore({
    AgentRepository? repositoryOverride,
    SecureTokenStore? tokenStoreOverride,
  }) : apiClient = ApiClient(),
       tokenStore = tokenStoreOverride ?? SecureTokenStore() {
    repository = repositoryOverride ?? AgentRepository(apiClient: apiClient);
    FcmService.instance.onTokenRegistered = (token) => syncDeviceToken(token);
    FcmService.instance.onForegroundMessage = () => refreshAll(silent: true);
    FcmService.instance.onLiveBannerEvent = (data) {
      activeLiveBanner = data;
      notifyListeners();
    };
    FcmService.instance.onDeepLink = (dl) => dispatchDeepLink(dl);
  }

  String get _prefsUserScope {
    final uid = user?.id ?? 0;
    return uid > 0 ? uid.toString() : 'active';
  }

  Future<void> _loadSeenPrefs() async {
    final scope = _prefsUserScope;
    final prefs = await SharedPreferences.getInstance();
    final rawOut = prefs.getStringList('seen_outcome_notif_ids_$scope') ?? const [];
    final rawBan = prefs.getStringList('seen_banner_notif_ids_$scope') ?? const [];
    final rawApps = prefs.getStringList('seen_outcome_app_keys_$scope') ?? const [];
    _seenOutcomeNotifIds
      ..clear()
      ..addAll(rawOut.map(int.tryParse).whereType<int>());
    _seenBannerNotifIds
      ..clear()
      ..addAll(rawBan.map(int.tryParse).whereType<int>());
    _seenOutcomeAppKeys
      ..clear()
      ..addAll(rawApps);
  }

  Future<void> _persistSeenPrefs() async {
    final scope = _prefsUserScope;
    final prefs = await SharedPreferences.getInstance();
    await prefs.setStringList(
      'seen_outcome_notif_ids_$scope',
      _seenOutcomeNotifIds.take(200).map((e) => e.toString()).toList(),
    );
    await prefs.setStringList(
      'seen_banner_notif_ids_$scope',
      _seenBannerNotifIds.take(200).map((e) => e.toString()).toList(),
    );
    await prefs.setStringList(
      'seen_outcome_app_keys_$scope',
      _seenOutcomeAppKeys.take(200).toList(),
    );
  }

  void dismissLiveBanner() {
    final cur = activeLiveBanner;
    activeLiveBanner = null;
    final rawId = cur?['notif_id'];
    final notifId = rawId is int ? rawId : int.tryParse(rawId?.toString() ?? '');
    if (notifId != null && notifId > 0) {
      _seenBannerNotifIds.add(notifId);
      unawaited(_persistSeenPrefs());
      unawaited(markNotificationRead(notifId));
    }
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

  int get unreadNotificationCount =>
      notifications.where((n) => !n.isRead).length;
  List<ApplicationRecord> get draftApplications =>
      applications.where((a) => a.status == 'Draft').toList();
  List<ApplicationRecord> get queuedAndActiveApplications => applications
      .where(
        (a) => const [
          'New',
          'Submitted',
          'Queued',
          'Assigned',
          'Processing',
          'OTP Required',
          'Documents Required',
          'Processing Completed',
          'Pending Admin Review',
          'On Hold',
          'Verification Pending',
          'Verification Successful',
          'Verification Failed',
          'In Review',
        ].contains(a.status),
      )
      .toList();

  void dismissOtpPrompt() {
    activeOtpPrompt = null;
    notifyListeners();
  }

  void dismissOutcomePrompt() {
    final cur = activeOutcomePrompt;
    if (cur == null) return;
    activeOutcomePrompt = null;

    final idsToMark = <int>{};
    final singleId = cur['notif_id'];
    if (singleId is int && singleId > 0) {
      idsToMark.add(singleId);
    }
    final listIds = cur['notif_ids'];
    if (listIds is List) {
      for (final item in listIds) {
        final v = item is int ? item : int.tryParse(item.toString());
        if (v != null && v > 0) idsToMark.add(v);
      }
    }
    // Also mark any matching currently unread outcome notifications read so dismissal never replays them
    for (final n in notifications) {
      if (!n.isRead &&
          (n.eventType == 'commission_credited' ||
              n.eventType == 'withdrawal_paid' ||
              n.eventType == 'withdrawal_approved' ||
              n.eventType == 'application_verified' ||
              n.eventType == 'application_approved')) {
        idsToMark.add(n.id);
      }
    }

    if (idsToMark.isNotEmpty) {
      _seenOutcomeNotifIds.addAll(idsToMark);
      notifications = notifications
          .map((n) => idsToMark.contains(n.id) ? n.copyWith(isRead: true) : n)
          .toList();
      unawaited(_persistSeenPrefs());
      for (final nid in idsToMark) {
        unawaited(markNotificationRead(nid));
      }
    }
    notifyListeners();
  }

  Future<void> markNotificationRead(int notifId) async {
    if (notifId <= 0) return;
    notifications = notifications
        .map((n) => n.id == notifId ? n.copyWith(isRead: true) : n)
        .toList();
    notifyListeners();
    try {
      await repository.markNotificationRead(notifId);
    } catch (_) {}
  }

  void _inspectApplicationsForRealtimeEvents(List<ApplicationRecord> appsList) {
    final hadBaseline = _prevAppStatuses.isNotEmpty;
    for (final app in appsList) {
      final prevStatus = _prevAppStatuses[app.id];
      _prevAppStatuses[app.id] = app.status;

      // Auto-open Agent-Manager chat ONLY after Manager actually starts processing
      if (hadBaseline &&
          prevStatus != null &&
          const ['New', 'Submitted', 'Queued', 'Assigned'].contains(prevStatus) &&
          const ['Processing', 'OTP Required'].contains(app.status) &&
          !_autoOpenedAssignedAppIds.contains(app.id)) {
        _autoOpenedAssignedAppIds.add(app.id);
        onAutoOpenChatRequested?.call(app);
      }

      // Auto-open Documents Re-Upload screen when Admin or Manager marks lead Documents Required
      if (hadBaseline &&
          prevStatus != null &&
          prevStatus != 'Documents Required' &&
          app.status == 'Documents Required' &&
          !_autoOpenedDocsAppIds.contains(app.id)) {
        _autoOpenedDocsAppIds.add(app.id);
        onDocumentsRequiredRequested?.call(app);
      } else if (app.status != 'Documents Required') {
        _autoOpenedDocsAppIds.remove(app.id);
      }

      // Real-time Verified / Credited completion popup (shown at most once per app outcome)
      if (hadBaseline && prevStatus != null && prevStatus != app.status) {
        if (app.status == 'Verification Successful' || app.status == 'Approved') {
          final outcomeKey = '${app.id}:${app.status}';
          if (!_seenOutcomeAppKeys.contains(outcomeKey)) {
            _seenOutcomeAppKeys.add(outcomeKey);
            unawaited(_persistSeenPrefs());
            final isCredited = app.status == 'Approved';
            activeOutcomePrompt = {
              'type': isCredited ? 'credited' : 'verified',
              'application': app,
              'title': isCredited ? 'Commission Credited' : 'Campaign Verified',
              'body': isCredited
                  ? '${app.campaignTitle} • +INR ${app.commissionSnapshot.toStringAsFixed(0)} added'
                  : '${app.campaignTitle} • Lead verified cleanly',
            };
          }
        }
      }

      // Prompt 4.2 & 4.10: Immediate OTP Request / Wrong OTP warning popup
      final pendingOtp = app.pendingOtpRequest;
      if (pendingOtp != null && !_promptedOtpReqIds.contains(pendingOtp.id)) {
        _promptedOtpReqIds.add(pendingOtp.id);
        final wrongReq = app.latestWrongOtpRequest;
        activeOtpPrompt = {
          'application': app,
          'request': pendingOtp,
          'isWrongRetry': wrongReq != null,
          'wrongReason': wrongReq?.wrongReason,
        };
      }
    }
  }

  Future<void> bootstrap() async {
    final prefs = await SharedPreferences.getInstance();
    onboardingSeen = prefs.getBool('onboarding_seen') ?? false;

    final savedToken = await tokenStore.readToken();
    if (savedToken != null && savedToken.isNotEmpty) {
      apiClient.bearerToken = savedToken;
      authenticated = true;
      sessionNotice = null;
      user = AgentUser(
        id: prefs.getInt('user_id') ?? 0,
        agentCode: prefs.getString('user_agent_code'),
        fullName: prefs.getString('user_name') ?? 'Field Agent',
        mobile: prefs.getString('user_mobile') ?? '',
        email: prefs.getString('user_email'),
        role: 'field_agent',
        status: 'active',
      );
      await _loadSeenPrefs();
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
    if (!authenticated) return;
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

  Future<String?> requestOtp(String identifier) async {
    return repository.requestOtp(identifier);
  }

  Future<void> verifyOtp(String identifier, String otp) async {
    final fcm = await FcmService.instance.fetchToken();
    final (token, loggedUser) = await repository.verifyOtp(
      identifier,
      otp,
      fcmToken: fcm,
    );
    apiClient.bearerToken = token;
    user = loggedUser;
    authenticated = true;
    sessionNotice = null;
    errorMessage = null;

    await tokenStore.writeToken(token);
    final prefs = await SharedPreferences.getInstance();
    await prefs.setInt('user_id', loggedUser.id);
    if (loggedUser.agentCode != null) {
      await prefs.setString('user_agent_code', loggedUser.agentCode!);
    }
    await prefs.setString('user_name', loggedUser.fullName);
    await prefs.setString('user_mobile', loggedUser.mobile);
    if (loggedUser.email != null) {
      await prefs.setString('user_email', loggedUser.email!);
    }
    await _loadSeenPrefs();

    await refreshAll();
    await syncDeviceToken(fcm);
    startPolling();
    notifyListeners();
  }

  Future<void> logout({String? notice}) async {
    stopPolling();
    String? uuid;
    try {
      uuid = await tokenStore.getOrCreateDeviceUuid();
    } catch (_) {}
    await repository.logout(deviceUuid: uuid);
    authenticated = false;
    user = null;
    sessionNotice = notice;
    activeLiveBanner = null;
    activeOtpPrompt = null;
    activeOutcomePrompt = null;
    _seenBannerNotifIds.clear();
    _seenOutcomeNotifIds.clear();
    _seenOutcomeAppKeys.clear();
    _prevAppStatuses.clear();
    await tokenStore.clearToken();
    notifyListeners();
  }

  Future<void> refreshAll({bool silent = false, bool appsAndNotifsOnly = false}) async {
    if (!authenticated) return;
    if (_activeRefreshFuture != null) {
      return _activeRefreshFuture!;
    }
    final fut = _doRefreshAll(silent: silent, appsAndNotifsOnly: appsAndNotifsOnly);
    _activeRefreshFuture = fut;
    try {
      await fut;
    } finally {
      if (identical(_activeRefreshFuture, fut)) {
        _activeRefreshFuture = null;
      }
    }
  }

  Future<void> _doRefreshAll({bool silent = false, bool appsAndNotifsOnly = false}) async {
    if (!authenticated || _isRefreshing) return;
    _isRefreshing = true;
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

    final shouldFetchCatalog = !appsAndNotifsOnly ||
        _lastSlowSyncAt == null ||
        DateTime.now().difference(_lastSlowSyncAt!).inSeconds >= 60;
    if (shouldFetchCatalog) {
      _lastSlowSyncAt = DateTime.now();
    }

    // Pipeline 2-at-a-time cleanly so shared cPanel servers never drop parallel TCP SYNs
    final aFuture = safeCall(repository.fetchApplications);
    final nFuture = safeCall(repository.fetchNotifications);
    final aRes = await aFuture;
    final nRes = await nFuture;

    List<Campaign>? cRes;
    (WalletSummary, List<WalletTransaction>, List<WithdrawalRequest>)? wRes;
    if (shouldFetchCatalog && !unauthorized) {
      final cFuture = safeCall(repository.fetchLiveCampaigns);
      final wFuture = safeCall(repository.fetchWallet);
      cRes = await cFuture;
      wRes = await wFuture;
    }

    if (unauthorized) {
      // Confirm via /auth/me before ever clearing an authenticated agent session.
      var confirmedRevoked = false;
      try {
        await repository.fetchMe();
      } on ApiException catch (e) {
        if (e.statusCode == 401 || e.statusCode == 403) {
          confirmedRevoked = true;
        }
      } catch (_) {}

      if (confirmedRevoked) {
        _isRefreshing = false;
        await logout(notice: 'Session ended on server. Please sign in again.');
        loading = false;
        notifyListeners();
        return;
      }
    }

    if (cRes != null) campaigns = cRes;
    if (aRes != null) {
      applications = aRes;
      _inspectApplicationsForRealtimeEvents(aRes);
    }
    if (wRes != null) {
      walletSummary = wRes.$1;
      transactions = wRes.$2;
      withdrawals = wRes.$3;
    }
    if (nRes != null) {
      notifications = nRes;
      var prefsDirty = false;
      final unseenOutcomeIds = <int>[];
      AppNotification? newestOutcome;

      // Show Uber-style bottom alert for newly arrived unread live sessions, campaigns, or docs actions
      for (final n in notifications) {
        if (!n.isRead &&
            (n.eventType == 'campaign_published' ||
                n.eventType == 'campaign_access_approved' ||
                n.eventType == 'processing_started' ||
                n.eventType == 'documents_required') &&
            !_seenBannerNotifIds.contains(n.id)) {
          _seenBannerNotifIds.add(n.id);
          prefsDirty = true;
          if (activeLiveBanner == null &&
              n.deepLink != null &&
              n.deepLink!.isNotEmpty) {
            activeLiveBanner = {
              'notif_id': n.id,
              'title': n.title,
              'body': n.body,
              'deep_link': n.deepLink!,
              'event_type': n.eventType,
              if (n.iconUrl != null) 'icon_url': n.iconUrl!,
              if (n.imageUrl != null) 'image_url': n.imageUrl!,
            };
            FcmService.instance.playAlertBell();
          }
        }
        if (!n.isRead &&
            (n.eventType == 'application_verified' ||
                n.eventType == 'commission_credited' ||
                n.eventType == 'withdrawal_paid' ||
                n.eventType == 'withdrawal_approved' ||
                n.eventType == 'application_approved') &&
            !_seenOutcomeNotifIds.contains(n.id)) {
          _seenOutcomeNotifIds.add(n.id);
          prefsDirty = true;
          unseenOutcomeIds.add(n.id);
          newestOutcome ??= n;
        }
      }

      if (newestOutcome != null) {
        if (activeOutcomePrompt == null) {
          final isCredited =
              newestOutcome.eventType == 'commission_credited' ||
              newestOutcome.eventType == 'withdrawal_paid' ||
              newestOutcome.eventType == 'withdrawal_approved' ||
              newestOutcome.eventType == 'application_approved';
          activeOutcomePrompt = {
            'notif_id': newestOutcome.id,
            'notif_ids': unseenOutcomeIds,
            'type': isCredited ? 'credited' : 'verified',
            'event_type': newestOutcome.eventType,
            'title': newestOutcome.title,
            'body': newestOutcome.body,
            'deep_link': newestOutcome.deepLink ?? '',
          };
        } else {
          activeOutcomePrompt!['notif_ids'] = [
            ...?((activeOutcomePrompt!['notif_ids'] as List?)?.cast<int>()),
            ...unseenOutcomeIds,
          ];
          activeOutcomePrompt!['notif_id'] ??= newestOutcome.id;
        }
      }
      if (prefsDirty) {
        unawaited(_persistSeenPrefs());
      }
    }

    final anySuccess = cRes != null || aRes != null || wRes != null || nRes != null;
    if (anySuccess) {
      _consecutiveSyncFailures = 0;
      errorMessage = null;
    } else if (firstError != null) {
      _consecutiveSyncFailures++;
      final hasCachedData = applications.isNotEmpty || campaigns.isNotEmpty;
      if (!silent || !hasCachedData || _consecutiveSyncFailures >= 2) {
        errorMessage = firstError;
      }
    }
    _updateAdaptiveInterval();
    loading = false;
    _isRefreshing = false;
    notifyListeners();
  }

  Future<String> applyForCampaign(int campaignId, {String note = ''}) async {
    final status = await repository.applyForCampaign(campaignId, note: note);
    await refreshAll(silent: true);
    return status;
  }

  Future<ApplicationRecord> fetchApplicationDetail(
    int appId, {
    bool markRead = false,
  }) async {
    final detail = await repository.fetchApplicationDetail(
      appId,
      markRead: markRead,
    );
    final idx = applications.indexWhere((a) => a.id == appId);
    if (idx != -1) {
      applications = [
        ...applications.sublist(0, idx),
        detail,
        ...applications.sublist(idx + 1),
      ];
    }
    _inspectApplicationsForRealtimeEvents([detail]);
    notifyListeners();
    return detail;
  }

  Future<ApplicationDocument> uploadChatAttachment(
    int appId,
    String filePath, {
    String? fileName,
    void Function(double progress)? onProgress,
  }) {
    return repository.uploadChatAttachment(
      appId,
      filePath,
      fileName: fileName,
      onProgress: onProgress,
    );
  }

  Future<ApplicationRecord> sendChatMessage(
    int appId,
    String message, {
    int? documentId,
    String? filePath,
    String? fileName,
  }) async {
    final detail = await repository.sendChatMessage(
      appId,
      message,
      documentId: documentId,
      filePath: filePath,
      fileName: fileName,
    );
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

  Future<ApplicationRecord> submitOtpRequest(
    int appId,
    int reqId,
    String otp,
  ) async {
    final detail = await repository.submitOtpRequest(appId, reqId, otp);
    final idx = applications.indexWhere((a) => a.id == appId);
    if (idx != -1) {
      applications = [
        ...applications.sublist(0, idx),
        detail,
        ...applications.sublist(idx + 1),
      ];
    }
    activeOtpPrompt = null;
    _lastSyncToken = '';
    unawaited(refreshAll(silent: true));
    notifyListeners();
    return detail;
  }

  Future<ApplicationRecord> markSessionCompleted(int appId) async {
    final detail = await repository.markSessionCompleted(appId);
    final idx = applications.indexWhere((a) => a.id == appId);
    if (idx != -1) {
      applications = [
        ...applications.sublist(0, idx),
        detail,
        ...applications.sublist(idx + 1),
      ];
    }
    _lastSyncToken = '';
    notifyListeners();
    return detail;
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
    final detail = await repository.submitApplicationReview(
      appId: appId,
      overallRating: overallRating,
      qBehavior: qBehavior,
      qProfessionalism: qProfessionalism,
      qCommunication: qCommunication,
      qSpeed: qSpeed,
      adminMessage: adminMessage,
    );
    final idx = applications.indexWhere((a) => a.id == appId);
    if (idx != -1) {
      applications = [
        ...applications.sublist(0, idx),
        detail,
        ...applications.sublist(idx + 1),
      ];
    }
    _lastSyncToken = '';
    notifyListeners();
    return detail;
  }

  Future<void> _adaptiveQueueTick() async {
    if (!authenticated) return;
    try {
      final res = await repository.fetchLiveQueue();
      final nextSec = (res['poll_interval'] as num?)?.toInt() ?? 6;
      final token = (res['sync_token'] ?? '').toString();
      final hasActiveLead = queuedAndActiveApplications.isNotEmpty;
      pollIntervalSeconds = hasActiveLead ? nextSec.clamp(5, 12) : 12;
      _consecutiveSyncFailures = 0;
      if (errorMessage != null) {
        errorMessage = null;
        notifyListeners();
      }
      if (token.isEmpty || token != _lastSyncToken) {
        _lastSyncToken = token;
        await refreshAll(silent: true, appsAndNotifsOnly: true);
      }
    } catch (_) {}
  }

  void _updateAdaptiveInterval() {
    final hasActiveLead = queuedAndActiveApplications.isNotEmpty;
    pollIntervalSeconds = hasActiveLead ? 6 : 12;
  }

  void setForegroundState(bool inForeground) {
    if (_inForeground == inForeground) return;
    _inForeground = inForeground;
    if (!authenticated) return;
    if (inForeground) {
      unawaited(refreshAll(silent: true));
      startPolling();
    } else {
      stopPolling();
    }
  }

  Future<String> stageDocument({
    required String fieldKey,
    required String filePath,
    String? fileName,
    void Function(double progress)? onProgress,
  }) {
    return repository.stageDocument(
      fieldKey: fieldKey,
      filePath: filePath,
      fileName: fileName,
      onProgress: onProgress,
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
    Map<String, String> stagedTokens = const {},
  }) async {
    final rec = await repository.submitApplication(
      campaign: campaign,
      customerName: customerName,
      customerMobile: customerMobile,
      customerEmail: customerEmail,
      formData: formData,
      saveAsDraft: saveAsDraft,
      filePaths: filePaths,
      stagedTokens: stagedTokens,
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

  Future<ApplicationRecord> updateDraftApplication({
    required int appId,
    required String customerName,
    required String customerMobile,
    String? customerEmail,
    required Map<String, String> formData,
    Map<String, String> filePaths = const {},
    Map<String, String> stagedTokens = const {},
  }) async {
    final rec = await repository.updateDraftApplication(
      appId: appId,
      customerName: customerName,
      customerMobile: customerMobile,
      customerEmail: customerEmail,
      formData: formData,
      filePaths: filePaths,
      stagedTokens: stagedTokens,
    );
    _lastSyncToken = '';
    unawaited(refreshAll(silent: true));
    return rec;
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
    final rec = await repository.resubmitDocuments(
      appId: appId,
      customerName: customerName,
      customerMobile: customerMobile,
      customerEmail: customerEmail,
      formData: formData,
      filePaths: filePaths,
      fileNames: fileNames,
      note: note,
    );
    _autoOpenedDocsAppIds.remove(appId);
    final idx = applications.indexWhere((a) => a.id == appId);
    if (idx != -1) {
      applications = [
        ...applications.sublist(0, idx),
        rec,
        ...applications.sublist(idx + 1),
      ];
    }
    _lastSyncToken = '';
    unawaited(refreshAll(silent: true));
    notifyListeners();
    return rec;
  }

  Future<void> deleteDraftApplication(int appId) async {
    await repository.deleteDraftApplication(appId);
    applications = applications.where((a) => a.id != appId).toList();
    _lastSyncToken = '';
    notifyListeners();
  }

  Future<ApplicationRecord> confirmProviderOtp(int appId, String otp) async {
    final updated = await repository.confirmProviderOtp(appId, otp);
    _lastSyncToken = '';
    await refreshAll(silent: true);
    return updated;
  }

  Future<void> requestWithdrawal(
    double amount,
    String method,
    String account,
  ) async {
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
    if (!_inForeground) return;
    _pollTimer = Timer(Duration(seconds: pollIntervalSeconds), () async {
      if (_inForeground) {
        await _adaptiveQueueTick();
      }
      if (authenticated && _inForeground) {
        _schedulePoll();
      }
    });
  }

  void startPolling() {
    if (!authenticated || !_inForeground) return;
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
