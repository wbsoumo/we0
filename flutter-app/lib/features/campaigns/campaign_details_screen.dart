import 'package:flutter/material.dart';
import '../../core/theme/app_theme.dart';
import '../../core/widgets/glass_card.dart';
import '../../data/models/campaign.dart';

class CampaignDetailsScreen extends StatelessWidget {
  final Campaign campaign;
  final VoidCallback onStartRegistration;

  const CampaignDetailsScreen({
    super.key,
    required this.campaign,
    required this.onStartRegistration,
  });

  @override
  Widget build(BuildContext context) {
    return GlassScaffold(
      appBar: AppBar(title: const Text('Campaign Details')),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          GlassCard(
            gradient: AppColors.fintechGradient,
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Row(
                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                  children: [
                    Container(
                      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                      decoration: BoxDecoration(color: Colors.white.withValues(alpha: 0.2), borderRadius: BorderRadius.circular(999)),
                      child: Text(campaign.category, style: const TextStyle(color: Colors.white, fontSize: 12, fontWeight: FontWeight.w600)),
                    ),
                    StatusBadge(status: campaign.status),
                  ],
                ),
                const SizedBox(height: 12),
                Text(campaign.title, style: const TextStyle(color: Colors.white, fontSize: 21, fontWeight: FontWeight.w800)),
                const SizedBox(height: 8),
                Text(
                  'Payout: ${campaign.commissionAmount.toStringAsFixed(2)}',
                  style: const TextStyle(color: Colors.white, fontSize: 17, fontWeight: FontWeight.w700),
                ),
              ],
            ),
          ),
          const SizedBox(height: 14),
          if (campaign.description.isNotEmpty)
            GlassCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  const Text('Overview', style: TextStyle(fontWeight: FontWeight.w700, fontSize: 15)),
                  const SizedBox(height: 6),
                  Text(campaign.description, style: const TextStyle(color: AppColors.textMuted, height: 1.45)),
                ],
              ),
            ),
          const SizedBox(height: 14),
          GlassCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Text('Requirements', style: TextStyle(fontWeight: FontWeight.w700, fontSize: 15)),
                const SizedBox(height: 10),
                Wrap(
                  spacing: 8,
                  runSpacing: 8,
                  children: [
                    _TagChip('Mobile Check: ${campaign.duplicateMobileScope}'),
                    _TagChip(campaign.providerOtpEnabled ? 'Provider OTP Enabled' : 'Standard Review'),
                    _TagChip('${campaign.fields.length} Dynamic Fields'),
                  ],
                ),
                const Divider(height: 22),
                ...campaign.fields.map(
                  (f) => Padding(
                    padding: const EdgeInsets.symmetric(vertical: 5),
                    child: Row(
                      children: [
                        Icon(
                          f.fieldType == CampaignFieldType.file ? Icons.upload_file_rounded : Icons.check_circle_outline_rounded,
                          size: 18,
                          color: AppColors.blue,
                        ),
                        const SizedBox(width: 8),
                        Expanded(child: Text(f.label, style: const TextStyle(fontWeight: FontWeight.w500))),
                        Text(f.isRequired ? 'Required' : 'Optional', style: TextStyle(fontSize: 12, color: f.isRequired ? AppColors.rose : AppColors.textMuted)),
                      ],
                    ),
                  ),
                ),
              ],
            ),
          ),
          const SizedBox(height: 20),
          GradientButton(
            label: 'Register Customer',
            icon: Icons.app_registration_rounded,
            onPressed: onStartRegistration,
          ),
        ],
      ),
    );
  }
}

class _TagChip extends StatelessWidget {
  final String text;
  const _TagChip(this.text);

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
      decoration: BoxDecoration(
        color: AppColors.blue.withValues(alpha: 0.08),
        borderRadius: BorderRadius.circular(10),
      ),
      child: Text(text, style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600, color: AppColors.blue)),
    );
  }
}
