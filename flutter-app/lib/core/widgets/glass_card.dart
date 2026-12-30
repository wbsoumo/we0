import 'package:flutter/material.dart';
import '../theme/app_theme.dart';
import '../utils/app_feedback.dart';

class GlassScaffold extends StatelessWidget {
  final PreferredSizeWidget? appBar;
  final Widget body;
  final Widget? bottomNavigationBar;
  final Widget? floatingActionButton;

  const GlassScaffold({
    super.key,
    this.appBar,
    required this.body,
    this.bottomNavigationBar,
    this.floatingActionButton,
  });

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: AppColors.background,
      appBar: appBar,
      body: Stack(
        fit: StackFit.expand,
        children: [
          const DecoratedBox(
            decoration: BoxDecoration(gradient: AppColors.pageBackdrop),
          ),
          Positioned(
            top: -90,
            right: -60,
            child: IgnorePointer(
              child: Container(
                width: 240,
                height: 240,
                decoration: BoxDecoration(
                  shape: BoxShape.circle,
                  color: AppColors.blue.withValues(alpha: 0.08),
                ),
              ),
            ),
          ),
          Positioned(
            bottom: -100,
            left: -70,
            child: IgnorePointer(
              child: Container(
                width: 260,
                height: 260,
                decoration: BoxDecoration(
                  shape: BoxShape.circle,
                  color: AppColors.sky.withValues(alpha: 0.08),
                ),
              ),
            ),
          ),
          body,
        ],
      ),
      bottomNavigationBar: bottomNavigationBar,
      floatingActionButton: floatingActionButton,
    );
  }
}

/// Lightweight glassy SaaS card surface without expensive BackdropFilter jank.
class GlassCard extends StatelessWidget {
  final Widget child;
  final EdgeInsetsGeometry padding;
  final VoidCallback? onTap;
  final Gradient? gradient;
  final double radius;
  final Color? backgroundColor;
  final Color? accentColor;
  final bool elevated;

  const GlassCard({
    super.key,
    required this.child,
    this.padding = const EdgeInsets.all(16),
    this.onTap,
    this.gradient,
    this.radius = 16,
    this.backgroundColor,
    this.accentColor,
    this.elevated = false,
  });

  @override
  Widget build(BuildContext context) {
    final borderRadius = BorderRadius.circular(radius);
    final isHero = gradient != null;
    final tintBg = accentColor != null
        ? Color.alphaBlend(
            accentColor!.withValues(alpha: 0.045),
            Colors.white.withValues(alpha: 0.94),
          )
        : Colors.white.withValues(alpha: 0.93);

    return Material(
      color: Colors.transparent,
      borderRadius: borderRadius,
      child: InkWell(
        onTap: onTap == null
            ? null
            : () {
                AppHaptics.tap();
                onTap!();
              },
        borderRadius: borderRadius,
        child: Ink(
          decoration: BoxDecoration(
            gradient: gradient,
            color: isHero ? null : (backgroundColor ?? tintBg),
            borderRadius: borderRadius,
            border: Border.all(
              color: isHero
                  ? Colors.white.withValues(alpha: 0.18)
                  : (accentColor != null
                        ? accentColor!.withValues(alpha: 0.28)
                        : AppColors.border),
              width: 1.1,
            ),
            boxShadow: elevated || isHero
                ? [
                    BoxShadow(
                      color: AppColors.blueDark.withValues(
                        alpha: isHero ? 0.20 : 0.08,
                      ),
                      blurRadius: isHero ? 22 : 16,
                      offset: const Offset(0, 8),
                    ),
                  ]
                : [
                    BoxShadow(
                      color: AppColors.blue.withValues(alpha: 0.06),
                      blurRadius: 12,
                      offset: const Offset(0, 4),
                    ),
                  ],
          ),
          child: Padding(padding: padding, child: child),
        ),
      ),
    );
  }
}

/// Groups multiple list items inside one clean bordered surface with hairline dividers.
class SectionListGroup extends StatelessWidget {
  final List<Widget> children;
  final double radius;

  const SectionListGroup({super.key, required this.children, this.radius = 16});

  @override
  Widget build(BuildContext context) {
    final items = <Widget>[];
    for (var i = 0; i < children.length; i++) {
      items.add(children[i]);
      if (i < children.length - 1) {
        items.add(
          const Divider(height: 1, thickness: 1, indent: 16, endIndent: 16),
        );
      }
    }
    return Material(
      color: AppColors.surface,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(radius),
        side: const BorderSide(color: AppColors.border),
      ),
      clipBehavior: Clip.antiAlias,
      child: Column(mainAxisSize: MainAxisSize.min, children: items),
    );
  }
}

