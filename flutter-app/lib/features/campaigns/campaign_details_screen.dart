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

  Future<void> _openJoinQueueSheet(Campaign current) async {
    final pendingLeads = widget.store.draftApplications
        .where((a) => a.campaignId == current.id)
        .toList();

    final choice = await showModalBottomSheet<String>(
      context: context,
      backgroundColor: Colors.white,
      shape: const RoundedRectangleBorder(
        borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
      ),
      builder: (ctx) => SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(20, 16, 20, 22),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              const Text('Join Campaign Queue', style: TextStyle(fontSize: 18, fontWeight: FontWeight.w800)),
              const SizedBox(height: 6),
              Text(
                current.title,
                style: const TextStyle(color: AppColors.textMuted, fontSize: 13),
              ),
              const SizedBox(height: 16),
              GlassCard(
                onTap: () => Navigator.of(ctx).pop('existing'),
                child: Row(
                  children: [
                    Container(
                      width: 42,
                      height: 42,
                      decoration: BoxDecoration(
                        color: AppColors.blue.withValues(alpha: 0.12),
                        borderRadius: BorderRadius.circular(12),
                      ),
                      child: const Icon(Icons.playlist_add_check_rounded, color: AppColors.blue),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          const Text('Select Existing Pending Lead', style: TextStyle(fontWeight: FontWeight.w700, fontSize: 14.5)),
                          Text(
                            pendingLeads.isEmpty
                                ? 'No saved pending leads for this campaign'
                                : '${pendingLeads.length} pending lead(s) ready to join queue',
                            style: const TextStyle(color: AppColors.textMuted, fontSize: 12),
                          ),
                        ],
                      ),
                    ),
                    const Icon(Icons.chevron_right_rounded, color: AppColors.textMuted),
                  ],
                ),
              ),
              const SizedBox(height: 10),
              GlassCard(
                onTap: () => Navigator.of(ctx).pop('new'),
                child: Row(
                  children: [
                    Container(
                      width: 42,
                      height: 42,
                      decoration: BoxDecoration(
                        gradient: AppColors.primaryGradient,
                        borderRadius: BorderRadius.circular(12),
                      ),
                      child: const Icon(Icons.person_add_alt_1_rounded, color: Colors.white),
                    ),
                    const SizedBox(width: 12),
                    const Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text('Add New Lead', style: TextStyle(fontWeight: FontWeight.w700, fontSize: 14.5)),
                          Text(
                            'Fill campaign customer form & upload documents',
                            style: TextStyle(color: AppColors.textMuted, fontSize: 12),
                          ),
                        ],
                      ),
                    ),
                    const Icon(Icons.chevron_right_rounded, color: AppColors.textMuted),
                  ],
                ),
              ),
            ],
          ),
        ),
      ),
    );

    if (!mounted || choice == null) return;
    if (choice == 'new') {
      widget.onStartRegistration();
      return;
    }

    if (pendingLeads.isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('No existing pending leads for this campaign. Tap Add New Lead to create one.')),
      );
      return;
    }

    final pickedLead = await showModalBottomSheet<int>(
      context: context,
      isScrollControlled: true,
      backgroundColor: Colors.white,
      shape: const RoundedRectangleBorder(
        borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
      ),
      builder: (ctx) => SafeArea(
        child: ConstrainedBox(
          constraints: BoxConstraints(maxHeight: MediaQuery.of(ctx).size.height * 0.65),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const Padding(
                padding: EdgeInsets.fromLTRB(20, 16, 20, 8),
                child: Align(
                  alignment: Alignment.centerLeft,
                  child: Text('Select Pending Lead to Join Queue', style: TextStyle(fontSize: 17, fontWeight: FontWeight.w800)),
                ),
              ),
              Flexible(
                child: ListView.separated(
                  shrinkWrap: true,
                  padding: const EdgeInsets.fromLTRB(16, 4, 16, 20),
                  itemCount: pendingLeads.length,
                  separatorBuilder: (_, _) => const SizedBox(height: 8),
                  itemBuilder: (_, i) {
                    final d = pendingLeads[i];
                    return GlassCard(
                      onTap: () => Navigator.of(ctx).pop(d.id),
                      child: Row(
                        children: [
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(d.customerName, style: const TextStyle(fontWeight: FontWeight.w800)),
                                Text('${d.appUid} • ${d.customerMobile}', style: const TextStyle(fontSize: 12, color: AppColors.textMuted)),
                              ],
                            ),
                          ),
                          const StatusBadge(status: 'Queued'),
                        ],
                      ),
                    );
                  },
                ),
              ),
            ],
          ),
        ),
      ),
    );

    if (pickedLead != null && mounted) {
      try {
        final launched = await widget.store.launchDraftApplication(pickedLead);
        if (!mounted) return;
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text('${launched.appUid} joined ${current.title} queue!')),
        );
      } catch (e) {
        if (mounted) {
          ScaffoldMessenger.of(context).showSnackBar(
            SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
          );
        }
      }
    }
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
              label: campaign.isLive ? 'Join Queue' : 'Prepare Draft Lead (Save for Later)',
              icon: campaign.isLive ? Icons.group_add_rounded : Icons.bookmark_add_outlined,
              onPressed: campaign.isLive ? () => _openJoinQueueSheet(campaign) : widget.onStartRegistration,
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
