import 'package:flutter/material.dart';
import '../../core/theme/app_theme.dart';
import '../../core/utils/app_feedback.dart';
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
              onPressed: () {
                AppHaptics.tap();
                store.markAllNotificationsRead();
              },
              child: const Text('Mark All Read'),
            ),
        ],
      ),
      body: notifs.isEmpty
          ? const Padding(
              padding: EdgeInsets.all(16),
              child: EmptyStateView(
                icon: Icons.notifications_off_rounded,
                title: 'No notifications yet',
              ),
            )
          : ListView(
              padding: const EdgeInsets.all(16),
              children: [
                SectionListGroup(
                  children: notifs.map((n) {
                    return InkWell(
                      onTap: () {
                        AppHaptics.tap();
                        if (!n.isRead) {
                          store.markNotificationRead(n.id);
                        }
                        if (n.deepLink != null && n.deepLink!.isNotEmpty) {
                          store.dispatchDeepLink(n.deepLink!);
                        }
                      },
                      child: Padding(
                        padding: const EdgeInsets.all(14),
                        child: Row(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Container(
                              width: 40,
                              height: 40,
                              decoration: BoxDecoration(
                                color:
                                    (n.isRead
                                            ? AppColors.textMuted
                                            : AppColors.blue)
                                        .withValues(alpha: 0.10),
                                borderRadius: BorderRadius.circular(10),
                              ),
                              clipBehavior: Clip.antiAlias,
                              child: (n.iconUrl != null && n.iconUrl!.isNotEmpty)
                                  ? Image.network(
                                      n.iconUrl!,
                                      width: 40,
                                      height: 40,
                                      fit: BoxFit.cover,
                                      errorBuilder: (_, _, _) => Icon(
                                        _iconFor(n.eventType),
                                        color: n.isRead
                                            ? AppColors.textMuted
                                            : AppColors.blue,
                                        size: 19,
                                      ),
                                    )
                                  : Icon(
                                      _iconFor(n.eventType),
                                      color: n.isRead
                                          ? AppColors.textMuted
                                          : AppColors.blue,
                                      size: 19,
                                    ),
                            ),
                            const SizedBox(width: 12),
                            Expanded(
                              child: Column(
                                crossAxisAlignment: CrossAxisAlignment.start,
                                children: [
                                  Row(
                                    children: [
                                      Expanded(
                                        child: Text(
                                          n.title,
                                          style: TextStyle(
                                            fontWeight: n.isRead
                                                ? FontWeight.w600
                                                : FontWeight.w700,
                                            fontSize: 14,
                                          ),
                                        ),
                                      ),
                                      if (!n.isRead)
                                        Container(
                                          width: 7,
                                          height: 7,
                                          decoration: const BoxDecoration(
                                            color: AppColors.blue,
                                            shape: BoxShape.circle,
                                          ),
                                        ),
                                    ],
                                  ),
                                  const SizedBox(height: 3),
                                  Text(
                                    n.body,
                                    style: const TextStyle(
                                      color: AppColors.textSecondary,
                                      fontSize: 12.5,
                                    ),
                                  ),
                                  if (n.imageUrl != null &&
                                      n.imageUrl!.isNotEmpty) ...[
                                    const SizedBox(height: 8),
                                    ClipRRect(
                                      borderRadius: BorderRadius.circular(10),
                                      child: Image.network(
                                        n.imageUrl!,
                                        width: double.infinity,
                                        height: 135,
                                        fit: BoxFit.cover,
                                        errorBuilder: (_, _, _) =>
                                            const SizedBox.shrink(),
                                      ),
                                    ),
                                  ],
                                  const SizedBox(height: 4),
                                  Text(
                                    n.createdAt,
                                    style: AppTypography.tabular.copyWith(
                                      color: AppColors.textMuted,
                                      fontSize: 11,
                                    ),
                                  ),
                                ],
                              ),
                            ),
                          ],
                        ),
                      ),
                    );
                  }).toList(),
                ),
              ],
            ),
    );
  }

  IconData _iconFor(String type) {
    return switch (type) {
      'campaign_published' => Icons.campaign_rounded,
      'commission_credited' => Icons.account_balance_wallet_rounded,
      'verification_required' || 'otp_requested' => Icons.verified_user_rounded,
      'withdrawal_paid' || 'withdrawal_requested' => Icons.payments_rounded,
      _ => Icons.notifications_rounded,
    };
  }
}
