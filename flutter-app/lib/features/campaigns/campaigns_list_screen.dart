import 'package:flutter/material.dart';
import '../../core/theme/app_theme.dart';
import '../../core/widgets/glass_card.dart';
import '../../data/models/campaign.dart';
import '../../state/agent_store.dart';

class CampaignsListScreen extends StatefulWidget {
  final AgentStore store;
  final ValueChanged<Campaign> onOpenDetails;

  const CampaignsListScreen({
    super.key,
    required this.store,
    required this.onOpenDetails,
  });

  @override
  State<CampaignsListScreen> createState() => _CampaignsListScreenState();
}

class _CampaignsListScreenState extends State<CampaignsListScreen> {
  String _search = '';
  String _category = 'All';
  String _offerTab = 'all'; // 'all' | 'approved' | 'public' | 'pending'

  @override
  Widget build(BuildContext context) {
    final all = widget.store.campaigns;
    final approvedCount = all.where((c) => c.canSubmitLeads).length;
    final publicCount = all.where((c) => !c.canSubmitLeads && c.agentAccessStatus != 'pending').length;
    final pendingCount = all.where((c) => c.agentAccessStatus == 'pending').length;

    final categories = ['All', ...{for (final c in all) c.category}];
    final filtered = all.where((c) {
      final matchesTab = switch (_offerTab) {
        'approved' => c.canSubmitLeads,
        'public' => !c.canSubmitLeads && c.agentAccessStatus != 'pending',
        'pending' => c.agentAccessStatus == 'pending',
        _ => true,
      };
      final matchesCat = _category == 'All' || c.category == _category;
      final matchesQuery = _search.isEmpty ||
          c.title.toLowerCase().contains(_search.toLowerCase()) ||
          c.category.toLowerCase().contains(_search.toLowerCase());
      return matchesTab && matchesCat && matchesQuery;
    }).toList();

    return RefreshIndicator(
      onRefresh: () => widget.store.refreshAll(),
      child: ListView(
        padding: const EdgeInsets.fromLTRB(16, 8, 16, 24),
        children: [
          const Text('Campaign Offers', style: TextStyle(fontSize: 22, fontWeight: FontWeight.w800)),
          const SizedBox(height: 10),
          SingleChildScrollView(
            scrollDirection: Axis.horizontal,
            child: Row(
              children: [
                ChoiceChip(
                  label: Text('All (${all.length})'),
                  selected: _offerTab == 'all',
                  onSelected: (_) => setState(() => _offerTab = 'all'),
                ),
                const SizedBox(width: 8),
                ChoiceChip(
                  label: Text('Approved ($approvedCount)'),
                  selected: _offerTab == 'approved',
                  onSelected: (_) => setState(() => _offerTab = 'approved'),
                ),
                const SizedBox(width: 8),
                ChoiceChip(
                  label: Text('Public ($publicCount)'),
                  selected: _offerTab == 'public',
                  onSelected: (_) => setState(() => _offerTab = 'public'),
                ),
                const SizedBox(width: 8),
                ChoiceChip(
                  label: Text('Pending ($pendingCount)'),
                  selected: _offerTab == 'pending',
                  onSelected: (_) => setState(() => _offerTab = 'pending'),
                ),
              ],
            ),
          ),
          const SizedBox(height: 10),
          TextField(
            onChanged: (v) => setState(() => _search = v.trim()),
            decoration: const InputDecoration(
              hintText: 'Search campaigns...',
              prefixIcon: Icon(Icons.search_rounded),
            ),
          ),
          const SizedBox(height: 12),
          SingleChildScrollView(
            scrollDirection: Axis.horizontal,
            child: Row(
              children: categories.map((cat) {
                final selected = _category == cat;
                return Padding(
                  padding: const EdgeInsets.only(right: 8),
                  child: ChoiceChip(
                    label: Text(cat),
                    selected: selected,
                    onSelected: (_) => setState(() => _category = cat),
                  ),
                );
              }).toList(),
            ),
          ),
          const SizedBox(height: 14),
          if (widget.store.errorMessage != null) ...[
            GlassCard(
              child: Row(
                children: [
                  const Icon(Icons.error_outline_rounded, color: AppColors.rose),
                  const SizedBox(width: 10),
                  Expanded(
                    child: Text(
                      widget.store.errorMessage!,
                      style: const TextStyle(color: AppColors.rose, fontSize: 12.5, fontWeight: FontWeight.w600),
                    ),
                  ),
                  TextButton(onPressed: () => widget.store.refreshAll(), child: const Text('Retry')),
                ],
              ),
            ),
            const SizedBox(height: 12),
          ],
          if (widget.store.loading && all.isEmpty)
            const Center(child: Padding(padding: EdgeInsets.all(32), child: CircularProgressIndicator()))
          else if (filtered.isEmpty)
            GlassCard(
              child: EmptyStateView(
                icon: Icons.search_off_rounded,
                title: 'No matching campaigns',
                actionLabel: 'Refresh',
                onAction: () => widget.store.refreshAll(),
              ),
            )
          else
            ...filtered.map(
              (c) => Padding(
                padding: const EdgeInsets.only(bottom: 12),
                child: GlassCard(
                  onTap: () => widget.onOpenDetails(c),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Row(
                        children: [
                          Container(
                            width: 44,
                            height: 44,
                            decoration: BoxDecoration(
                              gradient: AppColors.primaryGradient,
                              borderRadius: BorderRadius.circular(12),
                            ),
                            child: const Icon(Icons.campaign_rounded, color: Colors.white),
                          ),
                          const SizedBox(width: 12),
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(c.title, style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 15.5)),
                                Text(c.category, style: const TextStyle(fontSize: 12.5, color: AppColors.textMuted)),
                              ],
                            ),
                          ),
                          Column(
                            crossAxisAlignment: CrossAxisAlignment.end,
                            children: [
                              StatusBadge(
                                status: c.visibility == 'need_approval' && c.agentAccessStatus != 'approved'
                                    ? (c.agentAccessStatus == 'pending' ? 'pending' : 'need_approval')
                                    : c.visibility,
                              ),
                              if (!c.isLive) ...[
                                const SizedBox(height: 4),
                                StatusBadge(status: c.status),
                              ],
                            ],
                          ),
                        ],
                      ),
                      const SizedBox(height: 12),
                      Row(
                        mainAxisAlignment: MainAxisAlignment.spaceBetween,
                        children: [
                          Text(
                            'Commission: ${c.commissionAmount.toStringAsFixed(2)}',
                            style: const TextStyle(fontWeight: FontWeight.w700, color: AppColors.emerald),
                          ),
                          Row(
                            children: [
                              if (c.canSubmitLeads)
                                Container(
                                  margin: const EdgeInsets.only(right: 6),
                                  padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                                  decoration: BoxDecoration(
                                    color: AppColors.emerald.withValues(alpha: 0.14),
                                    borderRadius: BorderRadius.circular(999),
                                  ),
                                  child: const Text('Join Queue', style: TextStyle(fontSize: 11, fontWeight: FontWeight.w700, color: AppColors.emerald)),
                                )
                              else if (c.agentAccessStatus == 'pending')
                                Container(
                                  margin: const EdgeInsets.only(right: 6),
                                  padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                                  decoration: BoxDecoration(
                                    color: Colors.amber.withValues(alpha: 0.18),
                                    borderRadius: BorderRadius.circular(999),
                                  ),
                                  child: const Text('Requested', style: TextStyle(fontSize: 11, fontWeight: FontWeight.w700, color: Color(0xFFB45309))),
                                )
                              else
                                Container(
                                  margin: const EdgeInsets.only(right: 6),
                                  padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                                  decoration: BoxDecoration(
                                    color: AppColors.blue.withValues(alpha: 0.12),
                                    borderRadius: BorderRadius.circular(999),
                                  ),
                                  child: const Text('Request Offer', style: TextStyle(fontSize: 11, fontWeight: FontWeight.w700, color: AppColors.blue)),
                                ),
                              if (c.providerOtpEnabled)
                                Container(
                                  margin: const EdgeInsets.only(right: 6),
                                  padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
                                  decoration: BoxDecoration(
                                    color: AppColors.violet.withValues(alpha: 0.1),
                                    borderRadius: BorderRadius.circular(999),
                                  ),
                                  child: const Text('OTP', style: TextStyle(fontSize: 11, fontWeight: FontWeight.w700, color: AppColors.violet)),
                                ),
                              const Icon(Icons.arrow_forward_ios_rounded, size: 15, color: AppColors.textMuted),
                            ],
                          ),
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
