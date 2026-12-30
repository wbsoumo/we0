import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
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
  final _upiCtrl = TextEditingController();
  final _bankAccCtrl = TextEditingController();
  final _ifscCtrl = TextEditingController();
  String _method = 'bank_transfer';
  bool _busy = false;
  String? _error;

  @override
  void dispose() {
    _amountCtrl.dispose();
    _upiCtrl.dispose();
    _bankAccCtrl.dispose();
    _ifscCtrl.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (_busy) return;
    final amount = double.tryParse(_amountCtrl.text.trim()) ?? 0.0;
    final avail = widget.store.walletSummary?.availableBalance ?? 0.0;
    if (amount <= 0) {
      AppHaptics.error();
      setState(() => _error = 'Enter a valid payout amount.');
      return;
    }
    if (avail > 0 && amount > avail) {
      AppHaptics.error();
      setState(() => _error = 'Amount exceeds your available balance.');
      return;
    }

    String accountPayload;
    if (_method == 'upi') {
      final upi = _upiCtrl.text.trim();
      if (!RegExp(r'^[\w.-]{2,}@[A-Za-z0-9.-]{2,}$').hasMatch(upi)) {
        AppHaptics.error();
        setState(() => _error = 'Enter a valid UPI ID (e.g. name@bank).');
        return;
      }
      accountPayload = upi;
    } else {
      final acc = _bankAccCtrl.text.trim().replaceAll(RegExp(r'\s+'), '');
      final ifsc = _ifscCtrl.text.trim().toUpperCase();
      if (!RegExp(r'^\d{6,20}$').hasMatch(acc)) {
        AppHaptics.error();
        setState(() => _error = 'Enter a valid 6–20 digit Bank Account Number.');
        return;
      }
      if (!RegExp(r'^[A-Z]{4}0[A-Z0-9]{6}$').hasMatch(ifsc)) {
        AppHaptics.error();
        setState(() => _error = 'Enter valid 11-char IFSC (e.g. HDFC0001234).');
        return;
      }
      accountPayload = 'A/C $acc • IFSC $ifsc';
    }

    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await widget.store.requestWithdrawal(amount, _method, accountPayload);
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
    final summary = widget.store.walletSummary;
    final avail = summary?.availableBalance ?? 0.0;
    final cur = summary?.currency ?? 'INR';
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
            'Available: $cur ${avail.toStringAsFixed(2)}',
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
            decoration: InputDecoration(labelText: 'Amount ($cur)'),
          ),
          const SizedBox(height: 8),
          Wrap(
            spacing: 8,
            runSpacing: 6,
            children: [
              for (final preset in [500.0, 1000.0])
                if (avail >= preset)
                  ActionChip(
                    label: Text('$cur ${preset.toStringAsFixed(0)}'),
                    onPressed: () {
                      AppHaptics.tap();
                      _amountCtrl.text = preset.toStringAsFixed(0);
                    },
                  ),
              if (avail > 0)
                ActionChip(
                  label: const Text('Max'),
                  onPressed: () {
                    AppHaptics.tap();
                    _amountCtrl.text = avail.toStringAsFixed(2);
                  },
                ),
            ],
          ),
          const SizedBox(height: 12),
          if (_method == 'upi')
            TextField(
              controller: _upiCtrl,
              keyboardType: TextInputType.emailAddress,
              decoration: const InputDecoration(
                labelText: 'UPI ID',
                hintText: 'agent@okaxis',
              ),
            )
          else ...[
            TextField(
              controller: _bankAccCtrl,
              keyboardType: TextInputType.number,
              inputFormatters: [FilteringTextInputFormatter.digitsOnly],
              decoration: const InputDecoration(
                labelText: 'Bank Account Number',
              ),
            ),
            const SizedBox(height: 12),
            TextField(
              controller: _ifscCtrl,
              textCapitalization: TextCapitalization.characters,
              maxLength: 11,
              decoration: const InputDecoration(
                labelText: 'IFSC Code',
                hintText: 'HDFC0001234',
                counterText: '',
              ),
            ),
          ],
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
