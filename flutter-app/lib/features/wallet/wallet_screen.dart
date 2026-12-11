import 'package:flutter/material.dart';
import '../../core/theme/app_theme.dart';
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
    final submitted = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      backgroundColor: Colors.white,
      shape: const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(24))),
      builder: (_) => WithdrawalRequestSheet(store: widget.store),
    );
    if (submitted == true && mounted) {
      ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text('Withdrawal request submitted')));
    }
  }

  @override
  Widget build(BuildContext context) {
    final summary = widget.store.walletSummary;
    final txs = widget.store.transactions.where((t) => _txFilter == 'all' || t.txType == _txFilter).toList();
    final withdrawals = widget.store.withdrawals;

    return RefreshIndicator(
      onRefresh: () => widget.store.refreshAll(),
      child: ListView(
        padding: const EdgeInsets.fromLTRB(16, 8, 16, 24),
        children: [
          const Text('Wallet & Earnings', style: TextStyle(fontSize: 22, fontWeight: FontWeight.w800)),
          const SizedBox(height: 12),
          GlassCard(
            gradient: AppColors.fintechGradient,
            padding: const EdgeInsets.all(20),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Text('Available Balance', style: TextStyle(color: Colors.white70, fontSize: 13)),
                const SizedBox(height: 6),
                Text(
                  '${summary?.currency ?? 'INR'} ${(summary?.availableBalance ?? 0).toStringAsFixed(2)}',
                  style: const TextStyle(color: Colors.white, fontSize: 30, fontWeight: FontWeight.w800),
                ),
                const SizedBox(height: 14),
                Row(
                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                  children: [
                    _BalanceCol('Credits', (summary?.totalCredits ?? 0).toStringAsFixed(2)),
                    _BalanceCol('Debits', (summary?.totalDebits ?? 0).toStringAsFixed(2)),
                    _BalanceCol('Pending', (summary?.pendingWithdrawals ?? 0).toStringAsFixed(2)),
                  ],
                ),
                const SizedBox(height: 16),
                SizedBox(
                  width: double.infinity,
                  child: ElevatedButton.icon(
                    onPressed: _openWithdraw,
                    style: ElevatedButton.styleFrom(
                      backgroundColor: Colors.white,
                      foregroundColor: AppColors.blue,
                      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                    ),
                    icon: const Icon(Icons.arrow_upward_rounded, size: 18),
                    label: const Text('Withdraw Funds', style: TextStyle(fontWeight: FontWeight.w700)),
                  ),
                ),
              ],
            ),
          ),
          const SizedBox(height: 18),

          const Text('Withdrawal Requests', style: TextStyle(fontSize: 16, fontWeight: FontWeight.w800)),
          const SizedBox(height: 8),
          if (withdrawals.isEmpty)
            const GlassCard(child: EmptyStateView(icon: Icons.payments_outlined, title: 'No withdrawal requests'))
          else
            ...withdrawals.map(
              (w) => Padding(
                padding: const EdgeInsets.only(bottom: 10),
                child: GlassCard(
                  child: Row(
                    mainAxisAlignment: MainAxisAlignment.spaceBetween,
                    children: [
                      Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(w.requestUid, style: const TextStyle(fontWeight: FontWeight.w800)),
                          Text('${w.payoutMethod} • ${w.payoutAccount}', style: const TextStyle(fontSize: 12.5, color: AppColors.textMuted)),
                          if (w.paymentReference != null)
                            Text('Ref: ${w.paymentReference}', style: const TextStyle(fontSize: 11.5, color: AppColors.blue)),
                        ],
                      ),
                      Column(
                        crossAxisAlignment: CrossAxisAlignment.end,
                        children: [
                          Text(w.amount.toStringAsFixed(2), style: const TextStyle(fontWeight: FontWeight.w800)),
                          const SizedBox(height: 4),
                          StatusBadge(status: w.status),
                        ],
                      ),
                    ],
                  ),
                ),
              ),
            ),
          const SizedBox(height: 16),

          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: [
              const Text('Transactions', style: TextStyle(fontSize: 16, fontWeight: FontWeight.w800)),
              SegmentedButton<String>(
                segments: const [
                  ButtonSegment(value: 'all', label: Text('All')),
                  ButtonSegment(value: 'credit', label: Text('In')),
                  ButtonSegment(value: 'debit', label: Text('Out')),
                ],
                selected: {_txFilter},
                onSelectionChanged: (s) => setState(() => _txFilter = s.first),
              ),
            ],
          ),
          const SizedBox(height: 10),
          if (txs.isEmpty)
            const GlassCard(child: EmptyStateView(icon: Icons.receipt_long_rounded, title: 'No transactions yet'))
          else
            ...txs.map(
              (t) => Padding(
                padding: const EdgeInsets.only(bottom: 8),
                child: GlassCard(
                  child: Row(
                    children: [
                      Container(
                        width: 38,
                        height: 38,
                        decoration: BoxDecoration(
                          color: (t.txType == 'credit' ? AppColors.emerald : AppColors.rose).withValues(alpha: 0.12),
                          borderRadius: BorderRadius.circular(10),
                        ),
                        child: Icon(
                          t.txType == 'credit' ? Icons.south_west_rounded : Icons.north_east_rounded,
                          color: t.txType == 'credit' ? AppColors.emerald : AppColors.rose,
                          size: 18,
                        ),
                      ),
                      const SizedBox(width: 12),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(t.description, style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 13.5)),
                            Text('${t.referenceId} • ${t.createdAt}', style: const TextStyle(fontSize: 11.5, color: AppColors.textMuted)),
                          ],
                        ),
                      ),
                      Text(
                        '${t.txType == 'credit' ? '+' : '-'}${t.amount.toStringAsFixed(2)}',
                        style: TextStyle(
                          fontWeight: FontWeight.w800,
                          color: t.txType == 'credit' ? AppColors.emerald : AppColors.rose,
                        ),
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

class _BalanceCol extends StatelessWidget {
  final String label;
  final String val;
  const _BalanceCol(this.label, this.val);

  @override
  Widget build(BuildContext context) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(label, style: const TextStyle(color: Colors.white70, fontSize: 11.5)),
        Text(val, style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w700, fontSize: 14)),
      ],
    );
  }
}
