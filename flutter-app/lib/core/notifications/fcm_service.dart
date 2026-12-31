import 'dart:async';
import 'dart:convert';
import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';

typedef DeepLinkCallback = void Function(String deepLink);
typedef LiveBannerCallback = void Function(Map<String, dynamic> data);

@pragma('vm:entry-point')
Future<void> pulseflowFirebaseBackgroundHandler(RemoteMessage message) async {
  try {
    if (Firebase.apps.isEmpty) {
      await Firebase.initializeApp();
    }
  } catch (_) {}
}

class FcmService {
  static final FcmService instance = FcmService._();
  FcmService._();

  static const MethodChannel _soundChannel = MethodChannel(
    'com.pulseflow.in/alert_sound',
  );
  final FlutterLocalNotificationsPlugin _localNotifications =
      FlutterLocalNotificationsPlugin();
  bool _initialized = false;
  bool _firebaseAvailable = false;
  String? currentToken;
  DeepLinkCallback? onDeepLink;
  LiveBannerCallback? onLiveBannerEvent;
  void Function(String token)? onTokenRegistered;
  VoidCallback? onForegroundMessage;

  static final AndroidNotificationChannel _liveSessionChannel =
      AndroidNotificationChannel(
        'pulseflow_live_session_v1',
        'PulseFlow Live Sessions & OTP',
        description:
            'High-priority loud alerts when a manager starts your session, requests OTP, or a campaign goes live.',
        importance: Importance.max,
        sound: const RawResourceAndroidNotificationSound('pulse_bell'),
        playSound: true,
        enableVibration: true,
        vibrationPattern: Int64List.fromList([0, 450, 180, 450, 180, 500]),
      );

  static final AndroidNotificationChannel _rewardsChannel =
      AndroidNotificationChannel(
        'pulseflow_rewards_v1',
        'PulseFlow Rewards & Payouts',
        description:
            'Celebratory alerts for credited commissions, approvals, and completed payouts.',
        importance: Importance.max,
        playSound: true,
        enableVibration: true,
        vibrationPattern: Int64List.fromList([0, 110, 60, 180]),
      );

  static const AndroidNotificationChannel
  _standardChannel = AndroidNotificationChannel(
    'pulseflow_high_priority',
    'PulseFlow Queue & Chat Updates',
    description:
        'Chat messages and general application status updates.',
    importance: Importance.high,
  );

  Future<void> playAlertBell() async {
    try {
      await _soundChannel.invokeMethod('playBell');
    } catch (_) {}
  }

  Future<bool> canDrawOverlays() async {
    try {
      return await _soundChannel.invokeMethod<bool>('canDrawOverlays') ?? true;
    } catch (_) {
      return true;
    }
  }

  Future<void> requestOverlayPermission() async {
    try {
      await _soundChannel.invokeMethod('requestOverlayPermission');
    } catch (_) {}
  }

  Future<void> testBackgroundOverlay({
    String title = 'Campaign LIVE Now: Instant KYC',
    String body = 'Tap Accept & Start to open customer registration form.',
    String deepLink = 'pulseflow://campaign/1/form',
  }) async {
    try {
      await _soundChannel.invokeMethod('testOverlay', {
        'title': title,
        'body': body,
        'deep_link': deepLink,
      });
    } catch (_) {}
  }

