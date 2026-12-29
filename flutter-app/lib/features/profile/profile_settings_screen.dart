import 'package:flutter/material.dart';
import '../../core/notifications/fcm_service.dart';
import '../../core/theme/app_theme.dart';
import '../../core/utils/app_feedback.dart';
import '../../core/widgets/glass_card.dart';
import '../../state/agent_store.dart';
import '../notifications/notifications_screen.dart';
import '../queue/application_history_screen.dart';

class ProfileSettingsScreen extends StatefulWidget {
  final AgentStore store;
  const ProfileSettingsScreen({super.key, required this.store});

  @override
  State<ProfileSettingsScreen> createState() => _ProfileSettingsScreenState();
}

class _ProfileSettingsScreenState extends State<ProfileSettingsScreen> {
  late final TextEditingController _nameCtrl;
  late final TextEditingController _emailCtrl;
  late final TextEditingController _urlCtrl;
  bool _saving = false;
  bool _overlayGranted = true;

  @override
  void initState() {
    super.initState();
    _nameCtrl = TextEditingController(text: widget.store.user?.fullName ?? '');
    _emailCtrl = TextEditingController(text: widget.store.user?.email ?? '');
    _urlCtrl = TextEditingController(text: widget.store.baseUrl);
    _checkOverlay();
  }

  Future<void> _checkOverlay() async {
    final ok = await FcmService.instance.canDrawOverlays();
    if (mounted) setState(() => _overlayGranted = ok);
  }

  @override
  void dispose() {
    _nameCtrl.dispose();
    _emailCtrl.dispose();
    _urlCtrl.dispose();
    super.dispose();
  }

