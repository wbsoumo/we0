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
  late final AgentStore _store;
  late bool _splashDone;
  int _tabIndex = 0;

  @override
  void initState() {
    super.initState();
    _store = widget.storeOverride ?? AgentStore();
    _splashDone = widget.skipSplash;
    if (!_store.initialized) {
      _store.bootstrap();
    }
  }

  @override
  void dispose() {
    if (widget.storeOverride == null) {
      _store.dispose();
    }
    super.dispose();
  }

  void _openCampaignFlow(BuildContext navContext, Campaign campaign) {
    Navigator.of(navContext).push(
      MaterialPageRoute(
        builder: (_) => CampaignDetailsScreen(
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
