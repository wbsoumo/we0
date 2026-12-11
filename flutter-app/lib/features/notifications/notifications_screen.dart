import 'package:flutter/material.dart';
import '../../core/theme/app_theme.dart';
import '../../core/widgets/glass_card.dart';
import '../../state/agent_store.dart';

class NotificationsScreen extends StatelessWidget {
  final AgentStore store;
  const NotificationsScreen({super.key, required this.store});

  @override
  Widget build(BuildContext context) {
    final notifs = store.notifications;
    return GlassScaffold(
      appBar: AppBar(
        title: const Text('Notifications'),
        actions: [
          if (notifs.isNotEmpty)
            TextButton(
              onPressed: () => store.markAllNotificationsRead(),
              child: const Text('Mark All Read'),
            ),
        ],
      ),
      body: notifs.isEmpty
          ? const EmptyStateView(icon: Icons.notifications_off_outlined, title: 'No notifications yet')
          : ListView.separated(
              padding: const EdgeInsets.all(16),
              itemCount: notifs.length,
              separatorBuilder: (_, _) => const SizedBox(height: 10),
              itemBuilder: (_, i) {
                final n = notifs[i];
                return GlassCard(
                  onTap: (n.deepLink != null && n.deepLink!.isNotEmpty)
                      ? () => store.dispatchDeepLink(n.deepLink!)
                      : null,
                  child: Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Container(
                        width: 40,
                        height: 40,
                        decoration: BoxDecoration(
                          color: (n.isRead ? AppColors.textMuted : AppColors.blue).withValues(alpha: 0.12),
                          borderRadius: BorderRadius.circular(12),
                        ),
                        child: Icon(
                          _iconFor(n.eventType),
                          color: n.isRead ? AppColors.textMuted : AppColors.blue,
                          size: 20,
                        ),
                      ),
                      const SizedBox(width: 12),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Row(
                              mainAxisAlignment: MainAxisAlignment.spaceBetween,
                              children: [
                                Expanded(child: Text(n.title, style: TextStyle(fontWeight: n.isRead ? FontWeight.w600 : FontWeight.w800, fontSize: 14))),
                                if (!n.isRead)
                                  const Icon(Icons.circle, size: 8, color: AppColors.blue),
                              ],
                            ),
                            const SizedBox(height: 3),
                            Text(n.body, style: const TextStyle(color: AppColors.textMuted, fontSize: 12.5)),
                            const SizedBox(height: 4),
                            Text(n.createdAt, style: const TextStyle(color: AppColors.textMuted, fontSize: 11)),
                          ],
                        ),
                      ),
                    ],
                  ),
                );
              },
            ),
    );
  }

  IconData _iconFor(String type) {
    return switch (type) {
      'campaign_published' => Icons.campaign_rounded,
      'commission_credited' => Icons.account_balance_wallet_rounded,
      'verification_required' => Icons.verified_user_rounded,
      'withdrawal_paid' || 'withdrawal_requested' => Icons.payments_rounded,
      _ => Icons.notifications_rounded,
    };
  }
}
