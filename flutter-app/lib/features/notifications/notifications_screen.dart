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
  String _filter = 'all'; // 'all' | 'unread' | 'live' | 'payouts' | 'campaigns'

  @override
  Widget build(BuildContext context) {
    final notifs = widget.store.notifications;
    final filtered = notifs.where((n) {
      return switch (_filter) {
        'unread' => !n.isRead,
        'live' => const {
          'processing_started',
          'otp_requested',
          'otp_wrong',
          'otp_verified',
          'documents_required',
          'application_assigned',
          'application_reverify',
        }.contains(n.eventType),
        'payouts' => const {
          'commission_credited',
          'withdrawal_paid',
          'withdrawal_approved',
          'withdrawal_updated',
          'withdrawal_rejected',
          'application_approved',
          'application_verified',
        }.contains(n.eventType),
        'campaigns' => const {
          'campaign_published',
          'campaign_access_approved',
          'admin_broadcast',
        }.contains(n.eventType),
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
                      ('live', 'Live & OTP'),
                      ('payouts', 'Money'),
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
                  final style = _styleFor(n.eventType);
                  final accent = style.$1;
                  final badgeLabel = style.$2;
                  final isHighlighted =
                      !n.isRead && style.$3; // highlight happy money & live desk items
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
                    child: Container(
                      decoration: BoxDecoration(
                        color: isHighlighted
                            ? accent.withValues(alpha: 0.055)
                            : Colors.transparent,
                        border: Border(
                          left: BorderSide(
                            color: n.isRead
                                ? Colors.transparent
                                : accent,
                            width: n.isRead ? 0 : 3.5,
                          ),
                        ),
                      ),
                      padding: const EdgeInsets.all(14),
                      child: Row(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Container(
                            width: 40,
                            height: 40,
                            decoration: BoxDecoration(
                              color:
                                  (n.isRead ? AppColors.textMuted : accent)
                                      .withValues(alpha: 0.13),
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
                                          : accent,
                                      size: 19,
                                    ),
                                  )
                                : Icon(
                                    _iconFor(n.eventType),
                                    color: n.isRead
                                        ? AppColors.textMuted
                                        : accent,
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
                                    Container(
                                      padding: const EdgeInsets.symmetric(
                                        horizontal: 7,
                                        vertical: 2,
                                      ),
                                      margin: const EdgeInsets.only(right: 6),
                                      decoration: BoxDecoration(
                                        color: accent.withValues(
                                          alpha: n.isRead ? 0.08 : 0.14,
                                        ),
                                        borderRadius: BorderRadius.circular(
                                          999,
                                        ),
                                      ),
                                      child: Text(
                                        badgeLabel,
                                        style: TextStyle(
                                          fontSize: 9.5,
                                          fontWeight: FontWeight.w800,
                                          color: n.isRead
                                              ? AppColors.textSecondary
                                              : accent,
                                          letterSpacing: 0.3,
                                        ),
                                      ),
                                    ),
                                    Expanded(
                                      child: Text(
                                        n.title,
                                        maxLines: 1,
                                        overflow: TextOverflow.ellipsis,
                                        style: TextStyle(
                                          fontWeight: n.isRead
                                              ? FontWeight.w600
                                              : FontWeight.w700,
                                          fontSize: 13.5,
                                        ),
                                      ),
                                    ),
                                    if (!n.isRead)
                                      Container(
                                        width: 7,
                                        height: 7,
                                        margin: const EdgeInsets.only(left: 6),
                                        decoration: BoxDecoration(
                                          color: accent,
                                          shape: BoxShape.circle,
                                        ),
                                      ),
                                  ],
                                ),
                                const SizedBox(height: 4),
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

  (Color, String, bool) _styleFor(String type) {
    return switch (type) {
      'commission_credited' => (AppColors.emerald, 'MONEY +', true),
      'withdrawal_paid' || 'withdrawal_approved' || 'withdrawal_updated' => (
        AppColors.emerald,
        'PAYOUT',
        true,
      ),
      'application_approved' => (AppColors.emerald, 'APPROVED', true),
      'application_verified' => (AppColors.blue, 'VERIFIED', false),
      'processing_started' => (AppColors.emerald, 'LIVE DESK', true),
      'otp_requested' || 'otp_wrong' => (AppColors.amber, 'OTP', true),
      'otp_verified' => (AppColors.emerald, 'OTP OK', false),
      'documents_required' => (AppColors.rose, 'FIX DOCS', true),
      'documents_resubmitted' => (AppColors.blue, 'DOCS SENT', false),
      'application_assigned' || 'application_reverify' => (
        AppColors.blue,
        type == 'application_reverify' ? 'RE-VERIFY' : 'MATCHED',
        false,
      ),
      'campaign_published' || 'campaign_access_approved' => (
        const Color(0xFF6366F1),
        'LIVE OFFER',
        true,
      ),
      'application_chat' => (AppColors.blue, 'CHAT', false),
      'application_rejected' || 'withdrawal_rejected' => (
        AppColors.rose,
        'UPDATE',
        false,
      ),
      _ => (AppColors.blue, 'UPDATE', false),
    };
  }

  IconData _iconFor(String type) {
    return switch (type) {
      'campaign_published' || 'campaign_access_approved' =>
        Icons.campaign_rounded,
      'commission_credited' || 'application_approved' =>
        Icons.celebration_rounded,
      'withdrawal_paid' || 'withdrawal_approved' || 'withdrawal_updated' =>
        Icons.payments_rounded,
      'processing_started' => Icons.support_agent_rounded,
      'otp_requested' || 'otp_wrong' || 'otp_verified' => Icons.pin_rounded,
      'documents_required' || 'documents_resubmitted' =>
        Icons.upload_file_rounded,
      'application_chat' => Icons.chat_bubble_rounded,
      _ => Icons.notifications_rounded,
    };
  }
}
