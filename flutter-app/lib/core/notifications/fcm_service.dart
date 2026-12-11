import 'dart:async';
import 'dart:convert';
import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';

typedef DeepLinkCallback = void Function(String deepLink);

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

  final FlutterLocalNotificationsPlugin _localNotifications = FlutterLocalNotificationsPlugin();
  bool _initialized = false;
  bool _firebaseAvailable = false;
  String? currentToken;
  DeepLinkCallback? onDeepLink;
  void Function(String token)? onTokenRegistered;
  VoidCallback? onForegroundMessage;

  static const AndroidNotificationChannel _channel = AndroidNotificationChannel(
    'pulseflow_high_priority',
    'PulseFlow Live Alerts',
    description: 'Campaign launches, queue assignments, OTP alerts and payouts.',
    importance: Importance.high,
  );

  Future<void> init({bool enableNetwork = true}) async {
    if (_initialized || !enableNetwork) return;
    _initialized = true;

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
          .resolvePlatformSpecificImplementation<AndroidFlutterLocalNotificationsPlugin>();
      await androidPlugin?.createNotificationChannel(_channel);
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
        onForegroundMessage?.call();
        _showForegroundLocalNotification(msg);
      });

      FirebaseMessaging.onMessageOpenedApp.listen(_handleMessageTap);

      final initialMsg = await messaging.getInitialMessage();
      if (initialMsg != null) {
        _handleMessageTap(initialMsg);
      }
    } catch (e) {
      // Safe fallback when google-services.json is not yet configured or offline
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

  Future<void> _showForegroundLocalNotification(RemoteMessage msg) async {
    final title = msg.notification?.title ?? msg.data['title']?.toString() ?? 'PulseFlow Update';
    final body = msg.notification?.body ?? msg.data['body']?.toString() ?? '';
    try {
      await _localNotifications.show(
        msg.hashCode,
        title,
        body,
        NotificationDetails(
          android: AndroidNotificationDetails(
            _channel.id,
            _channel.name,
            channelDescription: _channel.description,
            importance: Importance.high,
            priority: Priority.high,
          ),
        ),
        payload: jsonEncode(msg.data),
      );
    } catch (_) {}
  }
}