  Future<void> _saveProfile() async {
    if (_saving) return;
    setState(() => _saving = true);
    try {
      await widget.store.updateProfile(
        _nameCtrl.text.trim(),
        _emailCtrl.text.trim().isEmpty ? null : _emailCtrl.text.trim(),
      );
      if (mounted) {
        AppToast.show(context, 'Profile updated', isSuccess: true);
      }
    } catch (e) {
      if (mounted) {
        AppToast.show(context, 'Error: $e', isError: true);
      }
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  Future<void> _saveBackend() async {
    await widget.store.updateBackendConfig(
      usePreview: widget.store.previewMode,
      url: _urlCtrl.text,
    );
    _urlCtrl.text = widget.store.baseUrl;
    if (!widget.store.previewMode) {
      await widget.store.refreshAll();
    }
    if (mounted) {
      AppToast.show(
        context,
        'Endpoint set to ${widget.store.baseUrl}',
        isSuccess: true,
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    final user = widget.store.user;
    return ListView(
      padding: const EdgeInsets.fromLTRB(16, 8, 16, 24),
      children: [
        const Text(
          'Profile & Settings',
          style: TextStyle(fontSize: 22, fontWeight: FontWeight.w800),
        ),
        const SizedBox(height: 12),
        GlassCard(
          child: Row(
            children: [
              CircleAvatar(
                radius: 28,
                backgroundColor: AppColors.blue.withValues(alpha: 0.14),
                child: Text(
                  (user?.fullName.isNotEmpty == true ? user!.fullName[0] : 'A')
                      .toUpperCase(),
                  style: const TextStyle(
                    fontSize: 22,
                    fontWeight: FontWeight.w800,
                    color: AppColors.blue,
                  ),
                ),
              ),
              const SizedBox(width: 14),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      user?.fullName ?? 'Agent',
                      style: const TextStyle(
                        fontWeight: FontWeight.w800,
                        fontSize: 17,
                      ),
                    ),
                    if (user?.agentCode != null && user!.agentCode!.isNotEmpty)
                      Text(
                        'Agent ID: ${user.agentCode}',
                        style: const TextStyle(
                          color: AppColors.blue,
                          fontWeight: FontWeight.w700,
                          fontSize: 12.5,
                        ),
                      ),
                    Text(
                      user?.mobile ?? '',
                      style: const TextStyle(color: AppColors.textMuted),
                    ),
                  ],
                ),
              ),
              const StatusBadge(status: 'active'),
            ],
          ),
        ),
        const SizedBox(height: 14),
        GlassCard(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              const Text(
                'Account Details',
                style: TextStyle(fontWeight: FontWeight.w700, fontSize: 15),
              ),
              const SizedBox(height: 12),
              TextField(
                controller: _nameCtrl,
                decoration: const InputDecoration(labelText: 'Full Name'),
              ),
              const SizedBox(height: 10),
              TextField(
                controller: _emailCtrl,
                decoration: const InputDecoration(labelText: 'Email'),
              ),
              const SizedBox(height: 14),
              GradientButton(
                label: 'Save Profile',
                loading: _saving,
                onPressed: _saveProfile,
              ),
            ],
          ),
        ),
        const SizedBox(height: 14),
        SectionListGroup(
          children: [
            ListTile(
              leading: const Icon(Icons.history_rounded, color: AppColors.blue),
              title: const Text(
                'Application History',
                style: TextStyle(fontWeight: FontWeight.w600, fontSize: 14.5),
              ),
              trailing: const Icon(
                Icons.chevron_right_rounded,
                color: AppColors.textMuted,
              ),
              onTap: () {
                AppHaptics.tap();
                Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) =>
                        ApplicationHistoryScreen(store: widget.store),
                  ),
                );
              },
            ),
            ListTile(
              leading: const Icon(
                Icons.notifications_rounded,
                color: AppColors.violet,
              ),
              title: const Text(
                'Notifications',
                style: TextStyle(fontWeight: FontWeight.w600, fontSize: 14.5),
              ),
              trailing: const Icon(
                Icons.chevron_right_rounded,
                color: AppColors.textMuted,
              ),
              onTap: () {
                AppHaptics.tap();
                Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) => NotificationsScreen(store: widget.store),
                  ),
                );
              },
            ),
          ],
        ),
        const SizedBox(height: 14),
        GlassCard(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                mainAxisAlignment: MainAxisAlignment.spaceBetween,
                children: [
                  const Text(
                    'Live Pop-Up Alerts (Over Apps)',
                    style: TextStyle(fontWeight: FontWeight.w700, fontSize: 15),
                  ),
                  StatusBadge(status: _overlayGranted ? 'approved' : 'paused'),
                ],
              ),
              const SizedBox(height: 6),
              const Text(
                'Allows Uber-style bottom campaign pop-ups above the navbar even when app is closed.',
                style: TextStyle(color: AppColors.textMuted, fontSize: 12),
              ),
              const SizedBox(height: 12),
              Row(
                children: [
                  if (!_overlayGranted) ...[
                    Expanded(
                      child: FilledButton.icon(
                        onPressed: () async {
                          await FcmService.instance.requestOverlayPermission();
                          await Future.delayed(const Duration(seconds: 1));
                          await _checkOverlay();
                        },
                        icon: const Icon(Icons.layers_rounded, size: 17),
                        label: const Text('Enable Appear on Top'),
                      ),
                    ),
                    const SizedBox(width: 8),
                  ],
                  Expanded(
                    child: OutlinedButton.icon(
                      onPressed: () async {
                        await FcmService.instance.testBackgroundOverlay(
                          deepLink: widget.store.campaigns.isNotEmpty
                              ? 'pulseflow://campaign/${widget.store.campaigns.first.id}/form'
                              : 'pulseflow://campaign/1/form',
                        );
                      },
                      icon: const Icon(
                        Icons.notifications_active_rounded,
                        size: 17,
                      ),
                      label: const Text('Test Pop-Up & Bell'),
                    ),
                  ),
                ],
              ),
            ],
          ),
        ),
        const SizedBox(height: 14),
        GlassCard(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              const Text(
                'Backend Integration',
                style: TextStyle(fontWeight: FontWeight.w700, fontSize: 15),
              ),
              const SizedBox(height: 8),
              SwitchListTile(
                contentPadding: EdgeInsets.zero,
                title: Text(
                  widget.store.previewMode
                      ? 'Preview Mode (Sample Data)'
                      : 'Live Backend Mode',
                ),
                value: widget.store.previewMode,
                onChanged: (v) async {
                  await widget.store.updateBackendConfig(
                    usePreview: v,
                    url: _urlCtrl.text,
                  );
                  await widget.store.refreshAll();
                },
              ),
              TextField(
                controller: _urlCtrl,
                decoration: const InputDecoration(labelText: 'API Base URL'),
              ),
              const SizedBox(height: 10),
              SizedBox(
                width: double.infinity,
                child: OutlinedButton(
                  onPressed: _saveBackend,
                  child: const Text('Apply Endpoint'),
                ),
              ),
            ],
          ),
        ),
        const SizedBox(height: 18),
        OutlinedButton.icon(
          onPressed: () {
            AppHaptics.impact();
            widget.store.logout();
          },
          style: OutlinedButton.styleFrom(
            foregroundColor: AppColors.rose,
            side: const BorderSide(color: AppColors.rose),
            minimumSize: const Size.fromHeight(48),
            shape: RoundedRectangleBorder(
              borderRadius: BorderRadius.circular(12),
            ),
          ),
          icon: const Icon(Icons.logout_rounded),
          label: const Text(
            'Sign Out',
            style: TextStyle(fontWeight: FontWeight.w700),
          ),
        ),
      ],
    );
  }
}
