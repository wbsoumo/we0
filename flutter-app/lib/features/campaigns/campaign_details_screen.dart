import 'package:flutter/material.dart';
import '../../core/theme/app_theme.dart';
import '../../core/widgets/glass_card.dart';
import '../../data/models/campaign.dart';
import '../../state/agent_store.dart';

class CampaignDetailsScreen extends StatefulWidget {
  final AgentStore store;
  final Campaign campaign;
  final VoidCallback onStartRegistration;

  const CampaignDetailsScreen({
    super.key,
    required this.store,
    required this.campaign,
    required this.onStartRegistration,
  });

  @override
  State<CampaignDetailsScreen> createState() => _CampaignDetailsScreenState();
}

class _CampaignDetailsScreenState extends State<CampaignDetailsScreen> {
  final _noteCtrl = TextEditingController();
  bool _applying = false;
  String? _statusMsg;

  @override
  void dispose() {
    _noteCtrl.dispose();
    super.dispose();
  }

  Future<void> _applyToJoin(Campaign current) async {
    setState(() {
      _applying = true;
      _statusMsg = null;
    });
    try {
      await widget.store.applyForCampaign(current.id, note: _noteCtrl.text.trim());
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('Application submitted to Admin for campaign access.')),
        );
      }
    } catch (e) {
      if (mounted) {
        setState(() => _statusMsg = e.toString().replaceFirst('Exception: ', ''));
      }
    } finally {
      if (mounted) setState(() => _applying = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final campaign = widget.store.campaigns.firstWhere(
      (c) => c.id == widget.campaign.id,
      orElse: () => widget.campaign,
    );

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
                    StatusBadge(status: campaign.visibility),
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
          if (campaign.canSubmitLeads)
            GradientButton(
              label: campaign.isLive ? 'Register Customer' : 'Prepare Draft Lead (Save for Later)',
              icon: campaign.isLive ? Icons.app_registration_rounded : Icons.bookmark_add_outlined,
              onPressed: widget.onStartRegistration,
            )
          else if (campaign.agentAccessStatus == 'pending')
            GlassCard(
              child: Row(
                children: [
                  const Icon(Icons.hourglass_top_rounded, color: Colors.amber),
                  const SizedBox(width: 10),
                  const Expanded(
                    child: Text(
                      'Access Request Pending Admin Approval',
                      style: TextStyle(fontWeight: FontWeight.w700),
                    ),
                  ),
                  StatusBadge(status: 'pending'),
                ],
              ),
            )
          else
            GlassCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  if (campaign.agentAccessStatus == 'rejected')
                    const Padding(
                      padding: EdgeInsets.only(bottom: 10),
                      child: Text(
                        'Previous request was declined. You may re-apply below.',
                        style: TextStyle(color: AppColors.rose, fontWeight: FontWeight.w600, fontSize: 12.5),
                      ),
                    ),
                  TextField(
                    controller: _noteCtrl,
                    decoration: const InputDecoration(
                      labelText: 'Application Note for Admin (optional)',
                      hintText: 'Region, experience, or remarks',
                    ),
                  ),
                  if (_statusMsg != null) ...[
                    const SizedBox(height: 8),
                    Text(_statusMsg!, style: const TextStyle(color: AppColors.rose, fontWeight: FontWeight.w600)),
                  ],
                  const SizedBox(height: 12),
                  GradientButton(
                    label: 'Apply to Join Campaign',
                    icon: Icons.verified_outlined,
                    loading: _applying,
                    onPressed: () => _applyToJoin(campaign),
                  ),
                ],
              ),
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
