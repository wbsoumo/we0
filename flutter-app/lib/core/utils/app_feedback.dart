import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import '../theme/app_theme.dart';

class AppHaptics {
  static Future<void> tap() => HapticFeedback.selectionClick();
  static Future<void> impact() => HapticFeedback.lightImpact();
  static Future<void> success() => HapticFeedback.mediumImpact();
  static Future<void> error() => HapticFeedback.heavyImpact();
}

class AppToast {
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
