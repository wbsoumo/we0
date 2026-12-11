import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:pulseflow_agent/app.dart';
import 'package:pulseflow_agent/state/agent_store.dart';
import 'package:shared_preferences/shared_preferences.dart';

void main() {
  setUp(() {
    SharedPreferences.setMockInitialValues({});
  });

  testWidgets('Full Agent Onboarding, OTP Login, Navigation, Queue, OTP & Wallet Flow', (tester) async {
    final store = AgentStore(previewMode: true);
    store.initialized = true;
    store.onboardingSeen = false;

    await tester.pumpWidget(PulseFlowAgentApp(storeOverride: store, skipSplash: true));
    await tester.pumpAndSettle();

    // 1. Onboarding screen
    expect(find.text('Live Campaigns'), findsOneWidget);
    await tester.tap(find.text('Skip'));
    await tester.pumpAndSettle();

    // 2. OTP Login screen
    expect(find.text('Agent Sign In'), findsOneWidget);
    await tester.enterText(find.byType(TextField).first, '9876543210');
    await tester.tap(find.text('Send OTP'));
    await tester.pumpAndSettle();
    expect(find.textContaining('123456'), findsOneWidget);

    await tester.enterText(find.byType(TextField).at(1), '123456');
    await tester.tap(find.text('Verify & Continue'));
    await tester.pumpAndSettle();

    // 3. Home Dashboard
    expect(find.textContaining('Hello,'), findsOneWidget);
    expect(find.textContaining('1240.00'), findsOneWidget);

    // 4. Campaigns -> Details -> Dynamic Registration (Smart Broadband Fiber Lead has no required file)
    await tester.tap(find.text('Campaigns'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Smart Broadband Fiber Lead'));
    await tester.pumpAndSettle();
    expect(find.text('Campaign Details'), findsOneWidget);

    await tester.tap(find.text('Register Customer'));
    await tester.pumpAndSettle();
    expect(find.text('Customer Details'), findsOneWidget);

    // Fill dynamic form fields
    final textFields = find.byType(TextFormField);
    await tester.enterText(textFields.at(0), 'Ananya Roy');
    await tester.enterText(textFields.at(1), '9830099887');
    await tester.enterText(textFields.at(3), 'Sector V Salt Lake');
    await tester.tap(find.byType(DropdownButtonFormField<String>));
    await tester.pumpAndSettle();
    await tester.tap(find.text('200 Mbps Pro').last);
    await tester.pumpAndSettle();

    await tester.scrollUntilVisible(
      find.text('Submit to Queue'),
      200,
      scrollable: find.byType(Scrollable).last,
    );
    await tester.tap(find.text('Submit to Queue'));
    await tester.pumpAndSettle();
    expect(find.text('Application Queued'), findsOneWidget);

    await tester.tap(find.text('Track Live Queue'));
    await tester.pumpAndSettle();

    // 5. Live Queue & Provider OTP verification
    expect(find.text('Live Queue'), findsOneWidget);
    await tester.tap(find.text('Verify Provider OTP'));
    await tester.pumpAndSettle();
    expect(find.text('Provider OTP Verification'), findsOneWidget);

    await tester.enterText(find.descendant(of: find.byType(AlertDialog), matching: find.byType(TextField)), '654321');
    await tester.tap(find.text('Verify OTP'));
    await tester.pumpAndSettle();
    expect(find.text('Verification Successful'), findsWidgets);

    // 6. Wallet & Withdrawal
    await tester.tap(find.text('Wallet'));
    await tester.pumpAndSettle();
    expect(find.text('Wallet & Earnings'), findsOneWidget);
    await tester.tap(find.text('Withdraw Funds'));
    await tester.pumpAndSettle();
    expect(find.text('Request Withdrawal'), findsOneWidget);
    Navigator.of(tester.element(find.text('Request Withdrawal'))).pop();
    await tester.pumpAndSettle();

    // 7. Profile -> History & Notifications
    await tester.tap(find.text('Profile'));
    await tester.pumpAndSettle();
    expect(find.text('Profile & Settings'), findsOneWidget);
    await tester.tap(find.text('Notifications'));
    await tester.pumpAndSettle();
    expect(find.text('Notifications'), findsOneWidget);

    store.dispose();
  });
}