class SectionHeader extends StatelessWidget {
  final String title;
  final String? actionLabel;
  final VoidCallback? onAction;

  const SectionHeader({
    super.key,
    required this.title,
    this.actionLabel,
    this.onAction,
  });

  @override
  Widget build(BuildContext context) {
    return Row(
      mainAxisAlignment: MainAxisAlignment.spaceBetween,
      children: [
        Text(
          title,
          style: const TextStyle(
            fontSize: 15.5,
            fontWeight: FontWeight.w700,
            letterSpacing: -0.2,
            color: AppColors.textPrimary,
          ),
        ),
        if (actionLabel != null && onAction != null)
          TextButton(
            onPressed: () {
              AppHaptics.tap();
              onAction!();
            },
            style: TextButton.styleFrom(
              padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
              minimumSize: Size.zero,
              tapTargetSize: MaterialTapTargetSize.shrinkWrap,
            ),
            child: Text(
              actionLabel!,
              style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 13),
            ),
          ),
      ],
    );
  }
}

class ErrorBannerCard extends StatelessWidget {
  final String message;
  final VoidCallback onRetry;

  const ErrorBannerCard({
    super.key,
    required this.message,
    required this.onRetry,
  });

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
      decoration: BoxDecoration(
        color: AppColors.rose.withValues(alpha: 0.08),
        borderRadius: BorderRadius.circular(12),
        border: Border.all(color: AppColors.rose.withValues(alpha: 0.25)),
      ),
      child: Row(
        children: [
          const Icon(Icons.wifi_off_rounded, color: AppColors.rose, size: 19),
          const SizedBox(width: 10),
          Expanded(
            child: Text(
              message,
              maxLines: 2,
              overflow: TextOverflow.ellipsis,
              style: const TextStyle(
                color: AppColors.rose,
                fontSize: 12.5,
                fontWeight: FontWeight.w600,
              ),
            ),
          ),
          TextButton(
            onPressed: () {
              AppHaptics.tap();
              onRetry();
            },
            style: TextButton.styleFrom(
              foregroundColor: AppColors.rose,
              padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
              minimumSize: Size.zero,
            ),
            child: const Text(
              'Retry',
              style: TextStyle(fontWeight: FontWeight.w700),
            ),
          ),
        ],
      ),
    );
  }
}

class GradientButton extends StatelessWidget {
  final String label;
  final VoidCallback? onPressed;
  final IconData? icon;
  final bool loading;
  final LinearGradient gradient;

  const GradientButton({
    super.key,
    required this.label,
    required this.onPressed,
    this.icon,
    this.loading = false,
    this.gradient = AppColors.primaryGradient,
  });

  @override
  Widget build(BuildContext context) {
    final disabled = onPressed == null || loading;
    return SizedBox(
      height: 48,
      width: double.infinity,
      child: DecoratedBox(
        decoration: BoxDecoration(
          gradient: disabled ? null : gradient,
          color: disabled ? const Color(0xFFCBD5E1) : null,
          borderRadius: BorderRadius.circular(12),
          boxShadow: disabled
              ? null
              : [
                  BoxShadow(
                    color: AppColors.blue.withValues(alpha: 0.22),
                    blurRadius: 10,
                    offset: const Offset(0, 4),
                  ),
                ],
        ),
        child: ElevatedButton(
          onPressed: disabled
              ? null
              : () {
                  AppHaptics.impact();
                  onPressed!();
                },
          style: ElevatedButton.styleFrom(
            backgroundColor: Colors.transparent,
            shadowColor: Colors.transparent,
            foregroundColor: Colors.white,
            padding: const EdgeInsets.symmetric(horizontal: 14),
            shape: RoundedRectangleBorder(
              borderRadius: BorderRadius.circular(12),
            ),
          ),
          child: loading
              ? Row(
                  mainAxisAlignment: MainAxisAlignment.center,
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    const SizedBox(
                      height: 18,
                      width: 18,
                      child: CircularProgressIndicator(
                        strokeWidth: 2.2,
                        color: Colors.white,
                      ),
                    ),
                    const SizedBox(width: 10),
                    Flexible(
                      child: Text(
                        'Processing...',
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: const TextStyle(
                          fontWeight: FontWeight.w600,
                          fontSize: 14,
                          color: Colors.white,
                        ),
                      ),
                    ),
                  ],
                )
              : Row(
                  mainAxisAlignment: MainAxisAlignment.center,
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    if (icon != null) ...[
                      Icon(icon, size: 18),
                      const SizedBox(width: 8),
                    ],
                    Flexible(
                      child: Text(
                        label,
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: const TextStyle(
                          fontWeight: FontWeight.w600,
                          fontSize: 14.5,
                        ),
                      ),
                    ),
                  ],
                ),
        ),
      ),
    );
  }
}

