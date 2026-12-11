import 'package:flutter/material.dart';
import 'app.dart';
import 'core/notifications/fcm_service.dart';

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  await FcmService.instance.init();
  runApp(const PulseFlowAgentApp());
}
