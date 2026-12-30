import 'package:flutter/material.dart';
import '../../core/notifications/fcm_service.dart';
import '../../core/theme/app_theme.dart';
import '../../core/utils/app_feedback.dart';
import '../../core/widgets/glass_card.dart';
import '../../data/models/application_record.dart';
import '../../data/models/campaign.dart';
import '../../state/agent_store.dart';
import '../queue/document_resubmit_screen.dart';
import '../queue/provider_otp_dialog.dart';

class HomeDashboardScreen extends StatelessWidget {
  final AgentStore store;
  final VoidCallback onOpenCampaigns;
  final VoidCallback onOpenQueue;
  final VoidCallback onOpenWallet;
  final VoidCallback onOpenNotifications;
  final ValueChanged<Campaign> onOpenCampaignDetail;

  const HomeDashboardScreen({
    super.key,
    required this.store,
    required this.onOpenCampaigns,
    required this.onOpenQueue,
    required this.onOpenWallet,
    required this.onOpenNotifications,
    required this.onOpenCampaignDetail,
  });

  @override
  Widget build(BuildContext context) {
    final wallet = store.walletSummary;
    final apps = store.applications;
    final approvedCount = apps
        .where((a) => a.status == 'Approved' || a.status == 'Completed')
        .length;
    final activeQueue = store.queuedAndActiveApplications;

    return RefreshIndicator(
      onRefresh: () async {
        AppHaptics.tap();
        await store.refreshAll();
      },
      child: ListView(
        padding: const EdgeInsets.fromLTRB(16, 12, 16, 24),
        children: [
          Row(
            children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      'Hello, ${store.user?.fullName ?? 'Agent'}',
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: const TextStyle(
                        fontSize: 21,
                        fontWeight: FontWeight.w800,
                        letterSpacing: -0.4,
                      ),
                    ),
                    const SizedBox(height: 2),
                    Text(
                      'ID: ${store.user?.agentCode ?? '-'} • Live Sync',
                      style: const TextStyle(
                        fontSize: 12.5,
                        color: AppColors.textMuted,
                      ),
                    ),
                  ],
                ),
              ),
              IconButton.outlined(
                onPressed: () {
                  AppHaptics.tap();
                  onOpenNotifications();
                },
                style: IconButton.styleFrom(
                  side: const BorderSide(color: AppColors.border),
                  backgroundColor: AppColors.surface,
                ),
                icon: Badge(
                  isLabelVisible: store.unreadNotificationCount > 0,
                  label: Text('${store.unreadNotificationCount}'),
                  child: const Icon(Icons.notifications_rounded, size: 21),
                ),
              ),
            ],
          ),
          const SizedBox(height: 14),
          if (store.errorMessage != null) ...[
            ErrorBannerCard(
              message: store.errorMessage!,
              onRetry: () => store.refreshAll(),
            ),
            const SizedBox(height: 12),
          ],
          const _OverlayPermissionBanner(),

          // Wallet Highlight Hero
          GlassCard(
            gradient: AppColors.fintechGradient,
            onTap: onOpenWallet,
            padding: const EdgeInsets.all(20),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Row(
                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                  children: [
                    const Text(
                      'Available Balance',
                      style: TextStyle(
                        color: Colors.white70,
                        fontSize: 12.5,
                        fontWeight: FontWeight.w600,
                      ),
                    ),
                    Container(
                      padding: const EdgeInsets.symmetric(
                        horizontal: 10,
                        vertical: 3,
                      ),
                      decoration: BoxDecoration(
                        color: Colors.white.withValues(alpha: 0.16),
                        borderRadius: BorderRadius.circular(999),
                      ),
                      child: const Row(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Icon(
                            Icons.account_balance_wallet_rounded,
                            size: 12,
                            color: Colors.white,
                          ),
                          SizedBox(width: 5),
                          Text(
                            'Wallet',
                            style: TextStyle(
                              color: Colors.white,
                              fontSize: 11,
                              fontWeight: FontWeight.w600,
                            ),
                          ),
                        ],
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 8),
                Text(
                  '${wallet?.currency ?? 'INR'} ${(wallet?.availableBalance ?? 0).toStringAsFixed(2)}',
                  style: AppTypography.tabular.copyWith(
                    color: Colors.white,
                    fontSize: 28,
                    fontWeight: FontWeight.w800,
                    letterSpacing: -0.6,
                  ),
                ),
                const SizedBox(height: 16),
                Row(
                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                  children: [
                    _MiniWhiteStat(
                      'Total Earned',
                      (wallet?.totalCredits ?? 0).toStringAsFixed(0),
                    ),
                    _MiniWhiteStat(
                      'Pending Payout',
                      (wallet?.pendingWithdrawals ?? 0).toStringAsFixed(0),
                    ),
                    _MiniWhiteStat('Approved', '$approvedCount'),
                  ],
                ),
              ],
            ),
          ),
          const SizedBox(height: 14),

          // Unified 2x2 Metrics Surface (less visual clutter than 4 separate drop-shadow cards)
          LayoutBuilder(
            builder: (context, constraints) {
              final tiles = [
                _MetricItem(
                  'Live Campaigns',
                  '${store.campaigns.length}',
                  Icons.campaign_rounded,
                  AppColors.blue,
                  onOpenCampaigns,
                ),
                _MetricItem(
                  'Submitted',
                  '${apps.length}',
                  Icons.assignment_turned_in_rounded,
                  AppColors.violet,
                  onOpenQueue,
                ),
                _MetricItem(
                  'In Queue',
                  '${activeQueue.length}',
                  Icons.layers_rounded,
                  AppColors.amber,
                  onOpenQueue,
                ),
                _MetricItem(
                  'Approved',
                  '$approvedCount',
                  Icons.verified_rounded,
                  AppColors.emerald,
                  onOpenQueue,
                ),
              ];
              final isWide = constraints.maxWidth >= 720;
              if (isWide) {
                return Row(
                  children: [
                    for (var i = 0; i < tiles.length; i++) ...[
                      Expanded(child: _MetricTile(item: tiles[i])),
                      if (i < tiles.length - 1) const SizedBox(width: 10),
                    ],
                  ],
                );
              }
              return Column(
                children: [
                  Row(
                    children: [
                      Expanded(child: _MetricTile(item: tiles[0])),
                      const SizedBox(width: 10),
                      Expanded(child: _MetricTile(item: tiles[1])),
                    ],
                  ),
                  const SizedBox(height: 10),
                  Row(
                    children: [
                      Expanded(child: _MetricTile(item: tiles[2])),
                      const SizedBox(width: 10),
                      Expanded(child: _MetricTile(item: tiles[3])),
                    ],
                  ),
                ],
              );
            },
          ),
          const SizedBox(height: 20),

          if (apps.any(
            (a) =>
                a.pendingOtpRequest != null ||
                a.status == 'Documents Required' ||
                (a.status == 'Verification Pending' && a.providerOtpEnabled),
          )) ...[
            const SectionHeader(title: 'Action Needed'),
            const SizedBox(height: 10),
            SectionListGroup(
              children: apps
                  .where(
                    (a) =>
                        a.pendingOtpRequest != null ||
                        a.status == 'Documents Required' ||
                        (a.status == 'Verification Pending' &&
                            a.providerOtpEnabled),
                  )
                  .take(4)
                  .map((a) {
                    final isDocs = a.status == 'Documents Required';
                    final isOtpReq = a.pendingOtpRequest != null;
                    final cta = isDocs
                        ? 'Re-Upload'
                        : (isOtpReq ? 'Enter OTP' : 'Verify OTP');
                    return InkWell(
                      onTap: () {
                        AppHaptics.tap();
                        if (isDocs) {
                          Navigator.of(context).push(
                            MaterialPageRoute(
                              builder: (_) => DocumentResubmitScreen(
                                store: store,
                                application: a,
                              ),
                            ),
                          );
                        } else if (isOtpReq) {
                          final req = a.pendingOtpRequest!;
                          final wrong = a.latestWrongOtpRequest;
                          showDialog<ApplicationRecord>(
                            context: context,
                            builder: (_) => CustomerOtpRequestDialog(
                              store: store,
                              application: a,
                              request: req,
                              isWrongRetry: wrong != null,
                              wrongReason: wrong?.wrongReason,
                            ),
                          );
                        } else {
                          showDialog<ApplicationRecord>(
                            context: context,
                            builder: (_) => ProviderOtpDialog(
                              store: store,
                              application: a,
                            ),
                          );
                        }
                      },
                      child: Padding(
                        padding: const EdgeInsets.symmetric(
                          horizontal: 14,
                          vertical: 12,
                        ),
                        child: Row(
                          children: [
                            Container(
                              width: 38,
                              height: 38,
                              decoration: BoxDecoration(
                                color: (isDocs ? AppColors.rose : AppColors.amber)
                                    .withValues(alpha: 0.12),
                                borderRadius: BorderRadius.circular(10),
                              ),
                              child: Icon(
                                isDocs
                                    ? Icons.upload_file_rounded
                                    : Icons.pin_rounded,
                                color:
                                    isDocs ? AppColors.rose : AppColors.amber,
                                size: 20,
                              ),
                            ),
                            const SizedBox(width: 12),
                            Expanded(
                              child: Column(
                                crossAxisAlignment: CrossAxisAlignment.start,
                                children: [
                                  Text(
                                    '${a.appUid} • ${a.customerName}',
                                    maxLines: 1,
                                    overflow: TextOverflow.ellipsis,
                                    style: const TextStyle(
                                      fontWeight: FontWeight.w700,
                                      fontSize: 13.5,
                                    ),
                                  ),
                                  Text(
                                    a.campaignTitle,
                                    maxLines: 1,
                                    overflow: TextOverflow.ellipsis,
                                    style: const TextStyle(
                                      fontSize: 12,
                                      color: AppColors.textMuted,
                                    ),
                                  ),
                                ],
                              ),
                            ),
                            const SizedBox(width: 8),
                            Container(
                              padding: const EdgeInsets.symmetric(
                                horizontal: 10,
                                vertical: 5,
                              ),
                              decoration: BoxDecoration(
                                color: (isDocs
                                        ? AppColors.rose
                                        : AppColors.blue)
                                    .withValues(alpha: 0.12),
                                borderRadius: BorderRadius.circular(999),
                              ),
                              child: Text(
                                cta,
                                style: TextStyle(
                                  fontSize: 11.5,
                                  fontWeight: FontWeight.w700,
                                  color:
                                      isDocs ? AppColors.rose : AppColors.blue,
                                ),
                              ),
                            ),
                          ],
                        ),
                      ),
                    );
                  })
                  .toList(),
            ),
            const SizedBox(height: 20),
          ],

          SectionHeader(
            title: 'Live Campaigns',
            actionLabel: 'See All',
            onAction: onOpenCampaigns,
          ),
          const SizedBox(height: 10),
          if (store.campaigns.isEmpty)
            const EmptyStateView(
              icon: Icons.campaign_rounded,
              title: 'No live campaigns available',
            )
          else
            SectionListGroup(
              children: store.campaigns
                  .take(3)
                  .map(
                    (c) => InkWell(
                      onTap: () {
                        AppHaptics.tap();
                        onOpenCampaignDetail(c);
                      },
                      child: Padding(
                        padding: const EdgeInsets.symmetric(
                          horizontal: 14,
                          vertical: 13,
                        ),
                        child: Row(
                          children: [
                            Container(
                              width: 40,
                              height: 40,
                              decoration: BoxDecoration(
                                color: AppColors.blue.withValues(alpha: 0.09),
                                borderRadius: BorderRadius.circular(10),
                              ),
                              child: const Icon(
                                Icons.work_rounded,
                                color: AppColors.blue,
                                size: 20,
                              ),
                            ),
                            const SizedBox(width: 12),
                            Expanded(
                              child: Column(
                                crossAxisAlignment: CrossAxisAlignment.start,
                                children: [
                                  Text(
                                    c.title,
                                    style: const TextStyle(
                                      fontWeight: FontWeight.w600,
                                      fontSize: 14.5,
                                    ),
                                  ),
                                  const SizedBox(height: 2),
                                  Text(
                                    '${c.category} • ${c.fields.length} fields',
                                    style: const TextStyle(
                                      color: AppColors.textMuted,
                                      fontSize: 12,
                                    ),
                                  ),
                                ],
                              ),
                            ),
                            const SizedBox(width: 8),
                            Column(
                              crossAxisAlignment: CrossAxisAlignment.end,
                              children: [
                                Text(
                                  '+${c.commissionAmount.toStringAsFixed(0)}',
                                  style: AppTypography.tabular.copyWith(
                                    color: AppColors.emerald,
                                    fontWeight: FontWeight.w700,
                                    fontSize: 14.5,
                                  ),
                                ),
                                const SizedBox(height: 4),
                                const StatusBadge(status: 'published'),
                              ],
                            ),
                          ],
                        ),
                      ),
                    ),
                  )
                  .toList(),
            ),
        ],
      ),
    );
  }
}

