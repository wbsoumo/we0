import 'package:flutter/material.dart';
import '../../core/network/api_client.dart';
import '../../core/theme/app_theme.dart';
import '../../core/utils/app_feedback.dart';
import '../../core/widgets/glass_card.dart';
import '../../data/models/application_record.dart';
import '../../data/models/campaign.dart';
import '../../state/agent_store.dart';
import '../campaigns/dynamic_registration_screen.dart';
import 'application_chat_screen.dart';
import 'application_history_screen.dart';
import 'document_resubmit_screen.dart';
import 'provider_otp_dialog.dart';
import 'review_feedback_screen.dart';

class LiveQueueScreen extends StatefulWidget {
  final AgentStore store;
  final VoidCallback onOpenHistory;

  const LiveQueueScreen({
    super.key,
    required this.store,
    required this.onOpenHistory,
  });

  @override
  State<LiveQueueScreen> createState() => _LiveQueueScreenState();
}

class _LiveQueueScreenState extends State<LiveQueueScreen> {
  int? _selectedDraftId;
  bool _launchingDraft = false;
  String _queueFilter = 'all'; // 'all' | 'action' | 'queued' | 'processing'

  Future<void> _openDraftLeadPicker(
    BuildContext context,
    List<ApplicationRecord> drafts,
  ) async {
    if (drafts.isEmpty) {
      AppToast.show(
        context,
        'No saved Draft leads yet. Prepare one from any approved campaign.',
      );
      return;
    }

    final pickedId = await showModalBottomSheet<int>(
      context: context,
      isScrollControlled: true,
      backgroundColor: Colors.white,
      shape: const RoundedRectangleBorder(
        borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
      ),
      builder: (ctx) {
        return SafeArea(
          child: ConstrainedBox(
            constraints: BoxConstraints(
              maxHeight: MediaQuery.of(ctx).size.height * 0.72,
            ),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                const SizedBox(height: 10),
                Container(
                  width: 42,
                  height: 4,
                  decoration: BoxDecoration(
                    color: AppColors.border,
                    borderRadius: BorderRadius.circular(999),
                  ),
                ),
                const Padding(
                  padding: EdgeInsets.fromLTRB(20, 14, 20, 8),
                  child: Row(
                    mainAxisAlignment: MainAxisAlignment.spaceBetween,
                    children: [
                      Text(
                        'Choose Lead to Proceed',
                        style: TextStyle(
                          fontSize: 18,
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                    ],
                  ),
                ),
                Flexible(
                  child: ListView.separated(
                    shrinkWrap: true,
                    padding: const EdgeInsets.fromLTRB(16, 4, 16, 20),
                    itemCount: drafts.length,
                    separatorBuilder: (_, _) => const SizedBox(height: 10),
                    itemBuilder: (_, i) {
                      final d = drafts[i];
                      final camp = widget.store.campaigns
                          .cast<Campaign?>()
                          .firstWhere(
                            (c) => c?.id == d.campaignId,
                            orElse: () => null,
                          );
                      final campLive = camp?.isLive ?? false;
                      return GlassCard(
                        onTap: () => Navigator.of(ctx).pop(d.id),
                        child: Row(
                          children: [
                            Expanded(
                              child: Column(
                                crossAxisAlignment: CrossAxisAlignment.start,
                                children: [
                                  Text(
                                    d.customerName,
                                    style: const TextStyle(
                                      fontWeight: FontWeight.w800,
                                      fontSize: 15,
                                    ),
                                  ),
                                  Text(
                                    '${d.campaignTitle} • ${d.customerMobile}',
                                    style: const TextStyle(
                                      fontSize: 12.5,
                                      color: AppColors.textMuted,
                                    ),
                                  ),
                                  const SizedBox(height: 4),
                                  Text(
                                    '${d.formData.length} fields • ${d.documents.length} images',
                                    style: const TextStyle(
                                      fontSize: 11.5,
                                      color: AppColors.blue,
                                      fontWeight: FontWeight.w600,
                                    ),
                                  ),
                                ],
                              ),
                            ),
                            StatusBadge(
                              status: campLive ? 'published' : 'paused',
                            ),
                          ],
                        ),
                      );
                    },
                  ),
                ),
              ],
            ),
          ),
        );
      },
    );

    if (pickedId != null && mounted) {
      setState(() => _selectedDraftId = pickedId);
      // Fetch full details if needed
      try {
        await widget.store.fetchApplicationDetail(pickedId);
      } catch (_) {}
    }
  }

