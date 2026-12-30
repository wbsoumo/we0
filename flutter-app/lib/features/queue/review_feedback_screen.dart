import 'package:flutter/material.dart';
import '../../core/theme/app_theme.dart';
import '../../core/utils/app_feedback.dart';
import '../../core/widgets/glass_card.dart';
import '../../data/models/application_record.dart';
import '../../state/agent_store.dart';

class ReviewFeedbackScreen extends StatefulWidget {
  final AgentStore store;
  final ApplicationRecord application;

  const ReviewFeedbackScreen({
    super.key,
    required this.store,
    required this.application,
  });

  @override
  State<ReviewFeedbackScreen> createState() => _ReviewFeedbackScreenState();
}

class _ReviewFeedbackScreenState extends State<ReviewFeedbackScreen> {
  int _overall = 5;
  int _behavior = 5;
  int _professionalism = 5;
  int _communication = 5;
  int _speed = 5;
  bool _submitting = false;
  late final TextEditingController _adminMsgCtrl;

  @override
  void initState() {
    super.initState();
    final existing = widget.application.myReview;
    if (existing != null) {
      _overall = existing.overallRating;
      _behavior = existing.qBehavior;
      _professionalism = existing.qProfessionalism;
      _communication = existing.qCommunication;
      _speed = existing.qSpeed;
    }
    _adminMsgCtrl = TextEditingController(
      text: existing?.adminMessage ?? '',
    );
  }

  @override
  void dispose() {
    _adminMsgCtrl.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (_submitting) return;
    setState(() => _submitting = true);
    AppHaptics.tap();
    try {
      final updated = await widget.store.submitApplicationReview(
        appId: widget.application.id,
        overallRating: _overall,
        qBehavior: _behavior,
        qProfessionalism: _professionalism,
        qCommunication: _communication,
        qSpeed: _speed,
        adminMessage: _adminMsgCtrl.text.trim(),
      );
      if (!mounted) return;
      AppHaptics.success();
      AppToast.show(context, 'Thank you! Your review has been saved.');
      Navigator.of(context).pop(updated);
    } catch (e) {
      if (!mounted) return;
      AppToast.show(context, e.toString(), isError: true);
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  Widget _starRow({
    required int value,
    required ValueChanged<int> onChanged,
    String keyPrefix = 'star',
  }) {
    return Row(
      mainAxisSize: MainAxisSize.min,
      children: [
        for (int i = 1; i <= 5; i++)
          InkWell(
            key: ValueKey('${keyPrefix}_$i'),
            borderRadius: BorderRadius.circular(10),
            onTap: _submitting
                ? null
                : () {
                    AppHaptics.tap();
                    onChanged(i);
                  },
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 4, vertical: 4),
              child: Icon(
                i <= value ? Icons.star_rounded : Icons.star_border_rounded,
                color: i <= value ? const Color(0xFFF59E0B) : AppColors.border,
                size: 30,
              ),
            ),
          ),
        const SizedBox(width: 6),
        Text(
          '$value/5',
          style: AppTypography.tabular.copyWith(
            fontWeight: FontWeight.w800,
            fontSize: 13.5,
            color: AppColors.textPrimary,
          ),
        ),
      ],
    );
  }

