import 'package:flutter/material.dart';
import '../../core/theme/app_theme.dart';
import '../../core/widgets/glass_card.dart';
import '../../data/models/application_record.dart';
import '../../state/agent_store.dart';
import 'application_chat_screen.dart';
import 'provider_otp_dialog.dart';

class ApplicationHistoryScreen extends StatefulWidget {
  final AgentStore store;
  const ApplicationHistoryScreen({super.key, required this.store});

  @override
  State<ApplicationHistoryScreen> createState() => _ApplicationHistoryScreenState();
}

class _ApplicationHistoryScreenState extends State<ApplicationHistoryScreen> {
  String _search = '';
  String _statusFilter = 'All';

  @override
  Widget build(BuildContext context) {
    final apps = widget.store.applications;
    final statuses = ['All', 'Queued', 'Processing', 'Verification Pending', 'Approved', 'Rejected'];
    final filtered = apps.where((a) {
      final matchesStatus = _statusFilter == 'All' || a.status == _statusFilter;
      final q = _search.toLowerCase();
      final matchesQuery = q.isEmpty ||
          a.appUid.toLowerCase().contains(q) ||
          a.customerName.toLowerCase().contains(q) ||
          a.customerMobile.contains(q) ||
          a.campaignTitle.toLowerCase().contains(q);
      return matchesStatus && matchesQuery;
    }).toList();

    return GlassScaffold(
      appBar: AppBar(title: const Text('Application History')),
      body: ListView(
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
                    onSelected: (_) => setState(() => _statusFilter = s),
                  ),
                );
              }).toList(),
            ),
          ),
          const SizedBox(height: 12),
          if (filtered.isEmpty)
            const GlassCard(child: EmptyStateView(icon: Icons.history_rounded, title: 'No applications found'))
          else
            ...filtered.map(
              (a) => Padding(
                padding: const EdgeInsets.only(bottom: 10),
                child: GlassCard(
                  onTap: () => Navigator.of(context).push(
                    MaterialPageRoute(builder: (_) => ApplicationDetailScreen(store: widget.store, application: a)),
                  ),
                  child: Row(
                    children: [
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(a.appUid, style: const TextStyle(fontWeight: FontWeight.w800)),
                            Text(a.campaignTitle, style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w600)),
                            Text('${a.customerName} • ${a.customerMobile}', style: const TextStyle(fontSize: 12, color: AppColors.textMuted)),
                          ],
                        ),
                      ),
                      Column(
                        crossAxisAlignment: CrossAxisAlignment.end,
                        children: [
                          StatusBadge(status: a.status),
                          const SizedBox(height: 6),
                          Text('+${a.commissionSnapshot.toStringAsFixed(0)}', style: const TextStyle(fontWeight: FontWeight.w700, color: AppColors.emerald)),
                        ],
                      ),
                    ],
                  ),
                ),
              ),
            ),
        ],
      ),
    );
  }
}

class ApplicationDetailScreen extends StatelessWidget {
  final AgentStore store;
  final ApplicationRecord application;

  const ApplicationDetailScreen({
    super.key,
    required this.store,
    required this.application,
  });

  @override
  Widget build(BuildContext context) {
    final current = store.applications.firstWhere(
      (a) => a.id == application.id,
      orElse: () => application,
    );

    return GlassScaffold(
      appBar: AppBar(title: Text(current.appUid)),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          GlassCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Row(
                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                  children: [
                    Expanded(child: Text(current.campaignTitle, style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w800))),
                    StatusBadge(status: current.status),
                  ],
                ),
                const SizedBox(height: 10),
                Text('${current.customerName} • ${current.customerMobile}', style: const TextStyle(fontWeight: FontWeight.w600)),
                if (current.managerName != null) ...[
                  const SizedBox(height: 4),
                  Text('Assigned Manager: ${current.managerName}', style: const TextStyle(color: AppColors.blue, fontSize: 13)),
                ],
                const SizedBox(height: 4),
                Text('Commission: ${current.commissionSnapshot.toStringAsFixed(2)}', style: const TextStyle(color: AppColors.emerald, fontWeight: FontWeight.w700)),
                const SizedBox(height: 10),
                OutlinedButton.icon(
                  onPressed: () => Navigator.of(context).push(
                    MaterialPageRoute(
                      builder: (_) => ApplicationChatScreen(store: store, application: current),
                    ),
                  ),
                  icon: const Icon(Icons.chat_bubble_outline_rounded, size: 18),
                  label: const Text('Open Processing Chat'),
                ),
              ],
            ),
          ),
          if (current.status == 'Verification Pending' && current.providerOtpEnabled) ...[
            const SizedBox(height: 12),
            GradientButton(
              label: 'Enter Provider OTP',
              icon: Icons.verified_user_rounded,
              onPressed: () => showDialog(
                context: context,
                builder: (_) => ProviderOtpDialog(store: store, application: current),
              ),
            ),
          ],
          const SizedBox(height: 14),
          GlassCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Text('Submitted Fields', style: TextStyle(fontWeight: FontWeight.w700, fontSize: 15)),
                const SizedBox(height: 8),
                if (current.formData.isEmpty)
                  const Text('No custom fields', style: TextStyle(color: AppColors.textMuted))
                else
                  ...current.formData.entries.map(
                    (e) => Padding(
                      padding: const EdgeInsets.symmetric(vertical: 4),
                      child: Row(
                        mainAxisAlignment: MainAxisAlignment.spaceBetween,
                        children: [
                          Text(e.key, style: const TextStyle(color: AppColors.textMuted, fontSize: 13)),
                          Text('${e.value}', style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 13)),
                        ],
                      ),
                    ),
                  ),
                if (current.documents.isNotEmpty) ...[
                  const Divider(height: 20),
                  const Text('Documents', style: TextStyle(fontWeight: FontWeight.w700, fontSize: 14)),
                  const SizedBox(height: 6),
                  ...current.documents.map(
                    (d) => ListTile(
                      dense: true,
                      contentPadding: EdgeInsets.zero,
                      leading: const Icon(Icons.description_outlined, color: AppColors.blue),
                      title: Text(d.originalName),
                      subtitle: Text(d.fieldKey),
                    ),
                  ),
                ],
              ],
            ),
          ),
          const SizedBox(height: 14),
          GlassCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Text('Status Timeline', style: TextStyle(fontWeight: FontWeight.w700, fontSize: 15)),
                const SizedBox(height: 10),
                if (current.history.isEmpty)
                  const Text('Submitted to processing queue', style: TextStyle(color: AppColors.textMuted))
                else
                  ...current.history.map(
                    (h) => Padding(
                      padding: const EdgeInsets.only(bottom: 10),
                      child: Row(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          const Icon(Icons.fiber_manual_record, size: 11, color: AppColors.blue),
                          const SizedBox(width: 8),
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(h.toStatus, style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 13.5)),
                                if (h.note != null && h.note!.isNotEmpty)
                                  Text(h.note!, style: const TextStyle(fontSize: 12.5, color: AppColors.textMuted)),
                                Text('${h.actorName ?? 'System'} • ${h.createdAt}', style: const TextStyle(fontSize: 11.5, color: AppColors.textMuted)),
                              ],
                            ),
                          ),
                        ],
                      ),
                    ),
                  ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
