import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:pulseflow_agent/app.dart';
import 'package:pulseflow_agent/data/models/application_record.dart';
import 'package:pulseflow_agent/data/models/campaign.dart';
import 'package:pulseflow_agent/data/models/wallet_models.dart';
import 'package:pulseflow_agent/state/agent_store.dart';
import 'package:shared_preferences/shared_preferences.dart';

void main() {
  setUp(() {
    SharedPreferences.setMockInitialValues({});
  });

  testWidgets(
    'Full Agent Onboarding, OTP Login, Navigation, Queue, OTP & Wallet Flow',
    (tester) async {
      final store = AgentStore(previewMode: true);
      store.initialized = true;
      store.onboardingSeen = false;

      await tester.pumpWidget(
        PulseFlowAgentApp(storeOverride: store, skipSplash: true),
      );
      await tester.pumpAndSettle();

      // 1. Onboarding screen
      expect(find.text('Live Campaigns'), findsOneWidget);
      await tester.tap(find.text('Skip'));
      await tester.pumpAndSettle();

      // 2. OTP Login screen via Agent ID
      expect(find.text('Agent Sign In'), findsOneWidget);
      await tester.enterText(find.byType(TextField).first, 'AG0101');
      await tester.tap(find.text('Send OTP'));
      await tester.pumpAndSettle();
      expect(find.textContaining('123456'), findsOneWidget);

      await tester.enterText(find.byType(TextField).at(1), '123456');
      await tester.tap(find.text('Verify & Continue'));
      await tester.pumpAndSettle();

      // 3. Home Dashboard
      expect(find.textContaining('Hello,'), findsOneWidget);
      expect(find.textContaining('1240.00'), findsOneWidget);

      // 4. Campaigns -> Details -> Join Queue -> Add New Lead
      await tester.tap(find.text('Campaigns'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Smart Broadband Fiber Lead'));
      await tester.pumpAndSettle();
      expect(find.text('Campaign Details'), findsOneWidget);

      await tester.tap(find.text('Join Queue'));
      await tester.pumpAndSettle();
      expect(find.text('Join Campaign Queue'), findsOneWidget);
      await tester.tap(find.text('Add New Lead'));
      await tester.pumpAndSettle();
      expect(find.text('Customer Details'), findsOneWidget);

      // Fill dynamic form fields
      final textFields = find.byType(TextFormField);
      await tester.enterText(textFields.at(0), 'Ananya Roy');
      await tester.enterText(textFields.at(1), '9830099887');
      await tester.enterText(textFields.at(3), 'Sector V Salt Lake');
      await tester.ensureVisible(find.byType(DropdownButtonFormField<String>));
      await tester.tap(find.byType(DropdownButtonFormField<String>));
      await tester.pumpAndSettle();
      await tester.tap(find.text('200 Mbps Pro').last);
      await tester.pumpAndSettle();

      await tester.scrollUntilVisible(
        find.text('Submit to Queue'),
        200,
        scrollable: find
            .descendant(
              of: find.byType(Form),
              matching: find.byType(Scrollable),
            )
            .first,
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

      await tester.enterText(
        find.descendant(
          of: find.byType(AlertDialog),
          matching: find.byType(TextField),
        ),
        '654321',
      );
      await tester.tap(find.text('Verify OTP'));
      await tester.pumpAndSettle();
      expect(find.text('Verification Successful'), findsWidgets);

      // Let transient SnackBar dismiss cleanly before pushing chat screen
      await tester.pump(const Duration(seconds: 5));
      await tester.pumpAndSettle();

      // 5b. Open Chat Screen & send agent message
      await tester.tap(find.text('Open Chat').first);
      await tester.pumpAndSettle();
      await tester.enterText(
        find.byType(TextField).last,
        'Customer KYC completed cleanly',
      );
      await tester.tap(find.byIcon(Icons.send_rounded));
      await tester.pumpAndSettle();
      expect(find.text('Customer KYC completed cleanly'), findsOneWidget);
      await tester.pageBack();
      await tester.pumpAndSettle();

      // 5c. Save Draft -> Join Queue -> Select Existing Pending Lead
      await tester.tap(find.text('Campaigns'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Smart Broadband Fiber Lead'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Join Queue'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Add New Lead'));
      await tester.pumpAndSettle();

      final draftFields = find.byType(TextFormField);
      await tester.enterText(draftFields.at(0), 'Priya Sen');
      await tester.enterText(draftFields.at(1), '9830011223');
      await tester.scrollUntilVisible(
        find.text('Save for Later (Draft)'),
        200,
        scrollable: find
            .descendant(
              of: find.byType(Form),
              matching: find.byType(Scrollable),
            )
            .first,
      );
      await tester.tap(find.text('Save for Later (Draft)'));
      await tester.pumpAndSettle();
      expect(find.text('Saved for Later (Draft)'), findsOneWidget);
      await tester.tap(find.text('Go to Queue & Drafts'));
      await tester.pumpAndSettle();

      // Queue Lead Picker Pop-up
      await tester.tap(find.text('Proceed Saved Draft Lead'));
      await tester.pumpAndSettle();
      expect(find.text('Choose Lead to Proceed'), findsOneWidget);
      await tester.tap(find.text('Priya Sen'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Send to Queue'));
      await tester.pumpAndSettle();
      expect(find.text('Priya Sen • 9830011223'), findsWidgets);

      // 5d. Uber-style Live Banner Pop-up (Accept / Skip)
      store.triggerLiveBanner({
        'title': 'Campaign LIVE Now: VIP Priority',
        'body': 'Commission: 500.00',
        'deep_link': 'pulseflow://campaign/3/form',
      });
      await tester.pumpAndSettle();
      expect(find.text('LIVE NOW'), findsOneWidget);
      expect(find.text('Accept & Start'), findsOneWidget);
      await tester.tap(find.text('Skip'));
      await tester.pumpAndSettle();
      expect(find.text('LIVE NOW'), findsNothing);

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
    },
  );

  test('Handles PDO stringified numeric JSON fields safely', () {
    final c = Campaign.fromJson({
      'id': '12',
      'title': 'Stringified Campaign',
      'category': 'Finance',
      'commission_amount': '275.50',
      'provider_otp_enabled': '1',
      'priority_weight': '4',
      'visibility': 'need_approval',
      'agent_access_status': 'approved',
    });
    expect(c.id, 12);
    expect(c.commissionAmount, 275.50);
    expect(c.providerOtpEnabled, isTrue);
    expect(c.priorityWeight, 4);
    expect(c.visibility, 'need_approval');
    expect(c.canSubmitLeads, isTrue);

    final a = ApplicationRecord.fromJson({
      'id': '45',
      'app_uid': 'APP123',
      'campaign_id': '12',
      'commission_snapshot': '275.50',
      'provider_otp_enabled': 0,
      'priority': '4',
    });
    expect(a.id, 45);
    expect(a.commissionSnapshot, 275.50);

    final w = WalletTransaction.fromJson({
      'id': '99',
      'amount': '120.75',
      'tx_type': 'credit',
    });
    expect(w.id, 99);
    expect(w.amount, 120.75);

    final unreadNote = ApplicationChatNote.fromJson({
      'id': '7',
      'user_id': '3',
      'author_name': 'Agent One',
      'author_role': 'field_agent',
      'note': 'Submitted docs',
      'created_at': '2026-12-11 10:15:00',
      'read_at': null,
    });
    expect(unreadNote.isRead, isFalse);

    final readNote = ApplicationChatNote.fromJson({
      'id': '8',
      'user_id': '3',
      'author_name': 'Agent One',
      'author_role': 'field_agent',
      'note': 'Ready for call',
      'created_at': '2026-12-11 10:16:00',
      'read_at': '2026-12-11 10:16:04',
    });
    expect(readNote.isRead, isTrue);

    final doc = ApplicationDocument.fromJson({
      'id': '21',
      'field_key': 'pan_front',
      'original_name': 'pan.jpg',
      'mime_type': 'image/jpeg',
      'file_size': '20480',
    });
    expect(doc.fileSize, 20480);
  });

  testWidgets('Displays session expiry notice & offline error retry cleanly', (
    tester,
  ) async {
    final store = AgentStore(previewMode: true);
    store.initialized = true;
    store.onboardingSeen = true;
    store.authenticated = false;
    store.sessionNotice = 'Session expired. Please sign in again.';

    await tester.pumpWidget(
      PulseFlowAgentApp(storeOverride: store, skipSplash: true),
    );
    await tester.pumpAndSettle();

    expect(find.text('Session expired. Please sign in again.'), findsOneWidget);
    await tester.tap(find.text('Retry'));
    await tester.pumpAndSettle();
    expect(find.text('Session expired. Please sign in again.'), findsNothing);

    store.dispose();
  });

  testWidgets('Displays session expiry notice & offline error retry cleanly', (
    tester,
  ) async {
    final store = AgentStore(previewMode: true);
    store.initialized = true;
    store.onboardingSeen = true;
    store.authenticated = false;
    store.sessionNotice = 'Session expired. Please sign in again.';

    await tester.pumpWidget(
      PulseFlowAgentApp(storeOverride: store, skipSplash: true),
    );
    await tester.pumpAndSettle();

    expect(find.text('Session expired. Please sign in again.'), findsOneWidget);
    await tester.tap(find.text('Retry'));
    await tester.pumpAndSettle();
    expect(find.text('Session expired. Please sign in again.'), findsNothing);

    store.dispose();
  });
}
