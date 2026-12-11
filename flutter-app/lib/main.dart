import 'dart:async';
import 'package:flutter/material.dart';
import 'app.dart';
import 'core/notifications/fcm_service.dart';

void main() {
  WidgetsFlutterBinding.ensureInitialized();
  runApp(const PulseFlowAgentApp());
  unawaited(FcmService.instance.init());
}