  Future<void> _sendDraftToQueue(ApplicationRecord draft) async {
    if (_launchingDraft) return;
    setState(() => _launchingDraft = true);
    try {
      final launched = await widget.store.launchDraftApplication(draft.id);
      if (!mounted) return;
      setState(() => _selectedDraftId = null);
      AppToast.show(
        context,
        '${launched.appUid} sent to Queue (#${launched.queuePosition ?? 1})',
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
      if (mounted) setState(() => _launchingDraft = false);
    }
  }

  Future<void> _confirmDeleteDraft(ApplicationRecord draft) async {
    final confirm = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('Delete Draft Lead?'),
        content: Text(
          'Remove saved draft for ${draft.customerName} (${draft.appUid})?',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(ctx).pop(false),
            child: const Text('Cancel'),
          ),
          FilledButton(
            onPressed: () => Navigator.of(ctx).pop(true),
            child: const Text('Delete'),
          ),
        ],
      ),
    );
    if (confirm != true || !mounted) return;
    try {
      await widget.store.deleteDraftApplication(draft.id);
      if (!mounted) return;
      setState(() => _selectedDraftId = null);
      AppToast.show(context, 'Draft deleted', isSuccess: true);
    } catch (e) {
      if (mounted) {
        AppToast.show(
          context,
          e.toString().replaceFirst('Exception: ', ''),
          isError: true,
        );
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final active = widget.store.queuedAndActiveApplications;
    final filteredActive = active.where((a) {
      return switch (_queueFilter) {
        'action' =>
          a.pendingOtpRequest != null ||
              a.status == 'Documents Required' ||
              a.status == 'OTP Required' ||
              (a.status == 'Verification Pending' && a.providerOtpEnabled),
        'queued' =>
          a.status == 'Queued' || a.status == 'Submitted' || a.status == 'New',
        'processing' => a.status == 'Assigned' || a.status == 'Processing',
        _ => true,
      };
    }).toList();
    final drafts = widget.store.draftApplications;
    final selectedDraft = _selectedDraftId != null
        ? drafts.cast<ApplicationRecord?>().firstWhere(
            (d) => d?.id == _selectedDraftId,
            orElse: () => null,
          )
        : null;

    return RefreshIndicator(
      onRefresh: () => widget.store.refreshAll(),
      child: ListView(
        padding: const EdgeInsets.fromLTRB(16, 8, 16, 96),
        children: [
          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: [
              const Text(
                'Live Queue',
                style: TextStyle(fontSize: 22, fontWeight: FontWeight.w800),
              ),
              Row(
                children: [
                  Container(
                    padding: const EdgeInsets.symmetric(
                      horizontal: 10,
                      vertical: 5,
                    ),
                    decoration: BoxDecoration(
                      color: AppColors.emerald.withValues(alpha: 0.12),
                      borderRadius: BorderRadius.circular(999),
                    ),
                    child: const Row(
                      children: [
                        Icon(Icons.circle, size: 8, color: AppColors.emerald),
                        SizedBox(width: 5),
                        Text(
                          'Live',
                          style: TextStyle(
                            fontSize: 11.5,
                            fontWeight: FontWeight.w700,
                            color: AppColors.emerald,
                          ),
                        ),
                      ],
                    ),
                  ),
                  const SizedBox(width: 8),
                  TextButton(
                    onPressed: widget.onOpenHistory,
                    child: const Text('History'),
                  ),
                ],
              ),
            ],
          ),
          const SizedBox(height: 10),
          GlassCard(
            onTap: () => _openDraftLeadPicker(context, drafts),
            child: Row(
              children: [
                Container(
                  width: 42,
                  height: 42,
                  decoration: BoxDecoration(
                    gradient: AppColors.primaryGradient,
                    borderRadius: BorderRadius.circular(12),
                  ),
                  child: const Icon(
                    Icons.playlist_add_check_rounded,
                    color: Colors.white,
                  ),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const Text(
                        'Proceed Saved Draft Lead',
                        style: TextStyle(
                          fontWeight: FontWeight.w800,
                          fontSize: 14.5,
                        ),
                      ),
                      Text(
                        drafts.isEmpty
                            ? 'No saved drafts yet'
                            : '${drafts.length} saved lead(s) ready',
                        style: const TextStyle(
                          color: AppColors.textMuted,
                          fontSize: 12,
                        ),
                      ),
                    ],
                  ),
                ),
                Container(
                  padding: const EdgeInsets.symmetric(
                    horizontal: 10,
                    vertical: 5,
                  ),
                  decoration: BoxDecoration(
                    color: AppColors.blue.withValues(alpha: 0.12),
                    borderRadius: BorderRadius.circular(999),
                  ),
                  child: Text(
                    '${drafts.length}',
                    style: const TextStyle(
                      fontWeight: FontWeight.w800,
                      color: AppColors.blue,
                    ),
                  ),
                ),
              ],
            ),
          ),
          if (selectedDraft != null) ...[
            const SizedBox(height: 12),
            _DraftPreviewPanel(
              store: widget.store,
              draft: selectedDraft,
              loading: _launchingDraft,
              onSendToQueue: () => _sendDraftToQueue(selectedDraft),
              onEdit: () {
                final camp = widget.store.campaigns
                    .cast<Campaign?>()
                    .firstWhere(
                      (c) => c?.id == selectedDraft.campaignId,
                      orElse: () => null,
                    );
                if (camp == null) {
                  AppToast.show(
                    context,
                    'Campaign not currently loaded to edit.',
                    isError: true,
                  );
                  return;
                }
                Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) => DynamicRegistrationScreen(
                      store: widget.store,
                      campaign: camp,
                      editingDraft: selectedDraft,
                      onViewQueue: () => widget.store.refreshAll(silent: true),
                    ),
                  ),
                );
              },
              onDelete: () => _confirmDeleteDraft(selectedDraft),
              onClear: () => setState(() => _selectedDraftId = null),
            ),
          ],
          const SizedBox(height: 14),
          if (active.isNotEmpty) ...[
            SingleChildScrollView(
              scrollDirection: Axis.horizontal,
              child: Row(
                children: [
                  for (final entry in const [
                    ('all', 'All'),
                    ('action', 'Action Needed'),
                    ('queued', 'Queued'),
                    ('processing', 'In Processing'),
                  ])
                    Padding(
                      padding: const EdgeInsets.only(right: 8),
                      child: ChoiceChip(
                        label: Text(
                          entry.$1 == 'all'
                              ? 'All (${active.length})'
                              : entry.$2,
                        ),
                        selected: _queueFilter == entry.$1,
                        onSelected: (_) {
                          AppHaptics.tap();
                          setState(() => _queueFilter = entry.$1);
                        },
                      ),
                    ),
                ],
              ),
            ),
            const SizedBox(height: 12),
          ],
          if (widget.store.errorMessage != null) ...[
            ErrorBannerCard(
              message: widget.store.errorMessage!,
              onRetry: () => widget.store.refreshAll(),
            ),
            const SizedBox(height: 12),
          ],
          if (filteredActive.isEmpty)
            EmptyStateView(
              icon: Icons.layers_clear_rounded,
              title: active.isEmpty
                  ? 'No active applications in queue'
                  : 'No leads match selected filter',
            )
          else
            ...filteredActive.map(
              (app) => Padding(
                padding: const EdgeInsets.only(bottom: 12),
                child: _QueueCard(
                  store: widget.store,
                  app: app,
                  onTap: () {
                    if (app.hasManagerStarted) {
                      Navigator.of(context).push(
                        MaterialPageRoute(
                          builder: (_) => ApplicationChatScreen(
                            store: widget.store,
                            application: app,
                          ),
                        ),
                      );
                    } else {
                      Navigator.of(context).push(
                        MaterialPageRoute(
                          builder: (_) => ApplicationDetailScreen(
                            store: widget.store,
                            application: app,
                          ),
                        ),
                      );
                    }
                  },
                  onOpenDetail: () => Navigator.of(context).push(
                    MaterialPageRoute(
                      builder: (_) => ApplicationDetailScreen(
                        store: widget.store,
                        application: app,
                      ),
                    ),
                  ),
                  onVerifyOtp: () async {
                    final res = await showDialog<ApplicationRecord>(
                      context: context,
                      builder: (_) => ProviderOtpDialog(
                        store: widget.store,
                        application: app,
                      ),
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

class _DraftPreviewPanel extends StatelessWidget {
  final AgentStore store;
  final ApplicationRecord draft;
  final bool loading;
  final VoidCallback onSendToQueue;
  final VoidCallback onEdit;
  final VoidCallback onDelete;
  final VoidCallback onClear;

  const _DraftPreviewPanel({
    required this.store,
    required this.draft,
    required this.loading,
    required this.onSendToQueue,
    required this.onEdit,
    required this.onDelete,
    required this.onClear,
  });

  @override
  Widget build(BuildContext context) {
    final token = store.apiClient.bearerToken;

    return GlassCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      '${draft.customerName} (${draft.appUid})',
                      style: const TextStyle(
                        fontWeight: FontWeight.w800,
                        fontSize: 16,
                      ),
                    ),
                    Text(
                      '${draft.campaignTitle} • ${draft.customerMobile}',
                      style: const TextStyle(
                        fontSize: 12.5,
                        color: AppColors.textMuted,
                      ),
                    ),
                  ],
                ),
              ),
              IconButton(
                icon: const Icon(Icons.close_rounded),
                onPressed: onClear,
              ),
            ],
          ),
          if (draft.customerEmail != null && draft.customerEmail!.isNotEmpty)
            Text(
              'Email: ${draft.customerEmail}',
              style: const TextStyle(
                fontSize: 12.5,
                color: AppColors.textMuted,
              ),
            ),
          const Divider(height: 18),
          if (draft.formData.isEmpty)
            const Text(
              'No custom fields captured',
              style: TextStyle(fontSize: 12.5, color: AppColors.textMuted),
            )
          else
            ...draft.formData.entries.map(
              (e) => Padding(
                padding: const EdgeInsets.symmetric(vertical: 3),
                child: Row(
                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                  children: [
                    Text(
                      e.key,
                      style: const TextStyle(
                        color: AppColors.textMuted,
                        fontSize: 12.5,
                      ),
                    ),
                    Flexible(
                      child: Text(
                        '${e.value}',
                        textAlign: TextAlign.end,
                        style: const TextStyle(
                          fontWeight: FontWeight.w700,
                          fontSize: 13,
                        ),
                      ),
                    ),
                  ],
                ),
              ),
            ),
          if (draft.documents.isNotEmpty) ...[
            const SizedBox(height: 10),
            const Text(
              'Uploaded Documents',
              style: TextStyle(fontWeight: FontWeight.w700, fontSize: 13),
            ),
            const SizedBox(height: 8),
            SizedBox(
              height: 88,
              child: ListView.separated(
                scrollDirection: Axis.horizontal,
                itemCount: draft.documents.length,
                separatorBuilder: (_, _) => const SizedBox(width: 10),
                itemBuilder: (_, idx) {
                  final d = draft.documents[idx];
                  final docUrl = '${ApiClient.baseUrl}/documents/${d.id}';
                  return Container(
                    width: 112,
                    padding: const EdgeInsets.all(6),
                    decoration: BoxDecoration(
                      color: AppColors.blue.withValues(alpha: 0.06),
                      borderRadius: BorderRadius.circular(12),
                      border: Border.all(color: AppColors.border),
                    ),
                    child: Column(
                      mainAxisAlignment: MainAxisAlignment.center,
                      children: [
                        Expanded(
                          child:
                              (token != null && d.mimeType.startsWith('image/'))
                              ? ClipRRect(
                                  borderRadius: BorderRadius.circular(8),
                                  child: Image.network(
                                    docUrl,
                                    headers: {
                                      'Authorization': 'Bearer $token',
                                      'X-Auth-Token': token,
                                    },
                                    fit: BoxFit.cover,
                                    width: double.infinity,
                                    errorBuilder: (_, _, _) => const Icon(
                                      Icons.image_rounded,
                                      color: AppColors.blue,
                                    ),
                                  ),
                                )
                              : const Icon(
                                  Icons.insert_drive_file_rounded,
                                  color: AppColors.blue,
                                  size: 28,
                                ),
                        ),
                        const SizedBox(height: 4),
                        Text(
                          d.originalName,
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: const TextStyle(
                            fontSize: 10.5,
                            fontWeight: FontWeight.w600,
                          ),
                        ),
                      ],
                    ),
                  );
                },
              ),
            ),
          ],
          const SizedBox(height: 14),
          GradientButton(
            label: 'Send to Queue',
            icon: Icons.send_rounded,
            loading: loading,
            onPressed: onSendToQueue,
          ),
          const SizedBox(height: 10),
          Row(
            children: [
              Expanded(
                child: OutlinedButton.icon(
                  onPressed: loading ? null : onEdit,
                  icon: const Icon(Icons.edit_rounded, size: 17),
                  label: const Text('Edit Draft'),
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: OutlinedButton.icon(
                  onPressed: loading ? null : onDelete,
                  style: OutlinedButton.styleFrom(
                    foregroundColor: AppColors.rose,
                  ),
                  icon: const Icon(Icons.delete_outline_rounded, size: 17),
                  label: const Text('Delete'),
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }
}

class _QueueCard extends StatelessWidget {
  final AgentStore store;
  final ApplicationRecord app;
  final VoidCallback onTap;
  final VoidCallback onOpenDetail;
  final VoidCallback onVerifyOtp;

  const _QueueCard({
    required this.store,
    required this.app,
    required this.onTap,
    required this.onOpenDetail,
    required this.onVerifyOtp,
  });

  static const _steps = [
    'Queued',
    'Assigned',
    'Processing',
    'Verification',
    'Approved',
  ];

  int _stepIndex(String status) {
    return switch (status) {
      'New' || 'Submitted' || 'Queued' => 0,
      'Assigned' => 1,
      'Processing' => 2,
      'OTP Required' ||
      'Documents Required' ||
      'Processing Completed' ||
      'Pending Admin Review' ||
      'Verification Pending' ||
      'Verification Successful' ||
      'Verification Failed' ||
      'In Review' ||
      'On Hold' => 3,
      'Completed' || 'Approved' => 4,
      _ => 0,
    };
  }

  @override
  Widget build(BuildContext context) {
    final activeStep = _stepIndex(app.status);
    final isActionWarn =
        app.status == 'OTP Required' ||
        app.status == 'Documents Required' ||
        app.status == 'Verification Failed' ||
        app.status == 'On Hold';
    final stepColor = app.status == 'Documents Required' ||
            app.status == 'Verification Failed'
        ? AppColors.rose
        : (isActionWarn ? AppColors.amber : AppColors.blue);
    final isLiveDesk = app.hasManagerStarted && !app.isChatClosed;
    return GlassCard(
      accentColor: isLiveDesk ? AppColors.emerald : null,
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
                      padding: const EdgeInsets.symmetric(
                        horizontal: 9,
                        vertical: 4,
                      ),
                      decoration: BoxDecoration(
                        gradient: AppColors.primaryGradient,
                        borderRadius: BorderRadius.circular(10),
                      ),
                      child: Text(
                        '#${app.queuePosition}',
                        style: const TextStyle(
                          color: Colors.white,
                          fontWeight: FontWeight.w800,
                          fontSize: 12,
                        ),
                      ),
                    ),
                  Text(
                    app.appUid,
                    style: const TextStyle(
                      fontWeight: FontWeight.w800,
                      fontSize: 15,
                    ),
                  ),
                  if (app.priority > 1) ...[
                    const SizedBox(width: 6),
                    Container(
                      padding: const EdgeInsets.symmetric(
                        horizontal: 6,
                        vertical: 2,
                      ),
                      decoration: BoxDecoration(
                        color: AppColors.violet.withValues(alpha: 0.12),
                        borderRadius: BorderRadius.circular(8),
                      ),
                      child: Text(
                        'P${app.priority}',
                        style: const TextStyle(
                          color: AppColors.violet,
                          fontSize: 11,
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                    ),
                  ],
                ],
              ),
              StatusBadge(status: app.status),
            ],
          ),
          const SizedBox(height: 8),
          Text(
            app.campaignTitle,
            style: const TextStyle(fontWeight: FontWeight.w600),
          ),
          Text(
            '${app.customerName} • ${app.customerMobile}',
            style: const TextStyle(color: AppColors.textMuted, fontSize: 12.5),
          ),
          if (app.managerName != null) ...[
            const SizedBox(height: 4),
            Text(
              'Manager: ${app.managerName}',
              style: const TextStyle(
                color: AppColors.blue,
                fontSize: 12,
                fontWeight: FontWeight.w600,
              ),
            ),
          ],
          const SizedBox(height: 12),
          Row(
            children: List.generate(_steps.length, (i) {
              final reached = i <= activeStep;
              final barColor = (reached && i == activeStep && isActionWarn)
                  ? stepColor
                  : (reached ? AppColors.blue : AppColors.border);
              final labelColor = (reached && i == activeStep && isActionWarn)
                  ? stepColor
                  : (reached ? AppColors.blue : AppColors.textMuted);
              return Expanded(
                child: Column(
                  children: [
                    Container(
                      height: 5,
                      margin: const EdgeInsets.symmetric(horizontal: 2),
                      decoration: BoxDecoration(
                        color: barColor,
                        borderRadius: BorderRadius.circular(999),
                      ),
                    ),
                    const SizedBox(height: 4),
                    Text(
                      _steps[i],
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: TextStyle(
                        fontSize: 9.5,
                        fontWeight: reached ? FontWeight.w700 : FontWeight.w500,
                        color: labelColor,
                      ),
                    ),
                  ],
                ),
              );
            }),
          ),
          if (app.pendingOtpRequest != null) ...[
            const SizedBox(height: 12),
            Builder(
              builder: (ctx) {
                final req = app.pendingOtpRequest!;
                final wrong = app.latestWrongOtpRequest;
                return GradientButton(
                  label: wrong != null
                      ? 'Re-enter ${req.purposeLabel} (Wrong OTP)'
                      : 'Enter ${req.purposeLabel}',
                  icon: Icons.pin_rounded,
                  onPressed: () {
                    showDialog<ApplicationRecord>(
                      context: ctx,
                      builder: (_) => CustomerOtpRequestDialog(
                        store: store,
                        application: app,
                        request: req,
                        isWrongRetry: wrong != null,
                        wrongReason: wrong?.wrongReason,
                      ),
                    );
                  },
                );
              },
            ),
          ] else if (app.status == 'Verification Pending' &&
              app.providerOtpEnabled) ...[
            const SizedBox(height: 12),
            GradientButton(
              label: 'Verify Provider OTP',
              icon: Icons.verified_user_rounded,
              onPressed: onVerifyOtp,
            ),
          ] else if (app.status == 'Documents Required') ...[
            const SizedBox(height: 12),
            Builder(
              builder: (ctx) => GradientButton(
                label: 'Re-Upload Documents',
                icon: Icons.upload_file_rounded,
                onPressed: () {
                  Navigator.of(ctx).push(
                    MaterialPageRoute(
                      builder: (_) => DocumentResubmitScreen(
                        store: store,
                        application: app,
                      ),
                    ),
                  );
                },
              ),
            ),
          ],
          if (app.canShowMarkCompletedButton) ...[
            const SizedBox(height: 10),
            Builder(
              builder: (ctx) => GradientButton(
                label: 'Mark as Completed',
                icon: Icons.check_circle_rounded,
                onPressed: () async {
                  try {
                    final updated = await store.markSessionCompleted(app.id);
                    if (!ctx.mounted) return;
                    AppToast.show(ctx, 'Session marked completed!');
                    Navigator.of(ctx).push(
                      MaterialPageRoute(
                        builder: (_) => ReviewFeedbackScreen(
                          store: store,
                          application: updated,
                        ),
                      ),
                    );
                  } catch (e) {
                    if (ctx.mounted) {
                      AppToast.show(ctx, e.toString(), isError: true);
                    }
                  }
                },
              ),
            ),
          ] else if (app.isSessionCompleted) ...[
            const SizedBox(height: 10),
            Builder(
              builder: (ctx) => InkWell(
                onTap: () {
                  Navigator.of(ctx).push(
                    MaterialPageRoute(
                      builder: (_) => ReviewFeedbackScreen(
                        store: store,
                        application: app,
                      ),
                    ),
                  );
                },
                child: Text(
                  app.hasMyReview
                      ? 'Review Submitted ✓ (Tap to update)'
                      : 'Submit Session Review & Rate Agent →',
                  style: const TextStyle(
                    fontSize: 12.5,
                    fontWeight: FontWeight.w800,
                    color: AppColors.blue,
                    decoration: TextDecoration.underline,
                  ),
                ),
              ),
            ),
          ],
          const SizedBox(height: 10),
          if (app.hasManagerStarted && !app.isChatClosed)
            Row(
              children: [
                Expanded(
                  child: FilledButton.icon(
                    onPressed: onTap,
                    style: FilledButton.styleFrom(
                      backgroundColor: AppColors.emerald,
                      foregroundColor: Colors.white,
                      shape: RoundedRectangleBorder(
                        borderRadius: BorderRadius.circular(12),
                      ),
                    ),
                    icon: const Icon(Icons.chat_rounded, size: 17),
                    label: const Text(
                      'Open Chat',
                      style: TextStyle(fontWeight: FontWeight.w800),
                    ),
                  ),
                ),
                const SizedBox(width: 8),
                OutlinedButton(
                  onPressed: onOpenDetail,
                  child: const Text('Details'),
                ),
              ],
            )
          else ...[
            SizedBox(
              width: double.infinity,
              child: OutlinedButton.icon(
                onPressed: onOpenDetail,
                icon: const Icon(Icons.visibility_rounded, size: 17),
                label: const Text('View Application Details'),
              ),
            ),
            const SizedBox(height: 6),
            Text(
              app.isChatClosed
                  ? 'Session completed — chat closed'
                  : (app.status == 'Assigned'
                        ? 'Assigned — chat opens once manager starts processing'
                        : (app.status == 'Re-Verify'
                              ? 'Re-Verify opened — awaiting manager Start Application'
                              : 'Queued — awaiting manager pickup')),
              style: const TextStyle(
                fontSize: 11.5,
                color: AppColors.textMuted,
              ),
            ),
          ],
        ],
      ),
    );
  }
}
