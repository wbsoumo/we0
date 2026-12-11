import 'package:flutter/material.dart';
import '../../core/theme/app_theme.dart';
import '../../core/widgets/glass_card.dart';
import '../../data/models/campaign.dart';
import '../../state/agent_store.dart';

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
    final approvedCount = apps.where((a) => a.status == 'Approved' || a.status == 'Completed').length;
    final activeQueue = store.queuedAndActiveApplications;

    return RefreshIndicator(
      onRefresh: () => store.refreshAll(),
      child: ListView(
        padding: const EdgeInsets.fromLTRB(16, 8, 16, 24),
        children: [
          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: [
              Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    'Hello, ${store.user?.fullName ?? 'Agent'}',
                    style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w800, letterSpacing: -0.4),
                  ),
                  Text(
                    store.previewMode ? 'Preview Workspace' : 'Live Sync Active',
                    style: const TextStyle(fontSize: 12.5, color: AppColors.textMuted),
                  ),
                ],
              ),
              IconButton.filledTonal(
                onPressed: onOpenNotifications,
                icon: Badge(
                  isLabelVisible: store.unreadNotificationCount > 0,
                  label: Text('${store.unreadNotificationCount}'),
                  child: const Icon(Icons.notifications_none_rounded),
                ),
              ),
            ],
          ),
          const SizedBox(height: 16),

          // Fintech Wallet Highlight Card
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
                    const Text('Available Balance', style: TextStyle(color: Colors.white70, fontSize: 13, fontWeight: FontWeight.w600)),
                    Container(
                      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                      decoration: BoxDecoration(
                        color: Colors.white.withValues(alpha: 0.18),
                        borderRadius: BorderRadius.circular(999),
                      ),
                      child: const Text('Wallet', style: TextStyle(color: Colors.white, fontSize: 11.5, fontWeight: FontWeight.w600)),
                    ),
                  ],
                ),
                const SizedBox(height: 8),
                Text(
                  '${wallet?.currency ?? 'INR'} ${(wallet?.availableBalance ?? 0).toStringAsFixed(2)}',
                  style: const TextStyle(color: Colors.white, fontSize: 30, fontWeight: FontWeight.w800, letterSpacing: -0.8),
                ),
                const SizedBox(height: 14),
                Row(
                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                  children: [
                    _MiniWhiteStat('Total Earned', (wallet?.totalCredits ?? 0).toStringAsFixed(0)),
                    _MiniWhiteStat('Pending Payout', (wallet?.pendingWithdrawals ?? 0).toStringAsFixed(0)),
                    _MiniWhiteStat('Approved', '$approvedCount'),
                  ],
                ),
              ],
            ),
          ),
          const SizedBox(height: 16),

          // KPI Grid
          LayoutBuilder(
            builder: (context, constraints) {
              final cols = constraints.maxWidth >= 900 ? 4 : 2;
              return GridView.count(
                shrinkWrap: true,
                physics: const NeverScrollableScrollPhysics(),
                crossAxisCount: cols,
                mainAxisSpacing: 12,
                crossAxisSpacing: 12,
                childAspectRatio: cols == 4 ? 1.55 : 1.75,
                children: [
                  _KpiTile('Live Campaigns', '${store.campaigns.length}', Icons.campaign_rounded, AppColors.blue, onOpenCampaigns),
                  _KpiTile('Submitted', '${apps.length}', Icons.assignment_turned_in_rounded, AppColors.violet, onOpenQueue),
                  _KpiTile('In Queue', '${activeQueue.length}', Icons.layers_rounded, AppColors.amber, onOpenQueue),
                  _KpiTile('Approved', '$approvedCount', Icons.verified_rounded, AppColors.emerald, onOpenQueue),
                ],
              );
            },
          ),
          const SizedBox(height: 20),

          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: [
              const Text('Live Campaigns', style: TextStyle(fontSize: 16.5, fontWeight: FontWeight.w800)),
              TextButton(onPressed: onOpenCampaigns, child: const Text('See All')),
            ],
          ),
          if (store.campaigns.isEmpty)
            const GlassCard(child: EmptyStateView(icon: Icons.campaign_outlined, title: 'No live campaigns available'))
          else
            ...store.campaigns.take(3).map(
                  (c) => Padding(
                    padding: const EdgeInsets.only(bottom: 10),
                    child: GlassCard(
                      onTap: () => onOpenCampaignDetail(c),
                      child: Row(
                        children: [
                          Container(
                            width: 46,
                            height: 46,
                            decoration: BoxDecoration(
                              color: AppColors.blue.withValues(alpha: 0.12),
                              borderRadius: BorderRadius.circular(14),
                            ),
                            child: const Icon(Icons.work_outline_rounded, color: AppColors.blue),
                          ),
                          const SizedBox(width: 12),
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(c.title, style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 14.5)),
                                const SizedBox(height: 2),
                                Text('${c.category} • ${c.fields.length} fields', style: const TextStyle(color: AppColors.textMuted, fontSize: 12)),
                              ],
                            ),
                          ),
                          Column(
                            crossAxisAlignment: CrossAxisAlignment.end,
                            children: [
                              Text('+${c.commissionAmount.toStringAsFixed(0)}', style: const TextStyle(color: AppColors.emerald, fontWeight: FontWeight.w800, fontSize: 15)),
                              const StatusBadge(status: 'published'),
                            ],
                          ),
                        ],
                      ),
                    ),
                  ),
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
        Text(label, style: const TextStyle(color: Colors.white70, fontSize: 11)),
        Text(value, style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w700, fontSize: 14)),
      ],
    );
  }
}

class _KpiTile extends StatelessWidget {
  final String label;
  final String value;
  final IconData icon;
  final Color color;
  final VoidCallback onTap;

  const _KpiTile(this.label, this.value, this.icon, this.color, this.onTap);

  @override
  Widget build(BuildContext context) {
    return GlassCard(
      onTap: onTap,
      padding: const EdgeInsets.all(14),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisAlignment: MainAxisAlignment.spaceBetween,
        children: [
          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: [
              Expanded(
                child: Text(
                  label,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600, color: AppColors.textMuted),
                ),
              ),
              const SizedBox(width: 6),
              Icon(icon, size: 18, color: color),
            ],
          ),
          Text(value, style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w800)),
        ],
      ),
    );
  }
}