class StatusBadge extends StatelessWidget {
  final String status;

  const StatusBadge({super.key, required this.status});

  String get _displayLabel {
    return switch (status) {
      'Verification Successful' => 'Verified',
      'Approved' => 'Credited',
      'Processing Completed' => 'Completed',
      'Pending Admin Review' => 'Admin Review',
      'need_approval' => 'Need Approval',
      'wrong_otp' => 'Wrong OTP',
      'published' => 'Live',
      'public' => 'Public',
      'paused' => 'Paused',
      'pending' => 'Pending',
      'approved' => 'Approved',
      'rejected' => 'Rejected',
      'paid' => 'Paid',
      'submitted' => 'Submitted',
      'active' => 'Active',
      'inactive' => 'Inactive',
      'suspended' => 'Suspended',
      'verified' => 'Verified',
      _ => status,
    };
  }

  @override
  Widget build(BuildContext context) {
    final (bg, fg, border) = _palette(status);
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 4),
      decoration: BoxDecoration(
        color: bg,
        borderRadius: BorderRadius.circular(999),
        border: Border.all(color: border),
      ),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Container(
            width: 6,
            height: 6,
            decoration: BoxDecoration(color: fg, shape: BoxShape.circle),
          ),
          const SizedBox(width: 5),
          Flexible(
            child: Text(
              _displayLabel,
              maxLines: 1,
              softWrap: false,
              overflow: TextOverflow.ellipsis,
              style: TextStyle(
                color: fg,
                fontSize: 11,
                fontWeight: FontWeight.w700,
              ),
            ),
          ),
        ],
      ),
    );
  }

  (Color, Color, Color) _palette(String s) {
    switch (s) {
      case 'Approved':
      case 'Completed':
      case 'Processing Completed':
      case 'Verification Successful':
      case 'published':
      case 'public':
      case 'paid':
      case 'active':
      case 'Account is Active':
      case 'verified':
        return (
          const Color(0xFFECFDF5),
          const Color(0xFF047857),
          const Color(0xFFA7F3D0),
        );
      case 'Queued':
      case 'Submitted':
      case 'Assigned':
      case 'Processing':
      case 'approved':
      case 'submitted':
        return (
          const Color(0xFFEEF2FF),
          const Color(0xFF4338CA),
          const Color(0xFFC7D2FE),
        );
      case 'Verification Pending':
      case 'Pending Admin Review':
      case 'In Review':
      case 'OTP Required':
      case 'Documents Required':
      case 'paused':
      case 'pending':
      case 'inactive':
      case 'Account is Inactive':
      case 'need_approval':
        return (
          const Color(0xFFFFFBEB),
          const Color(0xFFB45309),
          const Color(0xFFFDE68A),
        );
      case 'Rejected':
      case 'Verification Failed':
      case 'wrong_otp':
      case 'rejected':
      case 'suspended':
      case 'Account is Suspended':
        return (
          const Color(0xFFFEF2F2),
          const Color(0xFFB91C1C),
          const Color(0xFFFECACA),
        );
      default:
        return (
          const Color(0xFFF1F5F9),
          const Color(0xFF475569),
          const Color(0xFFCBD5E1),
        );
    }
  }
}

class EmptyStateView extends StatelessWidget {
  final IconData icon;
  final String title;
  final String? actionLabel;
  final VoidCallback? onAction;

  const EmptyStateView({
    super.key,
    required this.icon,
    required this.title,
    this.actionLabel,
    this.onAction,
  });

  @override
  Widget build(BuildContext context) {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.symmetric(vertical: 28, horizontal: 16),
      decoration: BoxDecoration(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(16),
        border: Border.all(color: AppColors.border),
      ),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          Container(
            width: 48,
            height: 48,
            decoration: BoxDecoration(
              color: AppColors.surfaceSubtle,
              borderRadius: BorderRadius.circular(14),
            ),
            child: Icon(icon, size: 24, color: AppColors.textMuted),
          ),
          const SizedBox(height: 12),
          Text(
            title,
            textAlign: TextAlign.center,
            style: const TextStyle(
              color: AppColors.textSecondary,
              fontWeight: FontWeight.w600,
              fontSize: 13.5,
            ),
          ),
          if (actionLabel != null && onAction != null) ...[
            const SizedBox(height: 12),
            OutlinedButton(
              onPressed: () {
                AppHaptics.tap();
                onAction!();
              },
              child: Text(actionLabel!),
            ),
          ],
        ],
      ),
    );
  }
}
