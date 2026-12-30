import 'dart:io';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import '../../core/network/api_client.dart';
import '../../core/theme/app_theme.dart';
import '../../core/utils/app_feedback.dart';
import '../../core/widgets/glass_card.dart';
import '../../data/models/application_record.dart';
import '../../state/agent_store.dart';
import 'application_chat_screen.dart';
import 'document_resubmit_screen.dart';
import 'provider_otp_dialog.dart';
import 'review_feedback_screen.dart';

class ApplicationHistoryScreen extends StatefulWidget {
  final AgentStore store;
  const ApplicationHistoryScreen({super.key, required this.store});

  @override
  State<ApplicationHistoryScreen> createState() =>
      _ApplicationHistoryScreenState();
}

class _ApplicationHistoryScreenState extends State<ApplicationHistoryScreen> {
  String _search = '';
  String _statusFilter = 'All';

  @override
  Widget build(BuildContext context) {
    final apps = widget.store.applications;
    final statuses = [
      'All',
      'Draft',
      'Queued',
      'Assigned',
      'Processing',
      'OTP Required',
      'Documents Required',
      'Pending Admin Review',
      'Approved',
      'Rejected',
      'On Hold',
    ];
    final filtered = apps.where((a) {
      final matchesStatus = _statusFilter == 'All' || a.status == _statusFilter;
      final q = _search.toLowerCase();
      final matchesQuery =
          q.isEmpty ||
          a.appUid.toLowerCase().contains(q) ||
          a.customerName.toLowerCase().contains(q) ||
          a.customerMobile.contains(q) ||
          a.campaignTitle.toLowerCase().contains(q);
      return matchesStatus && matchesQuery;
    }).toList();

    return GlassScaffold(
      appBar: AppBar(title: const Text('Application History')),
      body: RefreshIndicator(
        onRefresh: () => widget.store.refreshAll(),
        child: ListView(
          padding: const EdgeInsets.all(16),
        children: [
          TextField(
            onChanged: (v) => setState(() => _search = v.trim()),
            decoration: const InputDecoration(
              hintText: 'Search ID, customer, campaign...',
              prefixIcon: Icon(Icons.search_rounded),
            ),
          ),
          const SizedBox(height: 12),
          SingleChildScrollView(
            scrollDirection: Axis.horizontal,
            child: Row(
              children: statuses.map((s) {
                return Padding(
                  padding: const EdgeInsets.only(right: 8),
                  child: ChoiceChip(
                    label: Text(s),
                    selected: _statusFilter == s,
                    onSelected: (_) {
                      AppHaptics.tap();
                      setState(() => _statusFilter = s);
                    },
                  ),
                );
              }).toList(),
            ),
          ),
          const SizedBox(height: 12),
          if (filtered.isEmpty)
            const EmptyStateView(
              icon: Icons.history_rounded,
              title: 'No applications found',
            )
          else
            SectionListGroup(
              children: filtered.map((a) {
                return InkWell(
                  onTap: () {
                    AppHaptics.tap();
                    Navigator.of(context).push(
                      MaterialPageRoute(
                        builder: (_) => ApplicationDetailScreen(
                          store: widget.store,
                          application: a,
                        ),
                      ),
                    );
                  },
                  child: Padding(
                    padding: const EdgeInsets.all(14),
                    child: Row(
                      children: [
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text(
                                a.appUid,
                                style: AppTypography.tabular.copyWith(
                                  fontWeight: FontWeight.w800,
                                  fontSize: 13.5,
                                ),
                              ),
                              const SizedBox(height: 2),
                              Text(
                                a.campaignTitle,
                                style: const TextStyle(
                                  fontSize: 13.5,
                                  fontWeight: FontWeight.w600,
                                ),
                              ),
                              Text(
                                '${a.customerName} • ${a.customerMobile}',
                                style: const TextStyle(
                                  fontSize: 12,
                                  color: AppColors.textMuted,
                                ),
                              ),
                            ],
                          ),
                        ),
                        const SizedBox(width: 8),
                        Column(
                          crossAxisAlignment: CrossAxisAlignment.end,
                          children: [
                            StatusBadge(status: a.status),
                            const SizedBox(height: 6),
                            Text(
                              '+${a.commissionSnapshot.toStringAsFixed(0)}',
                              style: AppTypography.tabular.copyWith(
                                fontWeight: FontWeight.w700,
                                color: AppColors.emerald,
                              ),
                            ),
                          ],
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
}

class ApplicationDetailScreen extends StatefulWidget {
  final AgentStore store;
  final ApplicationRecord application;

  const ApplicationDetailScreen({
    super.key,
    required this.store,
    required this.application,
  });

  @override
  State<ApplicationDetailScreen> createState() =>
      _ApplicationDetailScreenState();
}

class _ApplicationDetailScreenState extends State<ApplicationDetailScreen> {
  ApplicationRecord? _detailed;

  @override
  void initState() {
    super.initState();
    _detailed = widget.application;
    _loadFull();
  }

  Future<void> _loadFull() async {
    try {
      final fresh = await widget.store.fetchApplicationDetail(
        widget.application.id,
      );
      if (mounted) setState(() => _detailed = fresh);
    } catch (_) {}
  }

  void _previewDoc(BuildContext context, ApplicationDocument doc) {
    final docUrl = '${ApiClient.baseUrl}/documents/${doc.id}';
    final token = widget.store.apiClient.bearerToken;
    final isImg = doc.mimeType.startsWith('image/');

    AppHaptics.tap();
    showDialog<void>(
      context: context,
      builder: (ctx) => Dialog(
        insetPadding: const EdgeInsets.all(16),
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Row(
                children: [
                  Expanded(
                    child: Text(
                      doc.originalName,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: const TextStyle(
                        fontWeight: FontWeight.w700,
                        fontSize: 15,
                      ),
                    ),
                  ),
                  IconButton(
                    icon: const Icon(Icons.close_rounded),
                    onPressed: () => Navigator.of(ctx).pop(),
                  ),
                ],
              ),
              const SizedBox(height: 8),
              if (isImg && token != null)
                ClipRRect(
                  borderRadius: BorderRadius.circular(12),
                  child: ConstrainedBox(
                    constraints: BoxConstraints(
                      maxHeight: MediaQuery.of(ctx).size.height * 0.55,
                    ),
                    child: InteractiveViewer(
                      child: Image.network(
                        docUrl,
                        headers: {
                          'Authorization': 'Bearer $token',
                          'X-Auth-Token': token,
                        },
                        fit: BoxFit.contain,
                        errorBuilder: (_, _, _) => const Padding(
                          padding: EdgeInsets.all(24),
                          child: Center(
                            child: Text('Unable to load image preview'),
                          ),
                        ),
                      ),
                    ),
                  ),
                )
              else
                Container(
                  padding: const EdgeInsets.all(24),
                  decoration: BoxDecoration(
                    color: AppColors.surfaceSubtle,
                    borderRadius: BorderRadius.circular(12),
                  ),
                  child: Column(
                    children: [
                      Icon(
                        isImg ? Icons.image_rounded : Icons.description_rounded,
                        size: 42,
                        color: AppColors.blue,
                      ),
                      const SizedBox(height: 8),
                      Text(
                        '${doc.mimeType} • ${(doc.fileSize / 1024).toStringAsFixed(1)} KB',
                        textAlign: TextAlign.center,
                        style: const TextStyle(
                          fontSize: 12.5,
                          color: AppColors.textMuted,
                        ),
                      ),
                      const SizedBox(height: 14),
                      FilledButton.icon(
                        onPressed: () => _openRemoteDoc(context, doc),
                        icon: const Icon(Icons.open_in_new_rounded, size: 17),
                        label: const Text('Open PDF / File'),
                      ),
                    ],
                  ),
                ),
            ],
          ),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final current = _detailed ??
        widget.store.applications.firstWhere(
          (a) => a.id == widget.application.id,
          orElse: () => widget.application,
        );

    return GlassScaffold(
      appBar: AppBar(title: Text(current.appUid)),
      body: RefreshIndicator(
        onRefresh: _loadFull,
        child: ListView(
          padding: const EdgeInsets.all(16),
        children: [
          GlassCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Row(
                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                  children: [
                    Expanded(
                      child: Text(
                        current.campaignTitle,
                        style: const TextStyle(
                          fontSize: 17,
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                    ),
                    StatusBadge(status: current.status),
                  ],
                ),
                const SizedBox(height: 10),
                Text(
                  '${current.customerName} • ${current.customerMobile}',
                  style: const TextStyle(fontWeight: FontWeight.w600),
                ),
                if (current.managerName != null) ...[
                  const SizedBox(height: 4),
                  Text(
                    'Assigned Manager: ${current.managerName}',
                    style: const TextStyle(
                      color: AppColors.blue,
                      fontSize: 13,
                      fontWeight: FontWeight.w600,
                    ),
                  ),
                ],
                const SizedBox(height: 4),
                Text(
                  'Commission: ${current.commissionSnapshot.toStringAsFixed(2)}',
                  style: AppTypography.tabular.copyWith(
                    color: AppColors.emerald,
                    fontWeight: FontWeight.w700,
                  ),
                ),
                const SizedBox(height: 12),
                if (current.hasManagerStarted && !current.isChatClosed)
                  SizedBox(
                    width: double.infinity,
                    child: OutlinedButton.icon(
                      onPressed: () {
                        AppHaptics.tap();
                        Navigator.of(context).push(
                          MaterialPageRoute(
                            builder: (_) => ApplicationChatScreen(
                              store: widget.store,
                              application: current,
                            ),
                          ),
                        );
                      },
                      icon: const Icon(Icons.chat_rounded, size: 18),
                      label: const Text('Open Processing Chat'),
                    ),
                  )
                else
                  Container(
                    width: double.infinity,
                    padding: const EdgeInsets.symmetric(
                      horizontal: 12,
                      vertical: 10,
                    ),
                    decoration: BoxDecoration(
                      color: AppColors.surfaceSubtle,
                      borderRadius: BorderRadius.circular(10),
                      border: Border.all(color: AppColors.border),
                    ),
                    child: Text(
                      current.isChatClosed
                          ? 'Session completed — chat closed'
                          : (current.status == 'Assigned'
                                ? 'Assigned to manager — chat unlocks once processing begins'
                                : (current.status == 'Re-Verify'
                                      ? 'Re-Verify opened — chat unlocks when manager starts application'
                                      : 'Waiting for manager pickup before chat unlocks')),
                      style: const TextStyle(
                        fontSize: 12,
                        color: AppColors.textMuted,
                        fontWeight: FontWeight.w600,
                      ),
                    ),
                  ),
                if (current.canShowMarkCompletedButton) ...[
                  const SizedBox(height: 10),
                  GradientButton(
                    label: 'Mark as Completed',
                    icon: Icons.check_circle_rounded,
                    onPressed: () async {
                      final messenger = ScaffoldMessenger.of(context);
                      try {
                        final updated = await widget.store.markSessionCompleted(
                          current.id,
                        );
                        if (!mounted) return;
                        setState(() => _detailed = updated);
                        messenger.showSnackBar(
                          const SnackBar(
                            content: Text('Session marked as completed!'),
                          ),
                        );
                      } catch (e) {
                        if (!mounted) return;
                        messenger.showSnackBar(
                          SnackBar(
                            content: Text(e.toString()),
                            backgroundColor: AppColors.rose,
                          ),
                        );
                      }
                    },
                  ),
                ],
                if (current.isSessionCompleted) ...[
                  const SizedBox(height: 10),
                  InkWell(
                    onTap: () async {
                      final updated = await Navigator.of(context)
                          .push<ApplicationRecord>(
                            MaterialPageRoute(
                              builder: (_) => ReviewFeedbackScreen(
                                store: widget.store,
                                application: current,
                              ),
                            ),
                          );
                      if (updated != null && mounted) {
                        setState(() => _detailed = updated);
                      }
                    },
                    child: Row(
                      children: [
                        const Icon(
                          Icons.star_rounded,
                          color: Color(0xFFF59E0B),
                          size: 18,
                        ),
                        const SizedBox(width: 6),
                        Text(
                          current.hasMyReview
                              ? 'View / Update Session Review (${current.myReview?.overallRating ?? 5}/5 ★) →'
                              : 'Submit Session Review & Rate Agent →',
                          style: const TextStyle(
                            fontSize: 13,
                            fontWeight: FontWeight.w800,
                            color: AppColors.blue,
                            decoration: TextDecoration.underline,
                          ),
                        ),
                      ],
                    ),
                  ),
                ],
              ],
            ),
          ),
          if (current.status == 'Documents Required') ...[
            const SizedBox(height: 12),
            GradientButton(
              label: 'Re-Upload Required Documents',
              icon: Icons.upload_file_rounded,
              onPressed: () async {
                final updated = await Navigator.of(context)
                    .push<ApplicationRecord>(
                      MaterialPageRoute(
                        builder: (_) => DocumentResubmitScreen(
                          store: widget.store,
                          application: current,
                        ),
                      ),
                    );
                if (updated != null && mounted) {
                  setState(() => _detailed = updated);
                }
              },
            ),
          ],
          if (current.status == 'Verification Pending' &&
              current.providerOtpEnabled) ...[
            const SizedBox(height: 12),
            GradientButton(
              label: 'Enter Provider OTP',
              icon: Icons.verified_user_rounded,
              onPressed: () => showDialog(
                context: context,
                builder: (_) =>
                    ProviderOtpDialog(store: widget.store, application: current),
              ),
            ),
          ],
          const SizedBox(height: 16),
          const SectionHeader(title: 'Submitted Fields'),
          const SizedBox(height: 8),
          GlassCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                if (current.formData.isEmpty)
                  const Text(
                    'No custom fields',
                    style: TextStyle(color: AppColors.textMuted),
                  )
                else
                  ...current.formData.entries.map(
                    (e) => Padding(
                      padding: const EdgeInsets.symmetric(vertical: 5),
                      child: Row(
                        mainAxisAlignment: MainAxisAlignment.spaceBetween,
                        children: [
                          Text(
                            e.key,
                            style: const TextStyle(
                              color: AppColors.textMuted,
                              fontSize: 13,
                            ),
                          ),
                          const SizedBox(width: 12),
                          Flexible(
                            child: Text(
                              '${e.value}',
                              textAlign: TextAlign.end,
                              style: const TextStyle(
                                fontWeight: FontWeight.w600,
                                fontSize: 13,
                              ),
                            ),
                          ),
                        ],
                      ),
                    ),
                  ),
                if (current.documents.isNotEmpty) ...[
                  const Divider(height: 22),
                  const Text(
                    'Documents',
                    style: TextStyle(fontWeight: FontWeight.w700, fontSize: 14),
                  ),
                  const SizedBox(height: 6),
                  ...current.documents.map(
                    (d) => ListTile(
                      dense: true,
                      contentPadding: EdgeInsets.zero,
                      onTap: () => _previewDoc(context, d),
                      leading: Icon(
                        d.mimeType.startsWith('image/')
                            ? Icons.image_rounded
                            : Icons.description_rounded,
                        color: AppColors.blue,
                      ),
                      title: Text(
                        d.originalName,
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                      ),
                      subtitle: Text(d.fieldKey),
                      trailing: const Icon(
                        Icons.visibility_rounded,
                        size: 18,
                        color: AppColors.textMuted,
                      ),
                    ),
                  ),
                ],
              ],
            ),
          ),
          const SizedBox(height: 16),
          const SectionHeader(title: 'Status Timeline'),
          const SizedBox(height: 8),
          GlassCard(
            child: current.history.isEmpty
                ? const Text(
                    'Submitted to processing queue',
                    style: TextStyle(color: AppColors.textMuted),
                  )
                : Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: current.history
                        .map(
                          (h) => Padding(
                            padding: const EdgeInsets.only(bottom: 12),
                            child: Row(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Container(
                                  width: 8,
                                  height: 8,
                                  margin: const EdgeInsets.only(top: 5),
                                  decoration: const BoxDecoration(
                                    color: AppColors.blue,
                                    shape: BoxShape.circle,
                                  ),
                                ),
                                const SizedBox(width: 10),
                                Expanded(
                                  child: Column(
                                    crossAxisAlignment:
                                        CrossAxisAlignment.start,
                                    children: [
                                      Text(
                                        h.toStatus,
                                        style: const TextStyle(
                                          fontWeight: FontWeight.w700,
                                          fontSize: 13.5,
                                        ),
                                      ),
                                      if (h.note != null && h.note!.isNotEmpty)
                                        Text(
                                          h.note!,
                                          style: const TextStyle(
                                            fontSize: 12.5,
                                            color: AppColors.textSecondary,
                                          ),
                                        ),
                                      Text(
                                        '${h.actorName ?? 'System'} • ${h.createdAt}',
                                        style: const TextStyle(
                                          fontSize: 11.5,
                                          color: AppColors.textMuted,
                                        ),
                                      ),
                                    ],
                                  ),
                                ),
                              ],
                            ),
                          ),
                        )
                        .toList(),
                  ),
          ),
        ],
      ),
      ),
    );
  }

  Future<void> _openRemoteDoc(
    BuildContext context,
    ApplicationDocument doc,
  ) async {
    AppHaptics.tap();
    AppToast.show(context, 'Downloading ${doc.originalName}...');
    try {
      final bytes = await widget.store.apiClient.getBytes(
        'documents/${doc.id}',
      );
      final safe = doc.originalName.replaceAll(RegExp(r'[^A-Za-z0-9._-]'), '_');
      final tmp = File('${Directory.systemTemp.path}/pf_${doc.id}_$safe');
      await tmp.writeAsBytes(bytes, flush: true);
      const docChannel = MethodChannel('com.pulseflow.in/alert_sound');
      await docChannel.invokeMethod('openFile', {
        'path': tmp.path,
        'mime': doc.mimeType,
      });
    } catch (e) {
      if (context.mounted) {
        AppToast.show(
          context,
          e.toString().replaceFirst('Exception: ', ''),
          isError: true,
        );
      }
    }
  }
}
