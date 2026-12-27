import 'package:flutter/material.dart';
import '../../core/theme/app_theme.dart';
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
  late final TextEditingController _urlCtrl;

  bool _otpSent = false;
  bool _loading = false;
  bool _showConfig = false;
  String? _otpHint;
  String? _error;

  @override
  void initState() {
    super.initState();
    _urlCtrl = TextEditingController(text: widget.store.baseUrl);
  }

  @override
  void dispose() {
    _mobileCtrl.dispose();
    _otpCtrl.dispose();
    _urlCtrl.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      if (!_otpSent) {
        final mobile = _mobileCtrl.text.trim();
        if (mobile.length < 3) throw Exception('Enter a valid Agent ID or mobile number.');
        final hint = await widget.store.requestOtp(mobile);
        setState(() {
          _otpSent = true;
          _otpHint = hint;
        });
      } else {
        await widget.store.verifyOtp(_mobileCtrl.text.trim(), _otpCtrl.text.trim());
      }
    } catch (e) {
      setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final preview = widget.store.previewMode;
    return GlassScaffold(
      body: SafeArea(
        child: Center(
          child: SingleChildScrollView(
            padding: const EdgeInsets.all(22),
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 440),
              child: GlassCard(
                padding: const EdgeInsets.all(24),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Row(
                      children: [
                        Container(
                          width: 46,
                          height: 46,
                          decoration: BoxDecoration(
                            gradient: AppColors.primaryGradient,
                            borderRadius: BorderRadius.circular(14),
                          ),
                          child: const Icon(Icons.bolt_rounded, color: Colors.white),
                        ),
                        const SizedBox(width: 12),
                        const Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text('Agent Sign In', style: TextStyle(fontSize: 20, fontWeight: FontWeight.w800)),
                              Text('Registered Agent ID / Mobile + OTP', style: TextStyle(fontSize: 13, color: AppColors.textMuted)),
                            ],
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: 22),
                    TextField(
                      controller: _mobileCtrl,
                      enabled: !_otpSent && !_loading,
                      keyboardType: TextInputType.text,
                      textCapitalization: TextCapitalization.characters,
                      decoration: const InputDecoration(
                        labelText: 'Registered Agent ID or Mobile',
                        hintText: 'e.g. AG0001 or 9876543210',
                        prefixIcon: Icon(Icons.badge_outlined),
                      ),
                    ),
                    if (_otpSent) ...[
                      const SizedBox(height: 14),
                      TextField(
                        controller: _otpCtrl,
                        enabled: !_loading,
                        keyboardType: TextInputType.number,
                        decoration: const InputDecoration(
                          labelText: '6-Digit OTP',
                          prefixIcon: Icon(Icons.lock_outline_rounded),
                        ),
                      ),
                    ],
                    if (_otpHint != null) ...[
                      const SizedBox(height: 10),
                      Container(
                        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
                        decoration: BoxDecoration(
                          color: AppColors.blue.withValues(alpha: 0.08),
                          borderRadius: BorderRadius.circular(10),
                        ),
                        child: Text(
                          'Preview / Sandbox OTP: $_otpHint',
                          style: const TextStyle(color: AppColors.blue, fontWeight: FontWeight.w600, fontSize: 13),
                        ),
                      ),
                    ],
                    if (_error != null) ...[
                      const SizedBox(height: 10),
                      Text(_error!, style: const TextStyle(color: AppColors.rose, fontSize: 13, fontWeight: FontWeight.w500)),
                    ],
                    const SizedBox(height: 18),
                    GradientButton(
                      label: _otpSent ? 'Verify & Continue' : 'Send OTP',
                      icon: _otpSent ? Icons.verified_user_rounded : Icons.sms_rounded,
                      loading: _loading,
                      onPressed: _submit,
                    ),
                    if (_otpSent)
                      Align(
                        alignment: Alignment.centerRight,
                        child: TextButton(
                          onPressed: () => setState(() {
                            _otpSent = false;
                            _otpCtrl.clear();
                            _otpHint = null;
                          }),
                          child: const Text('Change Number'),
                        ),
                      ),
                    const Divider(height: 28),
                    Row(
                      mainAxisAlignment: MainAxisAlignment.spaceBetween,
                      children: [
                        Text(preview ? 'Preview Mode' : 'Live Backend API', style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w600)),
                        Switch(
                          value: preview,
                          onChanged: (val) => widget.store.updateBackendConfig(usePreview: val, url: _urlCtrl.text),
                        ),
                      ],
                    ),
                    Align(
                      alignment: Alignment.centerLeft,
                      child: TextButton.icon(
                        onPressed: () => setState(() => _showConfig = !_showConfig),
                        icon: const Icon(Icons.settings_ethernet_rounded, size: 18),
                        label: Text(_showConfig ? 'Hide API Endpoint' : 'API Endpoint'),
                      ),
                    ),
                    if (_showConfig) ...[
                      TextField(
                        controller: _urlCtrl,
                        decoration: const InputDecoration(labelText: 'Backend API Base URL'),
                      ),
                      const SizedBox(height: 8),
                      OutlinedButton(
                        onPressed: () {
                          widget.store.updateBackendConfig(usePreview: widget.store.previewMode, url: _urlCtrl.text);
                          ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text('API endpoint updated')));
                        },
                        child: const Text('Save Endpoint'),
                      ),
                    ],
                  ],
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}
