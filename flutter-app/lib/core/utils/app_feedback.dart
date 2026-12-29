import 'dart:async';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import '../theme/app_theme.dart';

class AppHaptics {
  static Future<void> tap() => HapticFeedback.lightImpact();
  static Future<void> impact() => HapticFeedback.mediumImpact();
  static Future<void> success() => HapticFeedback.mediumImpact();
  static Future<void> error() => HapticFeedback.heavyImpact();
}

class AppToast {
  static OverlayEntry? _activeEntry;
  static Timer? _dismissTimer;

  static void show(
    BuildContext context,
    String message, {
    bool isError = false,
    bool isSuccess = false,
  }) {
    if (!context.mounted) return;
    if (isError) {
      AppHaptics.error();
    } else if (isSuccess) {
      AppHaptics.success();
    } else {
      AppHaptics.tap();
    }

    final overlay = Overlay.maybeOf(context, rootOverlay: true);
    if (overlay != null) {
      _dismissTimer?.cancel();
      _activeEntry?.remove();
      _activeEntry = null;

      final topInset = MediaQuery.maybePaddingOf(context)?.top ?? 12.0;
      final bg = isError
          ? const Color(0xFF991B1B)
          : (isSuccess ? const Color(0xFF065F46) : const Color(0xFF0F172A));
      final iconColor = isError
          ? const Color(0xFFFCA5A5)
          : (isSuccess ? const Color(0xFF6EE7B7) : const Color(0xFF93C5FD));
      final icon = isError
          ? Icons.error_rounded
          : (isSuccess ? Icons.check_circle_rounded : Icons.notifications_active_rounded);

      late final OverlayEntry entry;
      entry = OverlayEntry(
        builder: (ctx) => Positioned(
          top: topInset + 10,
          left: 16,
          right: 16,
          child: Material(
            color: Colors.transparent,
            child: GestureDetector(
              onTap: () {
                _dismissTimer?.cancel();
                if (_activeEntry == entry) {
                  _activeEntry?.remove();
                  _activeEntry = null;
                }
              },
              child: Container(
                padding: const EdgeInsets.symmetric(
                  horizontal: 14,
                  vertical: 12,
                ),
                decoration: BoxDecoration(
                  color: bg,
                  borderRadius: BorderRadius.circular(14),
                  border: Border.all(
                    color: Colors.white.withValues(alpha: 0.18),
                  ),
                  boxShadow: [
                    BoxShadow(
                      color: const Color(0xFF0F172A).withValues(alpha: 0.24),
                      blurRadius: 16,
                      offset: const Offset(0, 6),
                    ),
                  ],
                ),
                child: Row(
                  children: [
                    Icon(icon, color: iconColor, size: 20),
                    const SizedBox(width: 10),
                    Expanded(
                      child: Text(
                        message,
                        maxLines: 3,
                        overflow: TextOverflow.ellipsis,
                        style: const TextStyle(
                          color: Colors.white,
                          fontSize: 13.5,
                          fontWeight: FontWeight.w600,
                        ),
                      ),
                    ),
                    const SizedBox(width: 6),
                    Icon(
                      Icons.close_rounded,
                      color: Colors.white.withValues(alpha: 0.72),
                      size: 17,
                    ),
                  ],
                ),
              ),
            ),
          ),
        ),
      );
      _activeEntry = entry;
      overlay.insert(entry);
      _dismissTimer = Timer(Duration(seconds: isError ? 4 : 3), () {
        if (_activeEntry == entry) {
          _activeEntry?.remove();
          _activeEntry = null;
        }
      });
      return;
    }

    final messenger = ScaffoldMessenger.maybeOf(context);
    if (messenger == null) return;
    messenger.hideCurrentSnackBar();
    messenger.showSnackBar(
      SnackBar(
        content: Row(
          children: [
            Icon(
              isError
                  ? Icons.error_rounded
                  : (isSuccess
                        ? Icons.check_circle_rounded
                        : Icons.info_rounded),
              color: isError
                  ? const Color(0xFFFCA5A5)
                  : (isSuccess
                        ? const Color(0xFF6EE7B7)
                        : const Color(0xFF93C5FD)),
              size: 18,
            ),
            const SizedBox(width: 10),
            Expanded(
              child: Text(
                message,
                maxLines: 3,
                overflow: TextOverflow.ellipsis,
                style: const TextStyle(
                  color: Colors.white,
                  fontSize: 13,
                  fontWeight: FontWeight.w500,
                ),
              ),
            ),
          ],
        ),
        backgroundColor: isError
            ? const Color(0xFF7F1D1D)
            : AppColors.textPrimary,
        behavior: SnackBarBehavior.floating,
        margin: const EdgeInsets.fromLTRB(16, 0, 16, 14),
        duration: Duration(seconds: isError ? 4 : 3),
      ),
    );
  }
}
