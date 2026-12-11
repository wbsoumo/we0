import 'package:flutter/material.dart';
import '../../core/theme/app_theme.dart';
import '../../core/widgets/glass_card.dart';
import '../../data/models/application_record.dart';
import '../../state/agent_store.dart';
import 'application_chat_screen.dart';
import 'application_history_screen.dart';
import 'provider_otp_dialog.dart';

class LiveQueueScreen extends StatelessWidget {
  final AgentStore store;
  final VoidCallback onOpenHistory;

  const LiveQueueScreen({
    super.key,
    required this.store,
    required this.onOpenHistory,
  });

  @override
  Widget build(BuildContext context) {
    final active = store.queuedAndActiveApplications;

    return RefreshIndicator(
      onRefresh: () => store.refreshAll(),
      child: ListView(
        padding: const EdgeInsets.fromLTRB(16, 8, 16, 24),
        children: [
          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: [
              const Text('Live Queue', style: TextStyle(fontSize: 22, fontWeight: FontWeight.w800)),
              Row(
                children: [
                  Container(
                    padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
                    decoration: BoxDecoration(
                      color: AppColors.emerald.withValues(alpha: 0.12),
                      borderRadius: BorderRadius.circular(999),
                    ),
                    child: const Row(
                      children: [
                        Icon(Icons.circle, size: 8, color: AppColors.emerald),
                        SizedBox(width: 5),
                        Text('Live', style: TextStyle(fontSize: 11.5, fontWeight: FontWeight.w700, color: AppColors.emerald)),
                      ],
                    ),
                  ),
                  const SizedBox(width: 8),
                  TextButton(onPressed: onOpenHistory, child: const Text('History')),
                ],
              ),
            ],
          ),
          const SizedBox(height: 12),
          if (active.isEmpty)
            const GlassCard(
              child: EmptyStateView(
                icon: Icons.layers_clear_rounded,
                title: 'No active applications in queue',
              ),
            )
          else
            ...active.map(
              (app) => Padding(
                padding: const EdgeInsets.only(bottom: 12),
                child: _QueueCard(
                  app: app,
                  onTap: () => Navigator.of(context).push(
                    MaterialPageRoute(
                      builder: (_) => ApplicationChatScreen(store: store, application: app),
                    ),
                  ),
                  onOpenDetail: () => Navigator.of(context).push(
                    MaterialPageRoute(
                      builder: (_) => ApplicationDetailScreen(store: store, application: app),
                    ),
                  ),
                  onVerifyOtp: () async {
                    final res = await showDialog<ApplicationRecord>(
                      context: context,
                      builder: (_) => ProviderOtpDialog(store: store, application: app),
                    );
                    if (res != null && context.mounted) {
                      ScaffoldMessenger.of(context).showSnackBar(
                        SnackBar(content: Text('${res.appUid}: ${res.status}')),
                      );
                    }
                  },
                ),
              ),
            ),
        ],
      ),
    );
  }
}

class _QueueCard extends StatelessWidget {
  final ApplicationRecord app;
  final VoidCallback onTap;
  final VoidCallback onOpenDetail;
  final VoidCallback onVerifyOtp;

  const _QueueCard({
    required this.app,
    required this.onTap,
    required this.onOpenDetail,
    required this.onVerifyOtp,
  });

  static const _steps = ['Queued', 'Assigned', 'Processing', 'Verification', 'Approved'];

  int _stepIndex(String status) {
    return switch (status) {
      'Submitted' || 'Queued' => 0,
      'Assigned' => 1,
      'Processing' => 2,
      'Verification Pending' || 'Verification Successful' || 'Verification Failed' || 'In Review' => 3,
      'Completed' || 'Approved' => 4,
      _ => 0,
    };
  }

  @override
  Widget build(BuildContext context) {
    final activeStep = _stepIndex(app.status);
    return GlassCard(
      onTap: onTap,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: [
              Row(
                children: [
                  if (app.queuePosition != null)
                    Container(
                      margin: const EdgeInsets.only(right: 8),
                      padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 4),
                      decoration: BoxDecoration(
                        gradient: AppColors.primaryGradient,
                        borderRadius: BorderRadius.circular(10),
                      ),
                      child: Text('#${app.queuePosition}', style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w800, fontSize: 12)),
                    ),
                  Text(app.appUid, style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 15)),
                  if (app.priority > 1) ...[
                    const SizedBox(width: 6),
                    Container(
                      padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 2),
                      decoration: BoxDecoration(
                        color: AppColors.violet.withValues(alpha: 0.12),
                        borderRadius: BorderRadius.circular(8),
                      ),
                      child: Text(
                        'P${app.priority}',
                        style: const TextStyle(color: AppColors.violet, fontSize: 11, fontWeight: FontWeight.w700),
                      ),
                    ),
                  ],
                ],
              ),
              StatusBadge(status: app.status),
            ],
          ),
          const SizedBox(height: 8),
          Text(app.campaignTitle, style: const TextStyle(fontWeight: FontWeight.w600)),
          Text('${app.customerName} • ${app.customerMobile}', style: const TextStyle(color: AppColors.textMuted, fontSize: 12.5)),
          if (app.managerName != null) ...[
            const SizedBox(height: 4),
            Text('Manager: ${app.managerName}', style: const TextStyle(color: AppColors.blue, fontSize: 12, fontWeight: FontWeight.w600)),
          ],
          const SizedBox(height: 12),
          Row(
            children: List.generate(_steps.length, (i) {
              final reached = i <= activeStep;
              return Expanded(
                child: Column(
                  children: [
                    Container(
                      height: 5,
                      margin: const EdgeInsets.symmetric(horizontal: 2),
                      decoration: BoxDecoration(
                        color: reached ? AppColors.blue : AppColors.border,
                        borderRadius: BorderRadius.circular(999),
                      ),
                    ),
                    const SizedBox(height: 4),
                    Text(
                      _steps[i],
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: TextStyle(fontSize: 9.5, fontWeight: reached ? FontWeight.w700 : FontWeight.w500, color: reached ? AppColors.blue : AppColors.textMuted),
                    ),
                  ],
                ),
              );
            }),
          ),
          if (app.status == 'Verification Pending' && app.providerOtpEnabled) ...[
            const SizedBox(height: 12),
            GradientButton(
              label: 'Verify Provider OTP',
              icon: Icons.verified_user_rounded,
              onPressed: onVerifyOtp,
            ),
          ],
          const SizedBox(height: 10),
          Row(
            children: [
              Expanded(
                child: OutlinedButton.icon(
                  onPressed: onTap,
                  icon: const Icon(Icons.chat_bubble_outline_rounded, size: 17),
                  label: const Text('Open Chat'),
                ),
              ),
              const SizedBox(width: 8),
              OutlinedButton(
                onPressed: onOpenDetail,
                child: const Text('Details'),
              ),
            ],
          ),
        ],
      ),
    );
  }
}
