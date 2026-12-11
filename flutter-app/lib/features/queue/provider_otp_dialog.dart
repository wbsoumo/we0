import 'package:flutter/material.dart';
import '../../core/theme/app_theme.dart';
import '../../core/widgets/glass_card.dart';
import '../../data/models/application_record.dart';
import '../../state/agent_store.dart';

class ProviderOtpDialog extends StatefulWidget {
  final AgentStore store;
  final ApplicationRecord application;

  const ProviderOtpDialog({
    super.key,
    required this.store,
    required this.application,
  });

  @override
  State<ProviderOtpDialog> createState() => _ProviderOtpDialogState();
}

class _ProviderOtpDialogState extends State<ProviderOtpDialog> {
  final _otpCtrl = TextEditingController();
  bool _submitting = false;
  String? _error;

  @override
  void dispose() {
    _otpCtrl.dispose();
    super.dispose();
  }

  Future<void> _verify() async {
    final otp = _otpCtrl.text.trim();
    if (otp.length < 4) {
      setState(() => _error = 'Enter a valid numeric OTP (4–8 digits).');
      return;
    }
    setState(() {
      _submitting = true;
      _error = null;
    });
    try {
      final updated = await widget.store.confirmProviderOtp(widget.application.id, otp);
      if (mounted) Navigator.of(context).pop(updated);
    } catch (e) {
      setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(20)),
      title: const Text('Provider OTP Verification', style: TextStyle(fontWeight: FontWeight.w800, fontSize: 18)),
      content: SingleChildScrollView(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
          Text(
            '${widget.application.appUid} • ${widget.application.customerName}',
            style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 13.5),
          ),
          if (widget.application.providerRef != null) ...[
            const SizedBox(height: 4),
            Text(
              'Session: ${widget.application.providerRef}',
              style: const TextStyle(fontSize: 12, color: AppColors.textMuted),
            ),
          ],
          const SizedBox(height: 14),
          TextField(
            controller: _otpCtrl,
            keyboardType: TextInputType.number,
            decoration: const InputDecoration(
              labelText: 'Customer OTP',
              prefixIcon: Icon(Icons.verified_user_outlined),
            ),
          ),
          if (_error != null) ...[
            const SizedBox(height: 8),
            Text(_error!, style: const TextStyle(color: AppColors.rose, fontSize: 12.5)),
          ],
          ],
        ),
      ),
      actions: [
        TextButton(onPressed: _submitting ? null : () => Navigator.of(context).pop(), child: const Text('Cancel')),
        SizedBox(
          width: 150,
          child: GradientButton(
            label: 'Verify OTP',
            loading: _submitting,
            onPressed: _verify,
          ),
        ),
      ],
    );
  }
}
