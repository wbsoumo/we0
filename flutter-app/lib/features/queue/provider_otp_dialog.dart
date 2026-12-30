import 'package:flutter/material.dart';
import '../../core/theme/app_theme.dart';
import '../../core/utils/app_feedback.dart';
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
    if (_submitting) return;
    final otp = _otpCtrl.text.trim();
    if (otp.length < 4) {
      AppHaptics.error();
      setState(() => _error = 'Enter a valid numeric OTP (4–8 digits).');
      return;
    }
    setState(() {
      _submitting = true;
      _error = null;
    });
    try {
      final updated = await widget.store.confirmProviderOtp(
        widget.application.id,
        otp,
      );
      AppHaptics.success();
      if (mounted) Navigator.of(context).pop(updated);
    } catch (e) {
      AppHaptics.error();
      setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(20)),
      title: const Text(
        'Provider OTP Verification',
        style: TextStyle(fontWeight: FontWeight.w800, fontSize: 18),
      ),
      content: SingleChildScrollView(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              '${widget.application.appUid} • ${widget.application.customerName}',
              style: const TextStyle(
                fontWeight: FontWeight.w600,
                fontSize: 13.5,
              ),
            ),
            if (widget.application.providerRef != null) ...[
              const SizedBox(height: 4),
              Text(
                'Session: ${widget.application.providerRef}',
                style: const TextStyle(
                  fontSize: 12,
                  color: AppColors.textMuted,
                ),
              ),
            ],
            const SizedBox(height: 14),
            TextField(
              controller: _otpCtrl,
              keyboardType: TextInputType.number,
              decoration: const InputDecoration(
                labelText: 'Customer OTP',
                prefixIcon: Icon(Icons.verified_user_rounded),
              ),
            ),
            if (_error != null) ...[
              const SizedBox(height: 8),
              Text(
                _error!,
                style: const TextStyle(color: AppColors.rose, fontSize: 12.5),
              ),
            ],
          ],
        ),
      ),
      actions: [
        TextButton(
          onPressed: _submitting ? null : () => Navigator.of(context).pop(),
          child: const Text('Cancel'),
        ),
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

class CustomerOtpRequestDialog extends StatefulWidget {
  final AgentStore store;
  final ApplicationRecord application;
  final OtpRequestItem request;
  final bool isWrongRetry;
  final String? wrongReason;

  const CustomerOtpRequestDialog({
    super.key,
    required this.store,
    required this.application,
    required this.request,
    this.isWrongRetry = false,
    this.wrongReason,
  });

  @override
  State<CustomerOtpRequestDialog> createState() =>
      _CustomerOtpRequestDialogState();
}

class _CustomerOtpRequestDialogState extends State<CustomerOtpRequestDialog> {
  final _otpCtrl = TextEditingController();
  bool _submitting = false;
  String? _error;

  @override
  void dispose() {
    _otpCtrl.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (_submitting) return;
    final otp = _otpCtrl.text.trim();
    if (otp.length < 4 || otp.length > 10) {
      AppHaptics.error();
      setState(() => _error = 'Enter a valid 4–10 character OTP.');
      return;
    }
    setState(() {
      _submitting = true;
      _error = null;
    });
    try {
      final updated = await widget.store.submitOtpRequest(
        widget.application.id,
        widget.request.id,
        otp,
      );
      AppHaptics.success();
      if (mounted) Navigator.of(context).pop(updated);
    } catch (e) {
      AppHaptics.error();
      setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final managerLabel =
        widget.request.requestedByName ??
        widget.application.managerName ??
        'Processing Manager';
    return AlertDialog(
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(22)),
      title: Row(
        children: [
          Icon(
            widget.isWrongRetry
                ? Icons.warning_amber_rounded
                : Icons.pin_rounded,
            color: widget.isWrongRetry ? AppColors.rose : AppColors.blue,
          ),
          const SizedBox(width: 8),
          Expanded(
            child: Text(
              widget.isWrongRetry
                  ? 'Incorrect OTP — Re-enter OTP'
                  : (widget.request.sequenceNo > 1
                        ? 'New OTP #${widget.request.sequenceNo} Required'
                        : 'OTP Requested'),
              style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 17),
            ),
          ),
        ],
      ),
      content: SingleChildScrollView(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Container(
              width: double.infinity,
              margin: const EdgeInsets.only(bottom: 12),
              padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
              decoration: BoxDecoration(
                color: (widget.isWrongRetry ? AppColors.rose : AppColors.blue)
                    .withValues(alpha: 0.1),
                borderRadius: BorderRadius.circular(12),
                border: Border.all(
                  color: (widget.isWrongRetry ? AppColors.rose : AppColors.blue)
                      .withValues(alpha: 0.35),
                ),
              ),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    widget.request.purposeLabel,
                    style: TextStyle(
                      color: widget.isWrongRetry
                          ? AppColors.rose
                          : AppColors.blue,
                      fontSize: 15,
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                  const SizedBox(height: 3),
                  Text(
                    widget.isWrongRetry
                        ? 'Previous OTP was incorrect${widget.wrongReason != null && widget.wrongReason!.isNotEmpty ? ': ${widget.wrongReason}' : '.'} Re-enter the same OTP type below.'
                        : 'Request #${widget.request.sequenceNo} (${widget.request.requestUid})',
                    style: TextStyle(
                      color: widget.isWrongRetry
                          ? AppColors.rose
                          : AppColors.textSecondary,
                      fontSize: 12,
                      fontWeight: FontWeight.w600,
                    ),
                  ),
                ],
              ),
            ),
            Container(
              width: double.infinity,
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(
                color: const Color(0xFFF8FAFC),
                borderRadius: BorderRadius.circular(12),
                border: Border.all(color: const Color(0xFFE2E8F0)),
              ),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    'Project: ${widget.application.campaignTitle}',
                    style: const TextStyle(
                      fontWeight: FontWeight.w700,
                      fontSize: 13.5,
                    ),
                  ),
                  const SizedBox(height: 3),
                  Text(
                    'Customer: ${widget.application.customerName}',
                    style: const TextStyle(
                      fontWeight: FontWeight.w600,
                      fontSize: 13,
                    ),
                  ),
                  const SizedBox(height: 3),
                  Text(
                    'Manager: $managerLabel',
                    style: const TextStyle(
                      color: AppColors.textMuted,
                      fontSize: 12,
                    ),
                  ),
                ],
              ),
            ),
            const SizedBox(height: 14),
            TextField(
              controller: _otpCtrl,
              keyboardType: TextInputType.number,
              autofocus: true,
              decoration: InputDecoration(
                labelText: widget.isWrongRetry
                    ? 'Re-enter ${widget.request.purposeLabel}'
                    : 'Enter ${widget.request.purposeLabel}',
                prefixIcon: const Icon(Icons.lock_clock_rounded),
              ),
            ),
            if (_error != null) ...[
              const SizedBox(height: 8),
              Text(
                _error!,
                style: const TextStyle(color: AppColors.rose, fontSize: 12.5),
              ),
            ],
          ],
        ),
      ),
      actions: [
        TextButton(
          onPressed: _submitting ? null : () => Navigator.of(context).pop(),
          child: const Text('Later'),
        ),
        SizedBox(
          width: 150,
          child: GradientButton(
            label: 'Submit OTP',
            loading: _submitting,
            onPressed: _submit,
          ),
        ),
      ],
    );
  }
}
