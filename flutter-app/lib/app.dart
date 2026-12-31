import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'core/notifications/fcm_service.dart';
import 'core/theme/app_theme.dart';
import 'core/utils/app_feedback.dart';
import 'core/widgets/glass_card.dart';
import 'data/models/application_record.dart';
import 'data/models/campaign.dart';
import 'features/auth/login_otp_screen.dart';
import 'features/auth/splash_onboarding_screen.dart';
import 'features/campaigns/campaign_details_screen.dart';
import 'features/campaigns/campaigns_list_screen.dart';
import 'features/campaigns/dynamic_registration_screen.dart';
import 'features/dashboard/home_dashboard_screen.dart';
import 'features/notifications/notifications_screen.dart';
import 'features/profile/profile_settings_screen.dart';
import 'features/queue/application_chat_screen.dart';
import 'features/queue/application_history_screen.dart';
import 'features/queue/document_resubmit_screen.dart';
import 'features/queue/live_queue_screen.dart';
import 'features/queue/review_feedback_screen.dart';
import 'features/queue/provider_otp_dialog.dart';
import 'features/wallet/wallet_screen.dart';
import 'state/agent_store.dart';

class PulseFlowAgentApp extends StatefulWidget {
  final AgentStore? storeOverride;
  final bool skipSplash;

  const PulseFlowAgentApp({
    super.key,
    this.storeOverride,
    this.skipSplash = false,
  });

  @override
  State<PulseFlowAgentApp> createState() => _PulseFlowAgentAppState();
}