  Widget _questionCard({
    required String title,
    required String subtitle,
    required int value,
    required ValueChanged<int> onChanged,
    required String keyPrefix,
  }) {
    return GlassCard(
      padding: const EdgeInsets.all(14),
      radius: 16,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            title,
            style: const TextStyle(
              fontWeight: FontWeight.w700,
              fontSize: 14,
              color: AppColors.textPrimary,
            ),
          ),
          const SizedBox(height: 2),
          Text(
            subtitle,
            style: const TextStyle(fontSize: 12, color: AppColors.textMuted),
          ),
          const SizedBox(height: 8),
          _starRow(value: value, onChanged: onChanged, keyPrefix: keyPrefix),
        ],
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final app = widget.application;
    final hasExisting = app.myReview != null || app.hasMyReview;
    return Scaffold(
      appBar: AppBar(
        title: const Text('Session Review & Feedback'),
      ),
      body: SafeArea(
        child: ListView(
          padding: const EdgeInsets.fromLTRB(16, 12, 16, 28),
          children: [
            GlassCard(
              padding: const EdgeInsets.all(16),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    mainAxisAlignment: MainAxisAlignment.spaceBetween,
                    children: [
                      Expanded(
                        child: Text(
                          app.campaignTitle,
                          style: const TextStyle(
                            fontSize: 16,
                            fontWeight: FontWeight.w800,
                          ),
                        ),
                      ),
                      StatusBadge(status: app.status),
                    ],
                  ),
                  const SizedBox(height: 6),
                  Text(
                    'Lead: ${app.appUid} • Customer: ${app.customerName}',
                    style: const TextStyle(
                      fontSize: 12.5,
                      color: AppColors.textMuted,
                      fontWeight: FontWeight.w600,
                    ),
                  ),
                  if ((app.managerName ?? '').isNotEmpty) ...[
                    const SizedBox(height: 4),
                    Text(
                      'Assigned Agent / Manager: ${app.managerName}',
                      style: const TextStyle(
                        fontSize: 13,
                        color: AppColors.blue,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                  ],
                ],
              ),
            ),
            const SizedBox(height: 14),
            GlassCard(
              padding: const EdgeInsets.all(16),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  const Text(
                    'Overall Rating (1 to 5)',
                    style: TextStyle(
                      fontSize: 15.5,
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                  const SizedBox(height: 4),
                  const Text(
                    'Rate your overall experience with this session.',
                    style: TextStyle(fontSize: 12.5, color: AppColors.textMuted),
                  ),
                  const SizedBox(height: 10),
                  _starRow(
                    value: _overall,
                    onChanged: (v) => setState(() => _overall = v),
                    keyPrefix: 'overall',
                  ),
                ],
              ),
            ),
            const SizedBox(height: 14),
            const SectionHeader(title: 'Experience Survey'),
            const SizedBox(height: 8),
            _questionCard(
              title: '1. How was the behavior & politeness?',
              subtitle: 'Courteous tone, respect, and helpfulness',
              value: _behavior,
              onChanged: (v) => setState(() => _behavior = v),
              keyPrefix: 'q_behavior',
            ),
            const SizedBox(height: 10),
            _questionCard(
              title: '2. How professional was the handling?',
              subtitle: 'Accuracy, verification clarity, and guidance',
              value: _professionalism,
              onChanged: (v) => setState(() => _professionalism = v),
              keyPrefix: 'q_professionalism',
            ),
            const SizedBox(height: 10),
            _questionCard(
              title: '3. How clear was the communication?',
              subtitle: 'Easy instructions during chat and OTP requests',
              value: _communication,
              onChanged: (v) => setState(() => _communication = v),
              keyPrefix: 'q_communication',
            ),
            const SizedBox(height: 10),
            _questionCard(
              title: '4. How responsive & fast was the support?',
              subtitle: 'Response speed and smooth completion',
              value: _speed,
              onChanged: (v) => setState(() => _speed = v),
              keyPrefix: 'q_speed',
            ),
            const SizedBox(height: 14),
            GlassCard(
              padding: const EdgeInsets.all(14),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  const Text(
                    'Additional Message for Admin (Optional)',
                    style: TextStyle(fontWeight: FontWeight.w700, fontSize: 13.5),
                  ),
                  const SizedBox(height: 8),
                  TextFormField(
                    controller: _adminMsgCtrl,
                    maxLines: 3,
                    maxLength: 1500,
                    decoration: const InputDecoration(
                      hintText: 'Share any feedback or notes for the Admin team...',
                    ),
                  ),
                ],
              ),
            ),
            const SizedBox(height: 16),
            GradientButton(
              label: hasExisting ? 'Update Review' : 'Submit Review',
              icon: Icons.star_rounded,
              loading: _submitting,
              onPressed: _submit,
            ),
          ],
        ),
      ),
    );
  }
}