class _MiniWhiteStat extends StatelessWidget {
  final String label;
  final String value;
  const _MiniWhiteStat(this.label, this.value);

  @override
  Widget build(BuildContext context) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(
          label,
          style: const TextStyle(color: Colors.white70, fontSize: 11),
        ),
        const SizedBox(height: 2),
        Text(
          value,
          style: AppTypography.tabular.copyWith(
            color: Colors.white,
            fontWeight: FontWeight.w700,
            fontSize: 14.5,
          ),
        ),
      ],
    );
  }
}

class _MetricItem {
  final String label;
  final String value;
  final IconData icon;
  final Color color;
  final VoidCallback onTap;

  const _MetricItem(this.label, this.value, this.icon, this.color, this.onTap);
}

class _MetricTile extends StatelessWidget {
  final _MetricItem item;
  const _MetricTile({required this.item});

  @override
  Widget build(BuildContext context) {
    return GlassCard(
      accentColor: item.color,
      padding: const EdgeInsets.all(14),
      onTap: () {
        AppHaptics.tap();
        item.onTap();
      },
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Container(
                width: 34,
                height: 34,
                decoration: BoxDecoration(
                  color: item.color,
                  borderRadius: BorderRadius.circular(10),
                  boxShadow: [
                    BoxShadow(
                      color: item.color.withValues(alpha: 0.28),
                      blurRadius: 8,
                      offset: const Offset(0, 3),
                    ),
                  ],
                ),
                child: Icon(item.icon, size: 17, color: Colors.white),
              ),
              const SizedBox(width: 9),
              Expanded(
                child: Text(
                  item.label,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(
                    fontSize: 12,
                    fontWeight: FontWeight.w700,
                    color: AppColors.textSecondary,
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: 10),
          Text(
            item.value,
            style: AppTypography.tabular.copyWith(
              fontSize: 22,
              fontWeight: FontWeight.w800,
              color: AppColors.textPrimary,
            ),
          ),
        ],
      ),
    );
  }
}