class _PulseFlowAgentAppState extends State<PulseFlowAgentApp>
    with WidgetsBindingObserver {
  final _navigatorKey = GlobalKey<NavigatorState>();
  late final AgentStore _store;
  late bool _splashDone;
  int _tabIndex = 0;
  bool _otpDialogOpen = false;
  bool _outcomeDialogOpen = false;
  DateTime? _lastBackPressedAt;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _store = widget.storeOverride ?? AgentStore();
    _store.onDeepLinkRequested = _handleDeepLink;
    _store.onAutoOpenChatRequested = _handleAutoOpenChat;
    _store.onDocumentsRequiredRequested = _handleOpenDocumentsResubmit;
    _store.addListener(_onStoreChanged);
    _splashDone = widget.skipSplash;
    if (!_store.initialized) {
      _store.bootstrap();
    }
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted) _onStoreChanged();
    });
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    _store.setForegroundState(state == AppLifecycleState.resumed);
  }

  void _handleAutoOpenChat(ApplicationRecord app) {
    WidgetsBinding.instance.addPostFrameCallback((_) {
      final nav = _navigatorKey.currentState;
      if (nav == null || !_store.authenticated) return;
      nav.push(
        MaterialPageRoute(
          builder: (_) =>
              ApplicationChatScreen(store: _store, application: app),
        ),
      );
    });
  }

  void _handleOpenDocumentsResubmit(ApplicationRecord app) {
    FcmService.instance.playAlertBell();
    WidgetsBinding.instance.addPostFrameCallback((_) {
      final nav = _navigatorKey.currentState;
      if (nav == null || !_store.authenticated) return;
      nav.push(
        MaterialPageRoute(
          builder: (_) =>
              DocumentResubmitScreen(store: _store, application: app),
        ),
      );
    });
  }

  void _onStoreChanged() {
    if (!_splashDone || !_store.initialized) return;
    if (_store.authenticated && _store.pendingDeepLink != null) {
      final link = _store.pendingDeepLink!;
      _store.pendingDeepLink = null;
      WidgetsBinding.instance.addPostFrameCallback(
        (_) => _handleDeepLink(link),
      );
    }
    if (_store.authenticated &&
        _store.activeOtpPrompt != null &&
        !_otpDialogOpen) {
      final prompt = _store.activeOtpPrompt!;
      _otpDialogOpen = true;
      FcmService.instance.playAlertBell();
      WidgetsBinding.instance.addPostFrameCallback((_) async {
        final ctx = _navigatorKey.currentContext;
        if (ctx != null && ctx.mounted) {
          await showDialog<ApplicationRecord>(
            context: ctx,
            barrierDismissible: false,
            builder: (_) => CustomerOtpRequestDialog(
              store: _store,
              application: prompt['application'] as ApplicationRecord,
              request: prompt['request'] as OtpRequestItem,
              isWrongRetry: prompt['isWrongRetry'] == true,
              wrongReason: prompt['wrongReason']?.toString(),
            ),
          );
        }
        _otpDialogOpen = false;
        _store.dismissOtpPrompt();
      });
    }
    if (_store.authenticated &&
        _store.activeOutcomePrompt != null &&
        !_outcomeDialogOpen &&
        !_otpDialogOpen) {
      final prompt = _store.activeOutcomePrompt!;
      _outcomeDialogOpen = true;
      FcmService.instance.playAlertBell();
      WidgetsBinding.instance.addPostFrameCallback((_) async {
        final evType = prompt['event_type']?.toString() ?? '';
        final ctx = _navigatorKey.currentContext;
        if (ctx != null && ctx.mounted) {
          final isCredited = prompt['type'] == 'credited';
          final appRec = prompt['application'] as ApplicationRecord?;
          await showDialog<void>(
            context: ctx,
            builder: (dCtx) => _CampaignOutcomeDialog(
              isCredited: isCredited,
              eventType: evType,
              title: (prompt['title'] ?? (isCredited ? 'Commission Credited' : 'Campaign Verified')).toString(),
              subtitle: (prompt['body'] ?? '').toString(),
              application: appRec,
              onDismiss: () {
                _store.dismissOutcomePrompt();
                Navigator.of(dCtx).pop();
              },
              onOpenTarget: () {
                _store.dismissOutcomePrompt();
                Navigator.of(dCtx).pop();
                if (isCredited) {
                  setState(() => _tabIndex = 3);
                  _navigatorKey.currentState?.popUntil((r) => r.isFirst);
                } else if (appRec != null) {
                  _navigatorKey.currentState?.push(
                    MaterialPageRoute(
                      builder: (_) => ApplicationDetailScreen(
                        store: _store,
                        application: appRec,
                      ),
                    ),
                  );
                }
              },
            ),
          );
        }
        _outcomeDialogOpen = false;
        _store.dismissOutcomePrompt();
      });
    }
  }

  Future<void> _handleDeepLink(String rawLink) async {
    final uri = Uri.tryParse(rawLink);
    if (uri == null || uri.scheme != 'pulseflow') return;
    final host = uri.host;
    final seg = uri.pathSegments.isNotEmpty
        ? int.tryParse(uri.pathSegments.first)
        : null;
    final sub = uri.pathSegments.length > 1 ? uri.pathSegments[1] : null;
    final nav = _navigatorKey.currentState;
    if (nav == null) return;

    if (host == 'wallet') {
      setState(() => _tabIndex = 3);
      nav.popUntil((r) => r.isFirst);
      return;
    }
    if (host == 'queue') {
      setState(() => _tabIndex = 2);
      nav.popUntil((r) => r.isFirst);
      if (seg != null) {
        final match = _store.applications.where((a) => a.id == seg).toList();
        if (match.isNotEmpty) {
          nav.push(
            MaterialPageRoute(
              builder: (_) => ApplicationChatScreen(
                store: _store,
                application: match.first,
              ),
            ),
          );
        }
      }
      return;
    }
    if (host == 'notifications') {
      nav.push(
        MaterialPageRoute(builder: (_) => NotificationsScreen(store: _store)),
      );
      return;
    }
    if (host == 'campaign' && seg != null) {
      var match = _store.campaigns.where((c) => c.id == seg).toList();
      if (match.isEmpty) {
        await _store.refreshAll(silent: true);
        if (!mounted || !nav.mounted) return;
        match = _store.campaigns.where((c) => c.id == seg).toList();
      }
      if (match.isNotEmpty) {
        final campaign = match.first;
        if (sub == 'form' && campaign.canSubmitLeads) {
          nav.push(
            MaterialPageRoute(
              builder: (_) => DynamicRegistrationScreen(
                store: _store,
                campaign: campaign,
                onViewQueue: () => setState(() => _tabIndex = 2),
              ),
            ),
          );
        } else {
          _openCampaignFlow(nav.context, campaign);
        }
      } else {
        setState(() => _tabIndex = 1);
      }
      return;
    }
    if (host == 'application' && seg != null) {
      setState(() => _tabIndex = 2);
      nav.popUntil((r) => r.isFirst);
      var match = _store.applications.where((a) => a.id == seg).toList();
      if (match.isEmpty) {
        await _store.refreshAll(silent: true);
        match = _store.applications.where((a) => a.id == seg).toList();
      }
      if (match.isNotEmpty) {
        nav.push(
          MaterialPageRoute(
            builder: (_) {
              if (sub == 'documents') {
                return DocumentResubmitScreen(
                  store: _store,
                  application: match.first,
                );
              }
              if (sub == 'detail') {
                return ApplicationDetailScreen(
                  store: _store,
                  application: match.first,
                );
              }
              if (sub == 'review') {
                return ReviewFeedbackScreen(
                  store: _store,
                  application: match.first,
                );
              }
              return ApplicationChatScreen(
                store: _store,
                application: match.first,
              );
            },
          ),
        );
      }
    }
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _store.removeListener(_onStoreChanged);
    if (_store.onDeepLinkRequested == _handleDeepLink) {
      _store.onDeepLinkRequested = null;
    }
    if (_store.onAutoOpenChatRequested == _handleAutoOpenChat) {
      _store.onAutoOpenChatRequested = null;
    }
    if (_store.onDocumentsRequiredRequested == _handleOpenDocumentsResubmit) {
      _store.onDocumentsRequiredRequested = null;
    }
    if (widget.storeOverride == null) {
      _store.dispose();
    }
    super.dispose();
  }

  void _openCampaignFlow(BuildContext navContext, Campaign campaign) {
    Navigator.of(navContext).push(
      MaterialPageRoute(
        builder: (_) => CampaignDetailsScreen(
          store: _store,
          campaign: campaign,
          onStartRegistration: () {
            Navigator.of(navContext).push(
              MaterialPageRoute(
                builder: (_) => DynamicRegistrationScreen(
                  store: _store,
                  campaign: campaign,
                  onViewQueue: () => setState(() => _tabIndex = 2),
                ),
              ),
            );
          },
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return AnimatedBuilder(
      animation: _store,
      builder: (context, _) {
        return MaterialApp(
          navigatorKey: _navigatorKey,
          title: 'PulseFlow Agent',
          debugShowCheckedModeBanner: false,
          theme: AppTheme.light(),
          home: Builder(
            builder: (navContext) {
              if (!_splashDone || !_store.initialized) {
                return SplashScreen(
                  onReady: () {
                    setState(() => _splashDone = true);
                    WidgetsBinding.instance.addPostFrameCallback((_) {
                      if (mounted) _onStoreChanged();
                    });
                  },
                );
              }
              if (!_store.onboardingSeen) {
                return OnboardingScreen(
                  onFinish: () => _store.completeOnboarding(),
                );
              }
              if (!_store.authenticated) {
                return LoginOtpScreen(store: _store);
              }

              final screens = [
                HomeDashboardScreen(
                  store: _store,
                  onOpenCampaigns: () => setState(() => _tabIndex = 1),
                  onOpenQueue: () => setState(() => _tabIndex = 2),
                  onOpenWallet: () => setState(() => _tabIndex = 3),
                  onOpenNotifications: () => Navigator.of(navContext).push(
                    MaterialPageRoute(
                      builder: (_) => NotificationsScreen(store: _store),
                    ),
                  ),
                  onOpenCampaignDetail: (c) => _openCampaignFlow(navContext, c),
                ),
                CampaignsListScreen(
                  store: _store,
                  onOpenDetails: (c) => _openCampaignFlow(navContext, c),
                ),
                LiveQueueScreen(
                  store: _store,
                  onOpenHistory: () => Navigator.of(navContext).push(
                    MaterialPageRoute(
                      builder: (_) => ApplicationHistoryScreen(store: _store),
                    ),
                  ),
                ),
                WalletScreen(store: _store),
                ProfileSettingsScreen(store: _store),
              ];

              return LayoutBuilder(
                builder: (context, constraints) {
                  final wide = constraints.maxWidth >= 720;
                  final banner = _store.activeLiveBanner;
                  return PopScope(
                    canPop: false,
                    onPopInvokedWithResult: (didPop, _) {
                      if (didPop) return;
                      final nav = _navigatorKey.currentState;
                      if (nav != null && nav.canPop()) {
                        nav.pop();
                        return;
                      }
                      if (_tabIndex != 0) {
                        AppHaptics.tap();
                        setState(() => _tabIndex = 0);
                        return;
                      }
                      final now = DateTime.now();
                      if (_lastBackPressedAt == null ||
                          now.difference(_lastBackPressedAt!) >
                              const Duration(seconds: 2)) {
                        _lastBackPressedAt = now;
                        AppToast.show(
                          navContext,
                          'Press back again to exit PulseFlow',
                        );
                        return;
                      }
                      SystemNavigator.pop();
                    },
                    child: Stack(
                    children: [
                      GlassScaffold(
                        body: SafeArea(
                          child: wide
                              ? Row(
                                  children: [
                                    NavigationRail(
                                      selectedIndex: _tabIndex,
                                      onDestinationSelected: (i) =>
                                          setState(() => _tabIndex = i),
                                      labelType: NavigationRailLabelType.all,
                                      backgroundColor: AppColors.surface,
                                      indicatorColor: AppColors.blue.withValues(
                                        alpha: 0.11,
                                      ),
                                      destinations: const [
                                        NavigationRailDestination(
                                          icon: Icon(Icons.home_rounded),
                                          selectedIcon: Icon(
                                            Icons.home_rounded,
                                          ),
                                          label: Text('Home'),
                                        ),
                                        NavigationRailDestination(
                                          icon: Icon(Icons.campaign_rounded),
                                          selectedIcon: Icon(
                                            Icons.campaign_rounded,
                                          ),
                                          label: Text('Campaigns'),
                                        ),
                                        NavigationRailDestination(
                                          icon: Icon(Icons.layers_rounded),
                                          selectedIcon: Icon(
                                            Icons.layers_rounded,
                                          ),
                                          label: Text('Queue'),
                                        ),
                                        NavigationRailDestination(
                                          icon: Icon(
                                            Icons
                                                .account_balance_wallet_rounded,
                                          ),
                                          selectedIcon: Icon(
                                            Icons
                                                .account_balance_wallet_rounded,
                                          ),
                                          label: Text('Wallet'),
                                        ),
                                        NavigationRailDestination(
                                          icon: Icon(Icons.person_rounded),
                                          selectedIcon: Icon(
                                            Icons.person_rounded,
                                          ),
                                          label: Text('Profile'),
                                        ),
                                      ],
                                    ),
                                    const VerticalDivider(
                                      width: 1,
                                      thickness: 1,
                                    ),
                                    Expanded(
                                      child: IndexedStack(
                                        index: _tabIndex,
                                        children: screens,
                                      ),
                                    ),
                                  ],
                                )
                              : IndexedStack(
                                  index: _tabIndex,
                                  children: screens,
                                ),
                        ),
                        bottomNavigationBar: wide
                            ? null
                            : DecoratedBox(
                                decoration: const BoxDecoration(
                                  border: Border(
                                    top: BorderSide(color: AppColors.border),
                                  ),
                                ),
                                child: NavigationBar(
                                  selectedIndex: _tabIndex,
                                  onDestinationSelected: (i) =>
                                      setState(() => _tabIndex = i),
                                  destinations: const [
                                    NavigationDestination(
                                      icon: Icon(Icons.home_rounded),
                                      selectedIcon: Icon(Icons.home_rounded),
                                      label: 'Home',
                                    ),
                                    NavigationDestination(
                                      icon: Icon(Icons.campaign_rounded),
                                      selectedIcon: Icon(
                                        Icons.campaign_rounded,
                                      ),
                                      label: 'Campaigns',
                                    ),
                                    NavigationDestination(
                                      icon: Icon(Icons.layers_rounded),
                                      selectedIcon: Icon(Icons.layers_rounded),
                                      label: 'Queue',
                                    ),
                                    NavigationDestination(
                                      icon: Icon(
                                        Icons.account_balance_wallet_rounded,
                                      ),
                                      selectedIcon: Icon(
                                        Icons.account_balance_wallet_rounded,
                                      ),
                                      label: 'Wallet',
                                    ),
                                    NavigationDestination(
                                      icon: Icon(Icons.person_rounded),
                                      selectedIcon: Icon(Icons.person_rounded),
                                      label: 'Profile',
                                    ),
                                  ],
                                ),
                              ),
                      ),
                      if (banner != null)
                        Positioned(
                          left: 12,
                          right: 12,
                          bottom: wide ? 16 : 92,
                          child: SafeArea(
                            top: false,
                            child: _UberLiveBannerCard(
                              title: (banner['title'] ?? 'Campaign Live Now')
                                  .toString(),
                              body: (banner['body'] ?? '').toString(),
                              eventType: (banner['event_type'] ?? '').toString(),
                              badgeOverride: banner['badge_label']?.toString(),
                              ctaOverride: banner['cta_label']?.toString(),
                              iconUrl: banner['icon_url']?.toString(),
                              imageUrl: banner['image_url']?.toString(),
                              onAccept: () {
                                final link = (banner['deep_link'] ?? '')
                                    .toString();
                                _store.dismissLiveBanner();
                                if (link.isNotEmpty) {
                                  _handleDeepLink(link);
                                } else {
                                  setState(() => _tabIndex = 1);
                                }
                              },
                              onSkip: () => _store.dismissLiveBanner(),
                            ),
                          ),
                        ),
                    ],
                  ),
                );
                },
              );
            },
          ),
        );
      },
    );
  }
}

class _UberLiveBannerCard extends StatefulWidget {
  final String title;
  final String body;
  final String eventType;
  final String? badgeOverride;
  final String? ctaOverride;
  final String? iconUrl;
  final String? imageUrl;
  final VoidCallback onAccept;
  final VoidCallback onSkip;

  const _UberLiveBannerCard({
    required this.title,
    required this.body,
    this.eventType = '',
    this.badgeOverride,
    this.ctaOverride,
    this.iconUrl,
    this.imageUrl,
    required this.onAccept,
    required this.onSkip,
  });

  @override
  State<_UberLiveBannerCard> createState() => _UberLiveBannerCardState();
}

class _UberLiveBannerCardState extends State<_UberLiveBannerCard>
    with SingleTickerProviderStateMixin {
  late final AnimationController _pulseCtrl = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 950),
  )..repeat(reverse: true);

  @override
  void dispose() {
    _pulseCtrl.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final (
      String defaultBadge,
      Color accent,
      Color bgColor,
      String defaultCta,
      IconData ctaIcon,
    ) = switch (widget.eventType) {
      'processing_started' => (
        'LIVE DESK',
        AppColors.emerald,
        const Color(0xFF05291E),
        'Open Live Chat',
        Icons.chat_rounded,
      ),
      'documents_required' => (
        'DOCS NEEDED',
        AppColors.rose,
        const Color(0xFF280B16),
        'Re-Upload Docs',
        Icons.upload_file_rounded,
      ),
      'otp_wrong' => (
        'RETRY OTP',
        AppColors.amber,
        const Color(0xFF261805),
        'Retry OTP',
        Icons.pin_rounded,
      ),
      'campaign_access_approved' => (
        'UNLOCKED',
        const Color(0xFF6366F1),
        const Color(0xFF101533),
        'Accept & Start',
        Icons.bolt_rounded,
      ),
      _ => (
        'LIVE NOW',
        AppColors.emerald,
        const Color(0xFF0F172A),
        'Accept & Start',
        Icons.bolt_rounded,
      ),
    };
    final badgeText = (widget.badgeOverride ?? '').trim().isNotEmpty
        ? widget.badgeOverride!.trim()
        : defaultBadge;
    final ctaText = (widget.ctaOverride ?? '').trim().isNotEmpty
        ? widget.ctaOverride!.trim()
        : defaultCta;

    return Material(
      elevation: 16,
      color: bgColor,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(20),
        side: BorderSide(color: accent.withValues(alpha: 0.72), width: 1.5),
      ),
      child: Padding(
        padding: const EdgeInsets.fromLTRB(16, 14, 16, 14),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                AnimatedBuilder(
                  animation: _pulseCtrl,
                  builder: (_, _) => Container(
                    padding: const EdgeInsets.symmetric(
                      horizontal: 9,
                      vertical: 4,
                    ),
                    decoration: BoxDecoration(
                      color: Color.lerp(
                        accent,
                        accent.withValues(alpha: 0.78),
                        _pulseCtrl.value,
                      ),
                      borderRadius: BorderRadius.circular(999),
                    ),
                    child: Row(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Container(
                          width: 7,
                          height: 7,
                          decoration: BoxDecoration(
                            color: Colors.white.withValues(
                              alpha: 0.55 + (0.45 * _pulseCtrl.value),
                            ),
                            shape: BoxShape.circle,
                          ),
                        ),
                        const SizedBox(width: 5),
                        Text(
                          badgeText,
                          style: const TextStyle(
                            color: Colors.white,
                            fontSize: 10.5,
                            fontWeight: FontWeight.w800,
                            letterSpacing: 0.3,
                          ),
                        ),
                      ],
                    ),
                  ),
                ),
                const SizedBox(width: 10),
                Expanded(
                  child: Text(
                    widget.title,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: const TextStyle(
                      color: Colors.white,
                      fontWeight: FontWeight.w800,
                      fontSize: 14.5,
                    ),
                  ),
                ),
                if (widget.iconUrl != null && widget.iconUrl!.isNotEmpty) ...[
                  const SizedBox(width: 8),
                  ClipRRect(
                    borderRadius: BorderRadius.circular(8),
                    child: Image.network(
                      widget.iconUrl!,
                      width: 30,
                      height: 30,
                      fit: BoxFit.cover,
                      errorBuilder: (_, _, _) => const SizedBox.shrink(),
                    ),
                  ),
                ],
              ],
            ),
            if (widget.body.isNotEmpty) ...[
              const SizedBox(height: 6),
              Text(
                widget.body,
                maxLines: 2,
                overflow: TextOverflow.ellipsis,
                style: TextStyle(
                  color: Colors.white.withValues(alpha: 0.84),
                  fontSize: 12.5,
                ),
              ),
            ],
            if (widget.imageUrl != null && widget.imageUrl!.isNotEmpty) ...[
              const SizedBox(height: 8),
              ClipRRect(
                borderRadius: BorderRadius.circular(10),
                child: Image.network(
                  widget.imageUrl!,
                  width: double.infinity,
                  height: 110,
                  fit: BoxFit.cover,
                  errorBuilder: (_, _, _) => const SizedBox.shrink(),
                ),
              ),
            ],
            const SizedBox(height: 12),
            Row(
              children: [
                Expanded(
                  child: OutlinedButton(
                    onPressed: widget.onSkip,
                    style: OutlinedButton.styleFrom(
                      foregroundColor: Colors.white70,
                      side: BorderSide(
                        color: Colors.white.withValues(alpha: 0.25),
                      ),
                      shape: RoundedRectangleBorder(
                        borderRadius: BorderRadius.circular(12),
                      ),
                    ),
                    child: const Text('Skip'),
                  ),
                ),
                const SizedBox(width: 10),
                Expanded(
                  flex: 2,
                  child: FilledButton.icon(
                    onPressed: widget.onAccept,
                    style: FilledButton.styleFrom(
                      backgroundColor: accent,
                      foregroundColor: Colors.white,
                      shape: RoundedRectangleBorder(
                        borderRadius: BorderRadius.circular(12),
                      ),
                    ),
                    icon: Icon(ctaIcon, size: 18),
                    label: Text(
                      ctaText,
                      style: const TextStyle(fontWeight: FontWeight.w800),
                    ),
                  ),
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }
}

class _CampaignOutcomeDialog extends StatelessWidget {
  final bool isCredited;
  final String eventType;
  final String title;
  final String subtitle;
  final ApplicationRecord? application;
  final VoidCallback? onDismiss;
  final VoidCallback onOpenTarget;

  const _CampaignOutcomeDialog({
    required this.isCredited,
    this.eventType = '',
    required this.title,
    required this.subtitle,
    this.application,
    this.onDismiss,
    required this.onOpenTarget,
  });

  @override
  Widget build(BuildContext context) {
    final accent = isCredited ? AppColors.emerald : AppColors.blue;
    final isPayout =
        eventType == 'commission_credited' ||
        eventType == 'withdrawal_paid' ||
        eventType == 'withdrawal_approved';
    return Dialog(
      backgroundColor: Colors.transparent,
      insetPadding: const EdgeInsets.symmetric(horizontal: 22),
      child: GlassCard(
        elevated: true,
        accentColor: accent,
        padding: const EdgeInsets.all(20),
        radius: 22,
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Stack(
              alignment: Alignment.center,
              children: [
                if (isCredited || isPayout)
                  Container(
                    width: 82,
                    height: 82,
                    decoration: BoxDecoration(
                      shape: BoxShape.circle,
                      gradient: RadialGradient(
                        colors: [
                          AppColors.emerald.withValues(alpha: 0.24),
                          AppColors.amber.withValues(alpha: 0.08),
                          Colors.transparent,
                        ],
                      ),
                    ),
                  ),
                Container(
                  width: 58,
                  height: 58,
                  decoration: BoxDecoration(
                    gradient: isCredited
                        ? AppColors.emeraldGradient
                        : AppColors.primaryGradient,
                    borderRadius: BorderRadius.circular(18),
                    boxShadow: [
                      BoxShadow(
                        color: accent.withValues(alpha: 0.30),
                        blurRadius: 14,
                        offset: const Offset(0, 6),
                      ),
                    ],
                  ),
                  child: Icon(
                    isCredited
                        ? Icons.celebration_rounded
                        : Icons.verified_rounded,
                    color: Colors.white,
                    size: 30,
                  ),
                ),
                if (isCredited) ...[
                  const Positioned(
                    top: 6,
                    right: 10,
                    child: Icon(
                      Icons.auto_awesome_rounded,
                      size: 16,
                      color: AppColors.amber,
                    ),
                  ),
                  const Positioned(
                    bottom: 8,
                    left: 8,
                    child: Icon(
                      Icons.star_rounded,
                      size: 14,
                      color: AppColors.emerald,
                    ),
                  ),
                ],
              ],
            ),
            const SizedBox(height: 12),
            if (isCredited)
              Container(
                padding: const EdgeInsets.symmetric(
                  horizontal: 10,
                  vertical: 4,
                ),
                decoration: BoxDecoration(
                  color: AppColors.emerald.withValues(alpha: 0.14),
                  borderRadius: BorderRadius.circular(999),
                  border: Border.all(
                    color: AppColors.emerald.withValues(alpha: 0.38),
                  ),
                ),
                child: Text(
                  eventType == 'withdrawal_paid'
                      ? '💸 PAYOUT COMPLETED'
                      : '🎉 WALLET REWARD UNLOCKED',
                  style: const TextStyle(
                    fontSize: 10.5,
                    fontWeight: FontWeight.w800,
                    color: AppColors.emerald,
                    letterSpacing: 0.4,
                  ),
                ),
              )
            else
              const StatusBadge(status: 'Verification Successful'),
            const SizedBox(height: 10),
            Text(
              title,
              textAlign: TextAlign.center,
              style: const TextStyle(
                fontSize: 18,
                fontWeight: FontWeight.w800,
                color: AppColors.textPrimary,
              ),
            ),
            if (subtitle.isNotEmpty) ...[
              const SizedBox(height: 6),
              Text(
                subtitle,
                textAlign: TextAlign.center,
                style: const TextStyle(
                  fontSize: 13,
                  color: AppColors.textSecondary,
                ),
              ),
            ],
            if (application != null) ...[
              const SizedBox(height: 12),
              Container(
                width: double.infinity,
                padding: const EdgeInsets.all(10),
                decoration: BoxDecoration(
                  color: AppColors.surfaceSubtle,
                  borderRadius: BorderRadius.circular(12),
                  border: Border.all(color: AppColors.border),
                ),
                child: Column(
                  children: [
                    Text(
                      '${application!.appUid} • ${application!.customerName}',
                      style: const TextStyle(
                        fontWeight: FontWeight.w700,
                        fontSize: 13,
                      ),
                    ),
                    const SizedBox(height: 2),
                    Text(
                      'Payout: INR ${application!.commissionSnapshot.toStringAsFixed(0)}',
                      style: TextStyle(
                        color: accent,
                        fontWeight: FontWeight.w800,
                        fontSize: 13,
                      ),
                    ),
                  ],
                ),
              ),
            ],
            const SizedBox(height: 16),
            Row(
              children: [
                Expanded(
                  child: OutlinedButton(
                    onPressed: onDismiss ?? () => Navigator.of(context).pop(),
                    child: const Text('Dismiss'),
                  ),
                ),
                const SizedBox(width: 10),
                Expanded(
                  child: FilledButton(
                    onPressed: onOpenTarget,
                    style: FilledButton.styleFrom(backgroundColor: accent),
                    child: Text(isCredited ? 'Open Wallet' : 'View Lead'),
                  ),
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }
}
