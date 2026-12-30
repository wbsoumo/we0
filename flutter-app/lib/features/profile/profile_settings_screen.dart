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
  bool _saving = false;
  bool _overlayGranted = true;

  @override
  void initState() {
    super.initState();
    _nameCtrl = TextEditingController(text: widget.store.user?.fullName ?? '');
    _emailCtrl = TextEditingController(text: widget.store.user?.email ?? '');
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
    super.dispose();
  }

  Future<void> _saveProfile() async {
    if (_saving) return;
    final name = _nameCtrl.text.trim();
    final email = _emailCtrl.text.trim();
    if (name.length < 2) {
      AppToast.show(context, 'Enter your full name.', isError: true);
      return;
    }
    if (email.isNotEmpty &&
        !RegExp(r'^[^@\s]+@[^@\s]+\.[^@\s]+$').hasMatch(email)) {
      AppToast.show(context, 'Enter a valid email address.', isError: true);
      return;
    }
    setState(() => _saving = true);
    try {
      await widget.store.updateProfile(
        name,
        email.isEmpty ? null : email,
      );
      if (mounted) {
        AppToast.show(context, 'Profile updated', isSuccess: true);
      }
    } catch (e) {
      if (mounted) {
        AppToast.show(
          context,
          e.toString().replaceFirst('Exception: ', ''),
          isError: true,
        );
      }
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  Future<void> _confirmLogout() async {
    AppHaptics.impact();
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('Sign Out?'),
        content: const Text(
          'You will need to verify OTP again next time you sign in.',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(ctx).pop(false),
            child: const Text('Cancel'),
          ),
          FilledButton(
            style: FilledButton.styleFrom(backgroundColor: AppColors.rose),
            onPressed: () => Navigator.of(ctx).pop(true),
            child: const Text('Sign Out'),
          ),
        ],
      ),
    );
    if (ok == true) {
      await widget.store.logout();
    }
  }

  String _accountStatusLabel(String raw) {
    return switch (raw.toLowerCase()) {
      'inactive' => 'Account is Inactive',
      'suspended' => 'Account is Suspended',
      _ => 'Account is Active',
    };
  }

  @override
  Widget build(BuildContext context) {
    final user = widget.store.user;
    final statusRaw = user?.status ?? 'active';
    final statusLabel = _accountStatusLabel(statusRaw);
    final apps = widget.store.applications;
    final approvedCount = apps
        .where((a) => a.status == 'Approved' || a.status == 'Completed')
        .length;
    final wallet = widget.store.walletSummary;

    return RefreshIndicator(
      onRefresh: () async {
        AppHaptics.tap();
        await widget.store.refreshAll();
        await _checkOverlay();
      },
      child: ListView(
        padding: const EdgeInsets.fromLTRB(16, 8, 16, 28),
      children: [
        const Text(
          'Profile & Settings',
          style: TextStyle(fontSize: 22, fontWeight: FontWeight.w800),
        ),
        const SizedBox(height: 12),
        GlassCard(
          accentColor: AppColors.blue,
          child: Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              CircleAvatar(
                radius: 26,
                backgroundColor: AppColors.blue.withValues(alpha: 0.14),
                child: Text(
                  (user?.fullName.isNotEmpty == true ? user!.fullName[0] : 'A')
                      .toUpperCase(),
                  style: const TextStyle(
                    fontSize: 21,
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
                    const SizedBox(height: 2),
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
                      style: const TextStyle(
                        color: AppColors.textMuted,
                        fontSize: 13,
                      ),
                    ),
                    const SizedBox(height: 8),
                    StatusBadge(status: statusLabel),
                  ],
                ),
              ),
            ],
          ),
        ),
        const SizedBox(height: 14),

        // Short Dashboard Summary Cards in Profile
        const Text(
          'Account Overview',
          style: TextStyle(
            fontWeight: FontWeight.w700,
            fontSize: 15,
            color: AppColors.textPrimary,
          ),
        ),
        const SizedBox(height: 8),
        Row(
          children: [
            Expanded(
              child: _ProfileStatCard(
                label: 'Available Balance',
                value:
                    '${wallet?.currency ?? 'INR'} ${(wallet?.availableBalance ?? 0).toStringAsFixed(0)}',
                icon: Icons.account_balance_wallet_rounded,
                color: AppColors.emerald,
              ),
            ),
            const SizedBox(width: 10),
            Expanded(
              child: _ProfileStatCard(
                label: 'Total Submitted',
                value: '${apps.length}',
                icon: Icons.assignment_turned_in_rounded,
                color: AppColors.blue,
              ),
            ),
          ],
        ),
        const SizedBox(height: 10),
        Row(
          children: [
            Expanded(
              child: _ProfileStatCard(
                label: 'Approved Leads',
                value: '$approvedCount',
                icon: Icons.verified_rounded,
                color: AppColors.violet,
              ),
            ),
            const SizedBox(width: 10),
            Expanded(
              child: _ProfileStatCard(
                label: 'Unread Alerts',
                value: '${widget.store.unreadNotificationCount}',
                icon: Icons.notifications_active_rounded,
                color: AppColors.amber,
              ),
            ),
          ],
        ),
        const SizedBox(height: 16),

        // Shortcut Cards
        const Text(
          'Quick Shortcuts',
          style: TextStyle(
            fontWeight: FontWeight.w700,
            fontSize: 15,
            color: AppColors.textPrimary,
          ),
        ),
        const SizedBox(height: 8),
        GlassCard(
          padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 13),
          onTap: () {
            AppHaptics.tap();
            Navigator.of(context).push(
              MaterialPageRoute(
                builder: (_) => ApplicationHistoryScreen(store: widget.store),
              ),
            );
          },
          child: Row(
            children: [
              Container(
                width: 40,
                height: 40,
                decoration: BoxDecoration(
                  color: AppColors.blue.withValues(alpha: 0.10),
                  borderRadius: BorderRadius.circular(11),
                ),
                child: const Icon(
                  Icons.history_rounded,
                  color: AppColors.blue,
                  size: 20,
                ),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Text(
                      'Application History',
                      style: TextStyle(
                        fontWeight: FontWeight.w700,
                        fontSize: 14.5,
                      ),
                    ),
                    Text(
                      '${apps.length} lead(s) recorded',
                      style: const TextStyle(
                        color: AppColors.textMuted,
                        fontSize: 12,
                      ),
                    ),
                  ],
                ),
              ),
              const Icon(
                Icons.chevron_right_rounded,
                color: AppColors.textMuted,
              ),
            ],
          ),
        ),
        const SizedBox(height: 10),
        GlassCard(
          padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 13),
          onTap: () {
            AppHaptics.tap();
            Navigator.of(context).push(
              MaterialPageRoute(
                builder: (_) => NotificationsScreen(store: widget.store),
              ),
            );
          },
          child: Row(
            children: [
              Container(
                width: 40,
                height: 40,
                decoration: BoxDecoration(
                  color: AppColors.violet.withValues(alpha: 0.10),
                  borderRadius: BorderRadius.circular(11),
                ),
                child: const Icon(
                  Icons.notifications_rounded,
                  color: AppColors.violet,
                  size: 20,
                ),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Text(
                      'Notifications',
                      style: TextStyle(
                        fontWeight: FontWeight.w700,
                        fontSize: 14.5,
                      ),
                    ),
                    Text(
                      widget.store.unreadNotificationCount > 0
                          ? '${widget.store.unreadNotificationCount} unread alert(s)'
                          : 'All caught up',
                      style: const TextStyle(
                        color: AppColors.textMuted,
                        fontSize: 12,
                      ),
                    ),
                  ],
                ),
              ),
              const Icon(
                Icons.chevron_right_rounded,
                color: AppColors.textMuted,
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
        GlassCard(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  const Expanded(
                    child: Text(
                      'Live Pop-Up Alerts (Over Apps)',
                      style: TextStyle(
                        fontWeight: FontWeight.w700,
                        fontSize: 15,
                      ),
                    ),
                  ),
                  const SizedBox(width: 8),
                  StatusBadge(
                    status: _overlayGranted ? 'active' : 'paused',
                  ),
                ],
              ),
              const SizedBox(height: 6),
              const Text(
                'Show live campaign alerts above other apps.',
                style: TextStyle(color: AppColors.textMuted, fontSize: 12),
              ),
              const SizedBox(height: 12),
              if (!_overlayGranted)
                SizedBox(
                  width: double.infinity,
                  child: FilledButton.icon(
                    onPressed: () async {
                      AppHaptics.tap();
                      await FcmService.instance.requestOverlayPermission();
                      await Future.delayed(const Duration(seconds: 1));
                      await _checkOverlay();
                    },
                    icon: const Icon(Icons.layers_rounded, size: 17),
                    label: const Text('Enable Appear on Top'),
                  ),
                )
              else
                SizedBox(
                  width: double.infinity,
                  child: OutlinedButton.icon(
                    onPressed: () {
                      AppHaptics.success();
                      AppToast.show(
                        context,
                        'Live push & haptic alerts active',
                        isSuccess: true,
                      );
                    },
                    icon: const Icon(Icons.notifications_active_rounded, size: 18),
                    label: const Text('Alert Status: Active'),
                  ),
                ),
            ],
          ),
        ),
        const SizedBox(height: 18),
        OutlinedButton.icon(
          onPressed: _confirmLogout,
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
        const SizedBox(height: 14),
        const Center(
          child: Text(
            'PulseFlow Agent • com.pulseflow.in',
            style: TextStyle(fontSize: 11.5, color: AppColors.textMuted),
          ),
        ),
      ],
    ),
    );
  }
}

class _ProfileStatCard extends StatelessWidget {
  final String label;
  final String value;
  final IconData icon;
  final Color color;

  const _ProfileStatCard({
    required this.label,
    required this.value,
    required this.icon,
    required this.color,
  });

  @override
  Widget build(BuildContext context) {
    return GlassCard(
      accentColor: color,
      padding: const EdgeInsets.all(14),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Container(
                width: 32,
                height: 32,
                decoration: BoxDecoration(
                  color: color,
                  borderRadius: BorderRadius.circular(9),
                  boxShadow: [
                    BoxShadow(
                      color: color.withValues(alpha: 0.28),
                      blurRadius: 7,
                      offset: const Offset(0, 3),
                    ),
                  ],
                ),
                child: Icon(icon, size: 16, color: Colors.white),
              ),
              const SizedBox(width: 8),
              Expanded(
                child: Text(
                  label,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(
                    fontSize: 11.5,
                    fontWeight: FontWeight.w600,
                    color: AppColors.textMuted,
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: 10),
          Text(
            value,
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            style: AppTypography.tabular.copyWith(
              fontSize: 18,
              fontWeight: FontWeight.w800,
              color: AppColors.textPrimary,
            ),
          ),
        ],
      ),
    );
  }
}
