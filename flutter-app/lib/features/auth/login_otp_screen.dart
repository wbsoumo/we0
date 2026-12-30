import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import '../../core/theme/app_theme.dart';
import '../../core/utils/app_feedback.dart';
import '../../core/widgets/glass_card.dart';
import '../../state/agent_store.dart';

class LoginOtpScreen extends StatefulWidget {
  final AgentStore store;
  const LoginOtpScreen({super.key, required this.store});

  @override
  State<LoginOtpScreen> createState() => _LoginOtpScreenState();
}

class _LoginOtpScreenState extends State<LoginOtpScreen> {
  final _mobileCtrl = TextEditingController();
  final _otpCtrl = TextEditingController();

  bool _otpSent = false;
  bool _loading = false;
  String? _otpHint;
  String? _error;

  @override
  void dispose() {
    _mobileCtrl.dispose();
    _otpCtrl.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (_loading) return;
    FocusScope.of(context).unfocus();
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      if (!_otpSent) {
        final rawId = _mobileCtrl.text.trim();
        final mobile = RegExp(r'^[A-Za-z]').hasMatch(rawId)
            ? rawId.toUpperCase()
            : rawId;
        if (mobile.length < 3) {
          throw Exception('Enter a valid Agent ID or mobile number.');
        }
        final hint = await widget.store.requestOtp(mobile);
        AppHaptics.success();
        if (mounted) {
          setState(() {
            _otpSent = true;
            _otpHint = hint;
          });
        }
      } else {
        final rawId = _mobileCtrl.text.trim();
        final identifier = RegExp(r'^[A-Za-z]').hasMatch(rawId)
            ? rawId.toUpperCase()
            : rawId;
        await widget.store.verifyOtp(
          identifier,
          _otpCtrl.text.trim(),
        );
        AppHaptics.success();
      }
    } catch (e) {
      AppHaptics.error();
      if (mounted) {
        setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
      }
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final notice = widget.store.sessionNotice;

    return GlassScaffold(
      body: SafeArea(
        child: Center(
          child: SingleChildScrollView(
            padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 24),
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 420),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                mainAxisSize: MainAxisSize.min,
                children: [
                  Row(
                    children: [
                      Container(
                        width: 44,
                        height: 44,
                        decoration: BoxDecoration(
                          gradient: AppColors.fintechGradient,
                          borderRadius: BorderRadius.circular(12),
                        ),
                        child: const Icon(
                          Icons.bolt_rounded,
                          color: Colors.white,
                          size: 24,
                        ),
                      ),
                      const SizedBox(width: 12),
                      const Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              'Agent Sign In',
                              style: TextStyle(
                                fontSize: 21,
                                fontWeight: FontWeight.w800,
                                letterSpacing: -0.4,
                              ),
                            ),
                            Text(
                              'Agent ID or Mobile + OTP',
                              style: TextStyle(
                                fontSize: 13,
                                color: AppColors.textMuted,
                              ),
                            ),
                          ],
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 20),
                  if (notice != null && notice.isNotEmpty) ...[
                    ErrorBannerCard(
                      message: notice,
                      onRetry: () =>
                          setState(() => widget.store.sessionNotice = null),
                    ),
                    const SizedBox(height: 14),
                  ],
                  GlassCard(
                    padding: const EdgeInsets.all(20),
                    elevated: true,
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        TextField(
                          controller: _mobileCtrl,
                          enabled: !_otpSent && !_loading,
                          keyboardType: TextInputType.text,
                          textCapitalization: TextCapitalization.none,
                          autocorrect: false,
                          textInputAction: TextInputAction.done,
                          onSubmitted: (_) => _otpSent ? null : _submit(),
                          decoration: const InputDecoration(
                            labelText: 'Registered Agent ID or Mobile',
                            hintText: 'AG0001 or 9876543210',
                            prefixIcon: Icon(Icons.badge_rounded),
                          ),
                        ),
                        if (_otpSent) ...[
                          const SizedBox(height: 14),
                          TextField(
                            controller: _otpCtrl,
                            enabled: !_loading,
                            keyboardType: TextInputType.number,
                            maxLength: 6,
                            autofillHints: const [AutofillHints.oneTimeCode],
                            inputFormatters: [
                              FilteringTextInputFormatter.digitsOnly,
                            ],
                            textInputAction: TextInputAction.done,
                            onSubmitted: (_) => _submit(),
                            decoration: const InputDecoration(
                              labelText: '6-Digit OTP',
                              counterText: '',
                              prefixIcon: Icon(Icons.lock_rounded),
                            ),
                          ),
                        ],
                        if (_otpHint != null) ...[
                          const SizedBox(height: 12),
                          Container(
                            padding: const EdgeInsets.symmetric(
                              horizontal: 12,
                              vertical: 9,
                            ),
                            decoration: BoxDecoration(
                              color: AppColors.blue.withValues(alpha: 0.08),
                              borderRadius: BorderRadius.circular(10),
                              border: Border.all(
                                color: AppColors.blue.withValues(alpha: 0.2),
                              ),
                            ),
                            child: Text(
                              'Verification OTP: $_otpHint',
                              style: AppTypography.tabular.copyWith(
                                color: AppColors.blue,
                                fontWeight: FontWeight.w700,
                                fontSize: 13,
                              ),
                            ),
                          ),
                        ],
                        if (_error != null) ...[
                          const SizedBox(height: 12),
                          Text(
                            _error!,
                            style: const TextStyle(
                              color: AppColors.rose,
                              fontSize: 12.5,
                              fontWeight: FontWeight.w600,
                            ),
                          ),
                        ],
                        const SizedBox(height: 18),
                        GradientButton(
                          label: _otpSent ? 'Verify & Continue' : 'Send OTP',
                          icon: _otpSent
                              ? Icons.verified_user_rounded
                              : Icons.sms_rounded,
                          loading: _loading,
                          onPressed: _submit,
                        ),
                        if (_otpSent)
                          Align(
                            alignment: Alignment.centerRight,
                            child: TextButton(
                              onPressed: _loading
                                  ? null
                                  : () {
                                      AppHaptics.tap();
                                      setState(() {
                                        _otpSent = false;
                                        _otpCtrl.clear();
                                        _otpHint = null;
                                        _error = null;
                                      });
                                    },
                              child: const Text('Change Number'),
                            ),
                          ),
                      ],
                    ),
                  ),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}
