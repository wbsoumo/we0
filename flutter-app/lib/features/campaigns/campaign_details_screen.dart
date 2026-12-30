import 'package:flutter/material.dart';
import '../../core/theme/app_theme.dart';
import '../../core/utils/app_feedback.dart';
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
  bool _launching = false;
  String? _statusMsg;

  @override
  void dispose() {
    _noteCtrl.dispose();
    super.dispose();
  }

  Future<void> _openJoinQueueSheet(Campaign current) async {
    if (_launching) return;
    final pendingLeads = widget.store.draftApplications
        .where((a) => a.campaignId == current.id)
        .toList();

    bool showPendingList = false;
    final res = await showModalBottomSheet<({String action, int? leadId})>(
      context: context,
      isScrollControlled: true,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setSheetState) => SafeArea(
          child: ConstrainedBox(
            constraints: BoxConstraints(
              maxHeight: MediaQuery.of(ctx).size.height * 0.68,
            ),
            child: Padding(
              padding: const EdgeInsets.fromLTRB(20, 14, 20, 22),
              child: Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Center(
                    child: Container(
                      width: 36,
                      height: 4,
                      margin: const EdgeInsets.only(bottom: 14),
                      decoration: BoxDecoration(
                        color: AppColors.border,
                        borderRadius: BorderRadius.circular(999),
                      ),
                    ),
                  ),
                  Row(
                    children: [
                      if (showPendingList)
                        IconButton(
                          padding: EdgeInsets.zero,
                          constraints: const BoxConstraints(),
                          icon: const Icon(Icons.arrow_back_rounded, size: 22),
                          onPressed: () =>
                              setSheetState(() => showPendingList = false),
                        ),
                      if (showPendingList) const SizedBox(width: 8),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              showPendingList
                                  ? 'Select Pending Lead to Join Queue'
                                  : 'Join Campaign Queue',
                              style: const TextStyle(
                                fontSize: 17.5,
                                fontWeight: FontWeight.w800,
                              ),
                            ),
                            const SizedBox(height: 2),
                            Text(
                              current.title,
                              style: const TextStyle(
                                color: AppColors.textMuted,
                                fontSize: 13,
                              ),
                            ),
                          ],
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 16),
                  if (!showPendingList)
                    SectionListGroup(
                      children: [
                        ListTile(
                          onTap: () {
                            AppHaptics.tap();
                            if (pendingLeads.isEmpty) {
                              Navigator.of(
                                ctx,
                              ).pop((action: 'empty_existing', leadId: null));
                            } else {
                              setSheetState(() => showPendingList = true);
                            }
                          },
                          leading: Container(
                            width: 40,
                            height: 40,
                            decoration: BoxDecoration(
                              color: AppColors.surfaceSubtle,
                              borderRadius: BorderRadius.circular(10),
                            ),
                            child: const Icon(
                              Icons.playlist_add_check_rounded,
                              color: AppColors.blue,
                            ),
                          ),
                          title: const Text(
                            'Select Existing Pending Lead',
                            style: TextStyle(
                              fontWeight: FontWeight.w700,
                              fontSize: 14.5,
                            ),
                          ),
                          subtitle: Text(
                            pendingLeads.isEmpty
                                ? 'No saved pending leads for this campaign'
                                : '${pendingLeads.length} pending lead(s) ready',
                            style: const TextStyle(
                              fontSize: 12,
                              color: AppColors.textMuted,
                            ),
                          ),
                          trailing: const Icon(
                            Icons.chevron_right_rounded,
                            color: AppColors.textMuted,
                          ),
                        ),
                        ListTile(
                          onTap: () {
                            AppHaptics.tap();
                            Navigator.of(ctx).pop((action: 'new', leadId: null));
                          },
                          leading: Container(
                            width: 40,
                            height: 40,
                            decoration: BoxDecoration(
                              gradient: AppColors.primaryGradient,
                              borderRadius: BorderRadius.circular(10),
                            ),
                            child: const Icon(
                              Icons.person_add_alt_1_rounded,
                              color: Colors.white,
                            ),
                          ),
                          title: const Text(
                            'Add New Lead',
                            style: TextStyle(
                              fontWeight: FontWeight.w700,
                              fontSize: 14.5,
                            ),
                          ),
                          subtitle: const Text(
                            'Fill customer form & upload documents',
                            style: TextStyle(
                              fontSize: 12,
                              color: AppColors.textMuted,
                            ),
                          ),
                          trailing: const Icon(
                            Icons.chevron_right_rounded,
                            color: AppColors.textMuted,
                          ),
                        ),
                      ],
                    )
                  else
                    Flexible(
                      child: ListView.separated(
                        shrinkWrap: true,
                        itemCount: pendingLeads.length,
                        separatorBuilder: (_, _) => const SizedBox(height: 8),
                        itemBuilder: (_, i) {
                          final d = pendingLeads[i];
                          return GlassCard(
                            onTap: () => Navigator.of(
                              ctx,
                            ).pop((action: 'existing', leadId: d.id)),
                            child: Row(
                              children: [
                                Expanded(
                                  child: Column(
                                    crossAxisAlignment:
                                        CrossAxisAlignment.start,
                                    children: [
                                      Text(
                                        d.customerName,
                                        style: const TextStyle(
                                          fontWeight: FontWeight.w700,
                                        ),
                                      ),
                                      Text(
                                        '${d.appUid} • ${d.customerMobile}',
                                        style: const TextStyle(
                                          fontSize: 12,
                                          color: AppColors.textMuted,
                                        ),
                                      ),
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
        ),
      ),
    );

    if (!mounted || res == null) return;
    if (res.action == 'new') {
      widget.onStartRegistration();
      return;
    }

    if (res.action == 'empty_existing') {
      AppToast.show(
        context,
        'No existing pending leads. Tap Add New Lead to create one.',
      );
      return;
    }

    final pickedLead = res.leadId;
    if (pickedLead != null && mounted) {
      setState(() => _launching = true);
      try {
        final launched = await widget.store.launchDraftApplication(pickedLead);
        if (!mounted) return;
        AppToast.show(
          context,
          '${launched.appUid} joined ${current.title} queue!',
          isSuccess: true,
        );
      } catch (e) {
        if (mounted) {
          AppToast.show(
            context,
            e.toString().replaceFirst('Exception: ', ''),
            isError: true,
          );
        }
      } finally {
        if (mounted) setState(() => _launching = false);
      }
    }
  }

  Future<void> _applyToJoin(Campaign current) async {
    if (_applying) return;
    setState(() {
      _applying = true;
      _statusMsg = null;
    });
    try {
      await widget.store.applyForCampaign(
        current.id,
        note: _noteCtrl.text.trim(),
      );
      if (mounted) {
        AppToast.show(
          context,
          'Offer request submitted to Admin.',
          isSuccess: true,
        );
      }
    } catch (e) {
      AppHaptics.error();
      if (mounted) {
        setState(
          () => _statusMsg = e.toString().replaceFirst('Exception: ', ''),
        );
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
                      padding: const EdgeInsets.symmetric(
                        horizontal: 10,
                        vertical: 3,
                      ),
                      decoration: BoxDecoration(
                        color: Colors.white.withValues(alpha: 0.18),
                        borderRadius: BorderRadius.circular(999),
                      ),
                      child: Text(
                        campaign.brandingBadge.isNotEmpty
                            ? '${campaign.category} • ${campaign.brandingBadge}'
                            : campaign.category,
                        style: const TextStyle(
                          color: Colors.white,
                          fontSize: 12,
                          fontWeight: FontWeight.w600,
                        ),
                      ),
                    ),
                    StatusBadge(status: campaign.visibility),
                  ],
                ),
                const SizedBox(height: 12),
                Text(
                  campaign.title,
                  style: const TextStyle(
                    color: Colors.white,
                    fontSize: 20,
                    fontWeight: FontWeight.w800,
                  ),
                ),
                if (campaign.brandingSubtitle.isNotEmpty) ...[
                  const SizedBox(height: 4),
                  Text(
                    campaign.brandingSubtitle,
                    style: TextStyle(
                      color: Colors.white.withValues(alpha: 0.85),
                      fontSize: 12.5,
                    ),
                  ),
                ],
                const SizedBox(height: 6),
                Text(
                  'Payout: ${campaign.commissionAmount.toStringAsFixed(2)}',
                  style: AppTypography.tabular.copyWith(
                    color: Colors.white,
                    fontSize: 16.5,
                    fontWeight: FontWeight.w700,
                  ),
                ),
              ],
            ),
          ),
          const SizedBox(height: 14),
          if (campaign.description.isNotEmpty) ...[
            GlassCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  const Text(
                    'Overview',
                    style: TextStyle(fontWeight: FontWeight.w700, fontSize: 15),
                  ),
                  const SizedBox(height: 6),
                  Text(
                    campaign.description,
                    style: const TextStyle(
                      color: AppColors.textSecondary,
                      height: 1.45,
                    ),
                  ),
                ],
              ),
            ),
            const SizedBox(height: 14),
          ],
          GlassCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Text(
                  'Requirements',
                  style: TextStyle(fontWeight: FontWeight.w700, fontSize: 15),
                ),
                const SizedBox(height: 10),
                Wrap(
                  spacing: 8,
                  runSpacing: 8,
                  children: [
                    _TagChip('Mobile: ${campaign.duplicateMobileScope}'),
                    _TagChip(
                      campaign.providerOtpEnabled
                          ? 'Provider OTP'
                          : 'Standard Review',
                    ),
                    _TagChip(
                      campaign.allowsDirectCredit
                          ? 'Verify / Credit'
                          : 'Verify Only',
                    ),
                    _TagChip('${campaign.fields.length} Fields'),
                  ],
                ),
                const Divider(height: 22),
                ...campaign.fields.map(
                  (f) => Padding(
                    padding: const EdgeInsets.symmetric(vertical: 5),
                    child: Row(
                      children: [
                        Icon(
                          f.fieldType == CampaignFieldType.file
                              ? Icons.upload_file_rounded
                              : Icons.check_circle_rounded,
                          size: 18,
                          color: AppColors.blue,
                        ),
                        const SizedBox(width: 8),
                        Expanded(
                          child: Text(
                            f.label,
                            style: const TextStyle(fontWeight: FontWeight.w500),
                          ),
                        ),
                        Text(
                          f.isRequired ? 'Required' : 'Optional',
                          style: TextStyle(
                            fontSize: 12,
                            fontWeight: FontWeight.w600,
                            color: f.isRequired
                                ? AppColors.rose
                                : AppColors.textMuted,
                          ),
                        ),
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
              label: campaign.isLive
                  ? 'Join Queue'
                  : 'Prepare Draft Lead (Save for Later)',
              icon: campaign.isLive
                  ? Icons.group_add_rounded
                  : Icons.bookmark_add_rounded,
              loading: _launching,
              onPressed: campaign.isLive
                  ? () => _openJoinQueueSheet(campaign)
                  : widget.onStartRegistration,
            )
          else if (campaign.agentAccessStatus == 'pending')
            GlassCard(
              child: const Row(
                children: [
                  Icon(Icons.hourglass_top_rounded, color: AppColors.amber),
                  SizedBox(width: 10),
                  Expanded(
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
                        style: TextStyle(
                          color: AppColors.rose,
                          fontWeight: FontWeight.w600,
                          fontSize: 12.5,
                        ),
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
                    Text(
                      _statusMsg!,
                      style: const TextStyle(
                        color: AppColors.rose,
                        fontWeight: FontWeight.w600,
                      ),
                    ),
                  ],
                  const SizedBox(height: 12),
                  GradientButton(
                    label: 'Apply to Join Campaign',
                    icon: Icons.verified_rounded,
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
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
      decoration: BoxDecoration(
        color: AppColors.surfaceSubtle,
        borderRadius: BorderRadius.circular(8),
        border: Border.all(color: AppColors.border),
      ),
      child: Text(
        text,
        style: const TextStyle(
          fontSize: 12,
          fontWeight: FontWeight.w600,
          color: AppColors.textSecondary,
        ),
      ),
    );
  }
}
