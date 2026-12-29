import 'package:flutter/material.dart';
import '../../core/theme/app_theme.dart';
import '../../core/utils/app_feedback.dart';
import '../../core/widgets/glass_card.dart';
import '../../state/agent_store.dart';

class WithdrawalRequestSheet extends StatefulWidget {
  final AgentStore store;
  const WithdrawalRequestSheet({super.key, required this.store});

  @override
  State<WithdrawalRequestSheet> createState() => _WithdrawalRequestSheetState();
}

class _WithdrawalRequestSheetState extends State<WithdrawalRequestSheet> {
  final _amountCtrl = TextEditingController();
  final _accountCtrl = TextEditingController();
  String _method = 'bank_transfer';
  bool _busy = false;
  String? _error;

  @override
  void dispose() {
    _amountCtrl.dispose();
    _accountCtrl.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (_busy) return;
    final amount = double.tryParse(_amountCtrl.text.trim()) ?? 0.0;
    final account = _accountCtrl.text.trim();
    if (amount <= 0 || account.isEmpty) {
      AppHaptics.error();
      setState(() => _error = 'Enter a valid amount and payout account.');
      return;
    }

    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await widget.store.requestWithdrawal(amount, _method, account);
      AppHaptics.success();
      if (mounted) Navigator.of(context).pop(true);
    } catch (e) {
      AppHaptics.error();
      setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final avail = widget.store.walletSummary?.availableBalance ?? 0.0;
    return SingleChildScrollView(
      padding: EdgeInsets.fromLTRB(
        20,
        20,
        20,
        MediaQuery.of(context).viewInsets.bottom + 24,
      ),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          const Text(
            'Request Withdrawal',
            style: TextStyle(fontSize: 19, fontWeight: FontWeight.w800),
          ),
          const SizedBox(height: 4),
          Text(
            'Available: ${avail.toStringAsFixed(2)}',
            style: const TextStyle(
              color: AppColors.emerald,
              fontWeight: FontWeight.w700,
            ),
          ),
          const SizedBox(height: 16),
          DropdownButtonFormField<String>(
            initialValue: _method,
            decoration: const InputDecoration(labelText: 'Payout Method'),
            items: const [
              DropdownMenuItem(
                value: 'bank_transfer',
                child: Text('Bank Transfer (NEFT / IMPS)'),
              ),
              DropdownMenuItem(value: 'upi', child: Text('UPI Transfer')),
            ],
            onChanged: (v) => setState(() => _method = v ?? 'bank_transfer'),
          ),
          const SizedBox(height: 12),
          TextField(
            controller: _amountCtrl,
            keyboardType: const TextInputType.numberWithOptions(decimal: true),
            decoration: const InputDecoration(labelText: 'Amount'),
          ),
          const SizedBox(height: 12),
          TextField(
            controller: _accountCtrl,
            decoration: InputDecoration(
              labelText: _method == 'upi' ? 'UPI ID' : 'Bank Account & IFSC',
            ),
          ),
          if (_error != null) ...[
            const SizedBox(height: 8),
            Text(
              _error!,
              style: const TextStyle(color: AppColors.rose, fontSize: 12.5),
            ),
          ],
          const SizedBox(height: 16),
          GradientButton(
            label: 'Submit Withdrawal',
            icon: Icons.payments_rounded,
            loading: _busy,
            onPressed: _submit,
          ),
        ],
      ),
    );
  }
}