class _OverlayPermissionBanner extends StatefulWidget {
  const _OverlayPermissionBanner();

  @override
  State<_OverlayPermissionBanner> createState() =>
      _OverlayPermissionBannerState();
}

class _OverlayPermissionBannerState extends State<_OverlayPermissionBanner>
    with WidgetsBindingObserver {
  bool _granted = true;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _check();
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) {
      _check();
    }
  }

  Future<void> _check() async {
    final ok = await FcmService.instance.canDrawOverlays();
    if (mounted && ok != _granted) {
      setState(() => _granted = ok);
    }
  }

  @override
  Widget build(BuildContext context) {
    if (_granted) return const SizedBox.shrink();
    return Container(
      margin: const EdgeInsets.only(bottom: 14),
      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
      decoration: BoxDecoration(
        color: const Color(0xFFFFFBEB),
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: const Color(0xFFFDE68A)),
      ),
      child: Row(
        children: [
          const Icon(Icons.layers_rounded, color: AppColors.amber, size: 22),
          const SizedBox(width: 10),
          const Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  'Enable Appear on Top',
                  style: TextStyle(fontWeight: FontWeight.w700, fontSize: 13.5),
                ),
                Text(
                  'Allow live pop-up alerts over navbar',
                  style: TextStyle(fontSize: 11.5, color: AppColors.textMuted),
                ),
              ],
            ),
          ),
          const SizedBox(width: 8),
          FilledButton(
            onPressed: () async {
              AppHaptics.tap();
              await FcmService.instance.requestOverlayPermission();
              await Future.delayed(const Duration(seconds: 1));
              await _check();
            },
            style: FilledButton.styleFrom(
              padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
            ),
            child: const Text('Enable'),
          ),
        ],
      ),
    );
  }
}
