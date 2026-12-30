import 'package:flutter/material.dart';
import '../../core/theme/app_theme.dart';
import '../../core/utils/app_feedback.dart';
import '../../core/widgets/glass_card.dart';
import '../../data/models/app_notification.dart';
import '../../state/agent_store.dart';

class NotificationsScreen extends StatefulWidget {
  final AgentStore store;
  const NotificationsScreen({super.key, required this.store});

  @override
  State<NotificationsScreen> createState() => _NotificationsScreenState();
}

class _NotificationsScreenState extends State<NotificationsScreen> {
  String _filter = 'all'; // 'all' | 'unread' | 'payouts' | 'campaigns'

  @override
  Widget build(BuildContext context) {
    final notifs = widget.store.notifications;
    final filtered = notifs.where((n) {
      return switch (_filter) {
        'unread' => !n.isRead,
        'payouts' =>
          n.eventType == 'commission_credited' ||
              n.eventType == 'withdrawal_updated' ||
              n.eventType == 'application_approved',
        'campaigns' =>
          n.eventType == 'campaign_published' ||
              n.eventType == 'campaign_access_approved' ||
              n.eventType == 'admin_broadcast',
        _ => true,
      };
    }).toList();

    return GlassScaffold(
      appBar: AppBar(
        title: const Text('Notifications'),
        actions: [
          if (notifs.isNotEmpty)
            TextButton(
              onPressed: () {
                AppHaptics.tap();
                widget.store.markAllNotificationsRead();
              },
              child: const Text('Mark All Read'),
            ),
        ],
      ),
      body: RefreshIndicator(
        onRefresh: () => widget.store.refreshAll(),
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            if (notifs.isNotEmpty) ...[
              SingleChildScrollView(
                scrollDirection: Axis.horizontal,
                child: Row(
                  children: [
                    for (final entry in const [
                      ('all', 'All'),
                      ('unread', 'Unread'),
                      ('payouts', 'Payouts'),
                      ('campaigns', 'Campaigns'),
                    ])
                      Padding(
                        padding: const EdgeInsets.only(right: 8),
                        child: ChoiceChip(
                          label: Text(entry.$2),
                          selected: _filter == entry.$1,
                          onSelected: (_) {
                            AppHaptics.tap();
                            setState(() => _filter = entry.$1);
                          },
                        ),
                      ),
                  ],
                ),
              ),
              const SizedBox(height: 12),
            ],
            if (filtered.isEmpty)
              const Padding(
                padding: EdgeInsets.only(top: 40),
                child: EmptyStateView(
                  icon: Icons.notifications_off_rounded,
                  title: 'No matching notifications',
                ),
              )
            else
              SectionListGroup(
                children: filtered.map((n) {
                  return InkWell(
                    onTap: () {
                      AppHaptics.tap();
                      if (!n.isRead) {
                        widget.store.markNotificationRead(n.id);
                      }
                      if (n.deepLink != null && n.deepLink!.isNotEmpty) {
                        widget.store.dispatchDeepLink(n.deepLink!);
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
                                    fontSize: 13,
                                  ),
                                ),
                                if (n.imageUrl != null &&
                                    n.imageUrl!.isNotEmpty) ...[
                                  const SizedBox(height: 8),
                                  GestureDetector(
                                    onTap: () => _openBannerPreview(context, n),
                                    child: ClipRRect(
                                      borderRadius: BorderRadius.circular(10),
                                      child: Image.network(
                                        n.imageUrl!,
                                        width: double.infinity,
                                        height: 120,
                                        fit: BoxFit.cover,
                                        errorBuilder: (_, _, _) =>
                                            const SizedBox.shrink(),
                                      ),
                                    ),
                                  ),
                                ],
                                const SizedBox(height: 4),
                                Text(
                                  n.createdAt,
                                  style: AppTypography.tabular.copyWith(
                                    fontSize: 11,
                                    color: AppColors.textMuted,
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
      ),
    );
  }

  void _openBannerPreview(BuildContext context, AppNotification n) {
    if (n.imageUrl == null || n.imageUrl!.isEmpty) return;
    showDialog<void>(
      context: context,
      builder: (dCtx) => Dialog(
        insetPadding: const EdgeInsets.all(16),
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Row(
                children: [
                  Expanded(
                    child: Text(
                      n.title,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: const TextStyle(fontWeight: FontWeight.w700),
                    ),
                  ),
                  IconButton(
                    icon: const Icon(Icons.close_rounded),
                    onPressed: () => Navigator.of(dCtx).pop(),
                  ),
                ],
              ),
              ConstrainedBox(
                constraints: const BoxConstraints(maxHeight: 380),
                child: InteractiveViewer(
                  child: Image.network(n.imageUrl!, fit: BoxFit.contain),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }

  IconData _iconFor(String type) {
    return switch (type) {
      'campaign_published' || 'campaign_access_approved' =>
        Icons.campaign_rounded,
      'application_approved' || 'commission_credited' =>
        Icons.monetization_on_rounded,
      'withdrawal_updated' => Icons.payments_rounded,
      'otp_requested' || 'otp_wrong' || 'otp_verified' => Icons.pin_rounded,
      'documents_required' || 'documents_resubmitted' =>
        Icons.upload_file_rounded,
      _ => Icons.notifications_rounded,
    };
  }
}
