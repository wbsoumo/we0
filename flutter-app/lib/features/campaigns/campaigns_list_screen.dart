import 'package:flutter/material.dart';
import '../../core/theme/app_theme.dart';
import '../../core/utils/app_feedback.dart';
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
    final publicCount = all
        .where((c) => !c.canSubmitLeads && c.agentAccessStatus != 'pending')
        .length;
    final pendingCount = all
        .where((c) => c.agentAccessStatus == 'pending')
        .length;

    final categories = [
      'All',
      ...{for (final c in all) c.category},
    ];
    final filtered = all.where((c) {
      final matchesTab = switch (_offerTab) {
        'approved' => c.canSubmitLeads,
        'public' => !c.canSubmitLeads && c.agentAccessStatus != 'pending',
        'pending' => c.agentAccessStatus == 'pending',
        _ => true,
      };
      final matchesCat = _category == 'All' || c.category == _category;
      final matchesQuery =
          _search.isEmpty ||
          c.title.toLowerCase().contains(_search.toLowerCase()) ||
          c.category.toLowerCase().contains(_search.toLowerCase());
      return matchesTab && matchesCat && matchesQuery;
    }).toList();

    return RefreshIndicator(
      onRefresh: () async {
        AppHaptics.tap();
        await widget.store.refreshAll();
      },
      child: ListView(
        padding: const EdgeInsets.fromLTRB(16, 12, 16, 24),
        children: [
          const Text(
            'Campaign Offers',
            style: TextStyle(
              fontSize: 21,
              fontWeight: FontWeight.w800,
              letterSpacing: -0.4,
            ),
          ),
          const SizedBox(height: 10),
          SingleChildScrollView(
            scrollDirection: Axis.horizontal,
            child: Row(
              children: [
                _FilterPill(
                  'All (${all.length})',
                  _offerTab == 'all',
                  () => setState(() => _offerTab = 'all'),
                ),
                const SizedBox(width: 8),
                _FilterPill(
                  'Approved ($approvedCount)',
                  _offerTab == 'approved',
                  () => setState(() => _offerTab = 'approved'),
                ),
                const SizedBox(width: 8),
                _FilterPill(
                  'Public ($publicCount)',
                  _offerTab == 'public',
                  () => setState(() => _offerTab = 'public'),
                ),
                const SizedBox(width: 8),
                _FilterPill(
                  'Pending ($pendingCount)',
                  _offerTab == 'pending',
                  () => setState(() => _offerTab = 'pending'),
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
          const SizedBox(height: 10),
          SingleChildScrollView(
            scrollDirection: Axis.horizontal,
            child: Row(
              children: categories.map((cat) {
                return Padding(
                  padding: const EdgeInsets.only(right: 8),
                  child: ChoiceChip(
                    label: Text(cat),
                    selected: _category == cat,
                    onSelected: (_) {
                      AppHaptics.tap();
                      setState(() => _category = cat);
                    },
                  ),
                );
              }).toList(),
            ),
          ),
          const SizedBox(height: 14),
          if (widget.store.errorMessage != null) ...[
            ErrorBannerCard(
              message: widget.store.errorMessage!,
              onRetry: () => widget.store.refreshAll(),
            ),
            const SizedBox(height: 12),
          ],
          if (widget.store.loading && all.isEmpty)
            const Center(
              child: Padding(
                padding: EdgeInsets.all(36),
                child: CircularProgressIndicator(),
              ),
            )
          else if (filtered.isEmpty)
            EmptyStateView(
              icon: Icons.search_off_rounded,
              title: 'No matching campaigns',
              actionLabel: 'Refresh',
              onAction: () => widget.store.refreshAll(),
            )
          else
            SectionListGroup(
              children: filtered.map((c) {
                final badgeStatus =
                    c.visibility == 'need_approval' &&
                        c.agentAccessStatus != 'approved'
                    ? (c.agentAccessStatus == 'pending'
                          ? 'pending'
                          : 'need_approval')
                    : c.visibility;
                final ctaLabel = c.canSubmitLeads
                    ? 'Join Queue'
                    : (c.agentAccessStatus == 'pending'
                          ? 'Requested'
                          : 'Request Offer');
                final ctaColor = c.canSubmitLeads
                    ? AppColors.emerald
                    : (c.agentAccessStatus == 'pending'
                          ? AppColors.amber
                          : AppColors.blue);

                return InkWell(
                  onTap: () {
                    AppHaptics.tap();
                    widget.onOpenDetails(c);
                  },
                  child: Padding(
                    padding: const EdgeInsets.all(14),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Row(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Container(
                              width: 40,
                              height: 40,
                              decoration: BoxDecoration(
                                color: AppColors.blue.withValues(alpha: 0.10),
                                borderRadius: BorderRadius.circular(10),
                              ),
                              child: const Icon(
                                Icons.campaign_rounded,
                                color: AppColors.blue,
                                size: 20,
                              ),
                            ),
                            const SizedBox(width: 12),
                            Expanded(
                              child: Column(
                                crossAxisAlignment: CrossAxisAlignment.start,
                                children: [
                                  Text(
                                    c.title,
                                    style: const TextStyle(
                                      fontWeight: FontWeight.w700,
                                      fontSize: 15,
                                    ),
                                  ),
                                  const SizedBox(height: 2),
                                  Text(
                                    '${c.category} • ${c.fields.length} fields',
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
                                StatusBadge(status: badgeStatus),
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
                              'Payout: ${c.commissionAmount.toStringAsFixed(2)}',
                              style: AppTypography.tabular.copyWith(
                                fontWeight: FontWeight.w700,
                                color: AppColors.emerald,
                                fontSize: 13.5,
                              ),
                            ),
                            Row(
                              children: [
                                if (c.providerOtpEnabled) ...[
                                  Container(
                                    margin: const EdgeInsets.only(right: 6),
                                    padding: const EdgeInsets.symmetric(
                                      horizontal: 8,
                                      vertical: 3,
                                    ),
                                    decoration: BoxDecoration(
                                      color: AppColors.surfaceSubtle,
                                      borderRadius: BorderRadius.circular(999),
                                      border: Border.all(
                                        color: AppColors.border,
                                      ),
                                    ),
                                    child: const Text(
                                      'OTP',
                                      style: TextStyle(
                                        fontSize: 10.5,
                                        fontWeight: FontWeight.w700,
                                        color: AppColors.textSecondary,
                                      ),
                                    ),
                                  ),
                                ],
                                Container(
                                  margin: const EdgeInsets.only(right: 6),
                                  padding: const EdgeInsets.symmetric(
                                    horizontal: 9,
                                    vertical: 3,
                                  ),
                                  decoration: BoxDecoration(
                                    color: ctaColor.withValues(alpha: 0.10),
                                    borderRadius: BorderRadius.circular(999),
                                  ),
                                  child: Text(
                                    ctaLabel,
                                    style: TextStyle(
                                      fontSize: 11,
                                      fontWeight: FontWeight.w700,
                                      color: ctaColor,
                                    ),
                                  ),
                                ),
                                const Icon(
                                  Icons.chevron_right_rounded,
                                  size: 18,
                                  color: AppColors.textMuted,
                                ),
                              ],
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
    );
  }
}

class _FilterPill extends StatelessWidget {
  final String label;
  final bool selected;
  final VoidCallback onTap;

  const _FilterPill(this.label, this.selected, this.onTap);

  @override
  Widget build(BuildContext context) {
    return ChoiceChip(
      label: Text(label),
      selected: selected,
      onSelected: (_) {
        AppHaptics.tap();
        onTap();
      },
    );
  }
}
