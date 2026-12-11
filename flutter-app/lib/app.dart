import 'package:flutter/material.dart';
import 'core/theme/app_theme.dart';
import 'core/widgets/glass_card.dart';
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
import 'features/queue/live_queue_screen.dart';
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

class _PulseFlowAgentAppState extends State<PulseFlowAgentApp> {
  final _navigatorKey = GlobalKey<NavigatorState>();
  late final AgentStore _store;
  late bool _splashDone;
  int _tabIndex = 0;

  @override
  void initState() {
    super.initState();
    _store = widget.storeOverride ?? AgentStore();
    _store.onDeepLinkRequested = _handleDeepLink;
    _store.addListener(_onStoreChanged);
    _splashDone = widget.skipSplash;
    if (!_store.initialized) {
      _store.bootstrap();
    }
  }

  void _onStoreChanged() {
    if (_store.authenticated && _store.pendingDeepLink != null) {
      final link = _store.pendingDeepLink!;
      _store.pendingDeepLink = null;
      WidgetsBinding.instance.addPostFrameCallback((_) => _handleDeepLink(link));
    }
  }

  Future<void> _handleDeepLink(String rawLink) async {
    final uri = Uri.tryParse(rawLink);
    if (uri == null || uri.scheme != 'pulseflow') return;
    final host = uri.host;
    final seg = uri.pathSegments.isNotEmpty ? int.tryParse(uri.pathSegments.first) : null;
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
              builder: (_) => ApplicationChatScreen(store: _store, application: match.first),
            ),
          );
        }
      }
      return;
    }
    if (host == 'notifications') {
      nav.push(MaterialPageRoute(builder: (_) => NotificationsScreen(store: _store)));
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
            builder: (_) => sub == 'detail'
                ? ApplicationDetailScreen(store: _store, application: match.first)
                : ApplicationChatScreen(store: _store, application: match.first),
          ),
        );
      }
    }
  }

  @override
  void dispose() {
    _store.removeListener(_onStoreChanged);
    if (_store.onDeepLinkRequested == _handleDeepLink) {
      _store.onDeepLinkRequested = null;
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
                return SplashScreen(onReady: () => setState(() => _splashDone = true));
              }
              if (!_store.onboardingSeen) {
                return OnboardingScreen(onFinish: () => _store.completeOnboarding());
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
                    MaterialPageRoute(builder: (_) => NotificationsScreen(store: _store)),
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
                    MaterialPageRoute(builder: (_) => ApplicationHistoryScreen(store: _store)),
                  ),
                ),
                WalletScreen(store: _store),
                ProfileSettingsScreen(store: _store),
              ];

              return LayoutBuilder(
                builder: (context, constraints) {
                  final wide = constraints.maxWidth >= 720;
                  return GlassScaffold(
                    body: SafeArea(
                      child: wide
                          ? Row(
                              children: [
                                NavigationRail(
                                  selectedIndex: _tabIndex,
                                  onDestinationSelected: (i) => setState(() => _tabIndex = i),
                                  labelType: NavigationRailLabelType.all,
                                  backgroundColor: Colors.white.withValues(alpha: 0.75),
                                  destinations: const [
                                    NavigationRailDestination(icon: Icon(Icons.home_outlined), selectedIcon: Icon(Icons.home_rounded), label: Text('Home')),
                                    NavigationRailDestination(icon: Icon(Icons.campaign_outlined), selectedIcon: Icon(Icons.campaign_rounded), label: Text('Campaigns')),
                                    NavigationRailDestination(icon: Icon(Icons.layers_outlined), selectedIcon: Icon(Icons.layers_rounded), label: Text('Queue')),
                                    NavigationRailDestination(icon: Icon(Icons.account_balance_wallet_outlined), selectedIcon: Icon(Icons.account_balance_wallet_rounded), label: Text('Wallet')),
                                    NavigationRailDestination(icon: Icon(Icons.person_outline_rounded), selectedIcon: Icon(Icons.person_rounded), label: Text('Profile')),
                                  ],
                                ),
                                Expanded(child: IndexedStack(index: _tabIndex, children: screens)),
                              ],
                            )
                          : IndexedStack(index: _tabIndex, children: screens),
                    ),
                    bottomNavigationBar: wide
                        ? null
                        : NavigationBar(
                            selectedIndex: _tabIndex,
                            onDestinationSelected: (i) => setState(() => _tabIndex = i),
                            destinations: const [
                              NavigationDestination(icon: Icon(Icons.home_outlined), selectedIcon: Icon(Icons.home_rounded), label: 'Home'),
                              NavigationDestination(icon: Icon(Icons.campaign_outlined), selectedIcon: Icon(Icons.campaign_rounded), label: 'Campaigns'),
                              NavigationDestination(icon: Icon(Icons.layers_outlined), selectedIcon: Icon(Icons.layers_rounded), label: 'Queue'),
                              NavigationDestination(icon: Icon(Icons.account_balance_wallet_outlined), selectedIcon: Icon(Icons.account_balance_wallet_rounded), label: 'Wallet'),
                              NavigationDestination(icon: Icon(Icons.person_outline_rounded), selectedIcon: Icon(Icons.person_rounded), label: 'Profile'),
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
