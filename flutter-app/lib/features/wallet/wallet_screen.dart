import 'package:flutter/material.dart';
import '../../core/theme/app_theme.dart';
import '../../core/utils/app_feedback.dart';
import '../../core/widgets/glass_card.dart';
import '../../state/agent_store.dart';
import 'withdrawal_request_sheet.dart';

class WalletScreen extends StatefulWidget {
  final AgentStore store;
  const WalletScreen({super.key, required this.store});

  @override
  State<WalletScreen> createState() => _WalletScreenState();
}

class _WalletScreenState extends State<WalletScreen> {
  String _txFilter = 'all';

  Future<void> _openWithdraw() async {
    AppHaptics.tap();
    final submitted = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      builder: (_) => WithdrawalRequestSheet(store: widget.store),
    );
    if (submitted == true && mounted) {
      AppToast.show(context, 'Withdrawal request submitted', isSuccess: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final summary = widget.store.walletSummary;
    final txs = widget.store.transactions
        .where((t) => _txFilter == 'all' || t.txType == _txFilter)
        .toList();
    final withdrawals = widget.store.withdrawals;

    final curCode = summary?.currency ?? 'INR';
    return RefreshIndicator(
      onRefresh: () async {
        AppHaptics.tap();
        await widget.store.refreshAll();
      },
      child: ListView(
        padding: const EdgeInsets.fromLTRB(16, 12, 16, 24),
        children: [
          const Text(
            'Wallet & Earnings',
            style: TextStyle(
              fontSize: 21,
              fontWeight: FontWeight.w800,
              letterSpacing: -0.4,
            ),
          ),
          const SizedBox(height: 12),
          if (widget.store.errorMessage != null) ...[
            ErrorBannerCard(
              message: widget.store.errorMessage!,
              onRetry: () => widget.store.refreshAll(),
            ),
            const SizedBox(height: 12),
          ],
          GlassCard(
            gradient: AppColors.fintechGradient,
            padding: const EdgeInsets.all(20),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Text(
                  'Available Balance',
                  style: TextStyle(
                    color: Colors.white70,
                    fontSize: 12.5,
                    fontWeight: FontWeight.w600,
                  ),
                ),
                const SizedBox(height: 6),
                Text(
                  '$curCode ${(summary?.availableBalance ?? 0).toStringAsFixed(2)}',
                  style: AppTypography.tabular.copyWith(
                    color: Colors.white,
                    fontSize: 28,
                    fontWeight: FontWeight.w800,
                    letterSpacing: -0.6,
                  ),
                ),
                const SizedBox(height: 14),
                Row(
                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                  children: [
                    _BalanceCol(
                      'Credits',
                      '$curCode ${(summary?.totalCredits ?? 0).toStringAsFixed(2)}',
                    ),
                    _BalanceCol(
                      'Debits',
                      '$curCode ${(summary?.totalDebits ?? 0).toStringAsFixed(2)}',
                    ),
                    _BalanceCol(
                      'Pending',
                      '$curCode ${(summary?.pendingWithdrawals ?? 0).toStringAsFixed(2)}',
                    ),
                  ],
                ),
                const SizedBox(height: 16),
                SizedBox(
                  width: double.infinity,
                  child: ElevatedButton.icon(
                    onPressed: _openWithdraw,
                    style: ElevatedButton.styleFrom(
                      backgroundColor: Colors.white,
                      foregroundColor: AppColors.blueDark,
                      padding: const EdgeInsets.symmetric(vertical: 12),
                      shape: RoundedRectangleBorder(
                        borderRadius: BorderRadius.circular(11),
                      ),
                    ),
                    icon: const Icon(Icons.arrow_upward_rounded, size: 18),
                    label: const Text(
                      'Withdraw Funds',
                      style: TextStyle(fontWeight: FontWeight.w700),
                    ),
                  ),
                ),
              ],
            ),
          ),
          const SizedBox(height: 20),

          const SectionHeader(title: 'Withdrawal Requests'),
          const SizedBox(height: 8),
          if (withdrawals.isEmpty)
            const EmptyStateView(
              icon: Icons.payments_rounded,
              title: 'No withdrawal requests',
            )
          else
            SectionListGroup(
              children: withdrawals.map((w) {
                return InkWell(
                  onTap: () => showDialog<void>(
                    context: context,
                    builder: (dCtx) => AlertDialog(
                      title: Text('Withdrawal ${w.requestUid}'),
                      content: Column(
                        mainAxisSize: MainAxisSize.min,
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            '$curCode ${w.amount.toStringAsFixed(2)}',
                            style: AppTypography.tabular.copyWith(
                              fontSize: 20,
                              fontWeight: FontWeight.w800,
                              color: AppColors.blue,
                            ),
                          ),
                          const SizedBox(height: 10),
                          StatusBadge(status: w.status),
                          const SizedBox(height: 10),
                          Text('Method: ${w.payoutMethod}'),
                          Text('Account: ${w.payoutAccount}'),
                          if (w.paymentReference != null &&
                              w.paymentReference!.isNotEmpty)
                            Text('Payment Ref: ${w.paymentReference}'),
                          Text('Requested: ${w.createdAt}'),
                        ],
                      ),
                      actions: [
                        TextButton(
                          onPressed: () => Navigator.of(dCtx).pop(),
                          child: const Text('Close'),
                        ),
                      ],
                    ),
                  ),
                  child: Padding(
                    padding: const EdgeInsets.all(14),
                    child: Row(
                      mainAxisAlignment: MainAxisAlignment.spaceBetween,
                      children: [
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text(
                                w.requestUid,
                                style: AppTypography.tabular.copyWith(
                                  fontWeight: FontWeight.w700,
                                  fontSize: 13.5,
                                ),
                              ),
                              Text(
                                '${w.payoutMethod} • ${w.payoutAccount}',
                                style: const TextStyle(
                                  fontSize: 12,
                                  color: AppColors.textMuted,
                                ),
                              ),
                              if (w.paymentReference != null)
                                Text(
                                  'Ref: ${w.paymentReference}',
                                  style: AppTypography.tabular.copyWith(
                                    fontSize: 11.5,
                                    color: AppColors.blue,
                                  ),
                                ),
                            ],
                          ),
                        ),
                        const SizedBox(width: 8),
                        Column(
                          crossAxisAlignment: CrossAxisAlignment.end,
                          children: [
                            Text(
                              '$curCode ${w.amount.toStringAsFixed(2)}',
                              style: AppTypography.tabular.copyWith(
                                fontWeight: FontWeight.w700,
                              ),
                            ),
                            const SizedBox(height: 4),
                            StatusBadge(status: w.status),
                          ],
                        ),
                      ],
                    ),
                  ),
                );
              }).toList(),
            ),
          const SizedBox(height: 20),

          Wrap(
            alignment: WrapAlignment.spaceBetween,
            crossAxisAlignment: WrapCrossAlignment.center,
            spacing: 8,
            runSpacing: 8,
            children: [
              const Text(
                'Transactions',
                style: TextStyle(
                  fontSize: 15.5,
                  fontWeight: FontWeight.w700,
                  letterSpacing: -0.2,
                ),
              ),
              SegmentedButton<String>(
                segments: const [
                  ButtonSegment(value: 'all', label: Text('All')),
                  ButtonSegment(value: 'credit', label: Text('In')),
                  ButtonSegment(value: 'debit', label: Text('Out')),
                ],
                selected: {_txFilter},
                onSelectionChanged: (s) {
                  AppHaptics.tap();
                  setState(() => _txFilter = s.first);
                },
              ),
            ],
          ),
          const SizedBox(height: 10),
          if (txs.isEmpty)
            const EmptyStateView(
              icon: Icons.receipt_long_rounded,
              title: 'No transactions yet',
            )
          else
            SectionListGroup(
              children: txs.map((t) {
                final isCredit = t.txType == 'credit';
                return Padding(
                  padding: const EdgeInsets.symmetric(
                    horizontal: 14,
                    vertical: 12,
                  ),
                  child: Row(
                    children: [
                      Container(
                        width: 36,
                        height: 36,
                        decoration: BoxDecoration(
                          color: (isCredit ? AppColors.emerald : AppColors.rose)
                              .withValues(alpha: 0.10),
                          borderRadius: BorderRadius.circular(10),
                        ),
                        child: Icon(
                          isCredit
                              ? Icons.south_west_rounded
                              : Icons.north_east_rounded,
                          color: isCredit ? AppColors.emerald : AppColors.rose,
                          size: 18,
                        ),
                      ),
                      const SizedBox(width: 12),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              t.description,
                              style: const TextStyle(
                                fontWeight: FontWeight.w600,
                                fontSize: 13.5,
                              ),
                            ),
                            Text(
                              '${t.referenceId} • ${t.createdAt}',
                              style: AppTypography.tabular.copyWith(
                                fontSize: 11.5,
                                color: AppColors.textMuted,
                              ),
                            ),
                          ],
                        ),
                      ),
                      const SizedBox(width: 8),
                      Text(
                        '${isCredit ? '+' : '-'}$curCode ${t.amount.toStringAsFixed(2)}',
                        style: AppTypography.tabular.copyWith(
                          fontWeight: FontWeight.w700,
                          color: isCredit ? AppColors.emerald : AppColors.rose,
                        ),
                      ),
                    ],
                  ),
                );
              }).toList(),
            ),
        ],
      ),
    );
  }
}

class _BalanceCol extends StatelessWidget {
  final String label;
  final String val;
  const _BalanceCol(this.label, this.val);

  @override
  Widget build(BuildContext context) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(
          label,
          style: const TextStyle(color: Colors.white70, fontSize: 11),
        ),
        const SizedBox(height: 2),
        Text(
          val,
          style: AppTypography.tabular.copyWith(
            color: Colors.white,
            fontWeight: FontWeight.w700,
            fontSize: 14,
          ),
        ),
      ],
    );
  }
}