  Future<void> init({bool enableNetwork = true}) async {
    if (_initialized || !enableNetwork) return;
    _initialized = true;

    _soundChannel.setMethodCallHandler((call) async {
      if (call.method == 'onNativeDeepLink') {
        final dl = call.arguments?.toString();
        if (dl != null && dl.isNotEmpty) {
          onDeepLink?.call(dl);
        }
      }
    });

    try {
      final initialOverlayLink = await _soundChannel.invokeMethod<String>(
        'consumeInitialDeepLink',
      );
      if (initialOverlayLink != null && initialOverlayLink.isNotEmpty) {
        onDeepLink?.call(initialOverlayLink);
      }
    } catch (_) {}

    try {
      const androidInit = AndroidInitializationSettings('@mipmap/ic_launcher');
      await _localNotifications.initialize(
        const InitializationSettings(android: androidInit),
        onDidReceiveNotificationResponse: (resp) {
          final payload = resp.payload;
          if (payload != null && payload.isNotEmpty) {
            try {
              final map = jsonDecode(payload) as Map<String, dynamic>;
              final dl = map['deep_link']?.toString();
              if (dl != null && dl.isNotEmpty) {
                onDeepLink?.call(dl);
              }
            } catch (_) {}
          }
        },
      );

      final androidPlugin = _localNotifications
          .resolvePlatformSpecificImplementation<
            AndroidFlutterLocalNotificationsPlugin
          >();
      await androidPlugin?.createNotificationChannel(_liveSessionChannel);
      await androidPlugin?.createNotificationChannel(_rewardsChannel);
      await androidPlugin?.createNotificationChannel(_standardChannel);
    } catch (_) {}

    try {
      if (Firebase.apps.isEmpty) {
        await Firebase.initializeApp();
      }
      _firebaseAvailable = true;
      FirebaseMessaging.onBackgroundMessage(pulseflowFirebaseBackgroundHandler);

      final messaging = FirebaseMessaging.instance;
      await messaging.requestPermission(alert: true, badge: true, sound: true);
      await messaging.setForegroundNotificationPresentationOptions(
        alert: true,
        badge: true,
        sound: true,
      );

      currentToken = await messaging.getToken();
      if (currentToken != null && currentToken!.isNotEmpty) {
        onTokenRegistered?.call(currentToken!);
      }

      messaging.onTokenRefresh.listen((newToken) {
        currentToken = newToken;
        if (newToken.isNotEmpty) {
          onTokenRegistered?.call(newToken);
        }
      });

      FirebaseMessaging.onMessage.listen((msg) {
        final ev = msg.data['event_type']?.toString() ?? '';
        final isLiveAlert = const {
          'campaign_published',
          'campaign_access_approved',
          'processing_started',
          'documents_required',
          'otp_wrong',
        }.contains(ev);
        final isBellUrgent = isLiveAlert || ev == 'otp_requested';
        if (isBellUrgent) {
          playAlertBell();
        }
        if (isLiveAlert) {
          onLiveBannerEvent?.call({
            'title':
                msg.notification?.title ??
                msg.data['title']?.toString() ??
                'Live Update',
            'body':
                msg.notification?.body ?? msg.data['body']?.toString() ?? '',
            'deep_link': msg.data['deep_link']?.toString() ?? '',
            'entity_id': msg.data['entity_id']?.toString() ?? '',
            'event_type': ev,
            if ((msg.data['badge_label'] ?? '').toString().isNotEmpty)
              'badge_label': msg.data['badge_label'].toString(),
            if ((msg.data['cta_label'] ?? '').toString().isNotEmpty)
              'cta_label': msg.data['cta_label'].toString(),
          });
        }
        onForegroundMessage?.call();
        _showForegroundLocalNotification(msg, eventType: ev);
      });

      FirebaseMessaging.onMessageOpenedApp.listen(_handleMessageTap);

      final initialMsg = await messaging.getInitialMessage();
      if (initialMsg != null) {
        _handleMessageTap(initialMsg);
      }
    } catch (e) {
      _firebaseAvailable = false;
      debugPrint('[PulseFlow FCM] Deferred initialization: $e');
    }
  }

  bool get isFirebaseAvailable => _firebaseAvailable;

  Future<String?> fetchToken() async {
    if (!_firebaseAvailable) return currentToken;
    try {
      currentToken = await FirebaseMessaging.instance.getToken();
      return currentToken;
    } catch (_) {
      return currentToken;
    }
  }

  void _handleMessageTap(RemoteMessage msg) {
    final dl = msg.data['deep_link']?.toString();
    if (dl != null && dl.isNotEmpty) {
      onDeepLink?.call(dl);
    }
  }

  Future<void> _showForegroundLocalNotification(
    RemoteMessage msg, {
    String eventType = '',
  }) async {
    final title =
        msg.notification?.title ??
        msg.data['title']?.toString() ??
        'PulseFlow Update';
    final body = msg.notification?.body ?? msg.data['body']?.toString() ?? '';
    final isReward = const {
      'commission_credited',
      'withdrawal_paid',
      'withdrawal_approved',
      'application_approved',
      'application_verified',
    }.contains(eventType);
    final isLiveUrgent = const {
      'processing_started',
      'otp_requested',
      'otp_wrong',
      'documents_required',
      'campaign_published',
      'campaign_access_approved',
      'application_assigned',
      'application_reverify',
    }.contains(eventType);
    final ch = isReward
        ? _rewardsChannel
        : (isLiveUrgent ? _liveSessionChannel : _standardChannel);

    final actionLabel = switch (eventType) {
      'processing_started' => 'Open Live Chat',
      'commission_credited' || 'withdrawal_paid' || 'withdrawal_approved' =>
        'Open Wallet',
      'otp_requested' => 'Enter OTP',
      'otp_wrong' => 'Retry OTP',
      'documents_required' => 'Re-Upload Docs',
      'campaign_published' || 'campaign_access_approved' => 'Accept & Start',
      _ => null,
    };

    try {
      await _localNotifications.show(
        msg.hashCode,
        title,
        body,
        NotificationDetails(
          android: AndroidNotificationDetails(
            ch.id,
            ch.name,
            channelDescription: ch.description,
            importance: (isLiveUrgent || isReward)
                ? Importance.max
                : Importance.high,
            priority: (isLiveUrgent || isReward)
                ? Priority.max
                : Priority.high,
            color: isReward
                ? const Color(0xFF10B981)
                : (eventType == 'processing_started'
                      ? const Color(0xFF059669)
                      : (eventType == 'otp_requested' || eventType == 'otp_wrong'
                            ? const Color(0xFFF59E0B)
                            : const Color(0xFF2563EB))),
            fullScreenIntent: isLiveUrgent,
            sound: isLiveUrgent
                ? const RawResourceAndroidNotificationSound('pulse_bell')
                : null,
            actions: actionLabel != null
                ? [
                    AndroidNotificationAction(
                      'open_$eventType',
                      actionLabel,
                      showsUserInterface: true,
                    ),
                  ]
                : null,
          ),
        ),
        payload: jsonEncode(msg.data),
      );
    } catch (_) {}
  }
}
