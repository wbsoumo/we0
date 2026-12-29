import '../../data/models/agent_user.dart';
import '../../data/models/app_notification.dart';
import '../../data/models/application_record.dart';
import '../../data/models/campaign.dart';
import '../../data/models/wallet_models.dart';

class SamplePreviewData {
  static const AgentUser agent = AgentUser(
    id: 101,
    agentCode: 'AG0101',
    fullName: 'Aarav Sen',
    mobile: '9876543210',
    email: 'aarav.agent@pulseflow.app',
    role: 'field_agent',
    status: 'active',
  );

  static final List<Campaign> campaigns = [
    const Campaign(
      id: 1,
      title: 'Zero-Balance Digital Savings',
      category: 'Banking',
      description:
          'Instant digital savings account opening with KYC verification.',
      status: 'published',
      allowDirectPublic: true,
      agentAccessStatus: 'approved',
      commissionAmount: 320.0,
      duplicateMobileScope: 'campaign',
      providerOtpEnabled: true,
      providerCode: 'finbank_ekyc',
      stages: [
        'Submitted',
        'Queued',
        'Assigned',
        'Processing',
        'Verification Pending',
        'Approved',
      ],
      fields: [
        CampaignField(
          id: 11,
          fieldKey: 'pan_number',
          label: 'PAN Number',
          fieldType: CampaignFieldType.text,
          isRequired: true,
          validationRules: {'min_length': 10, 'max_length': 10},
        ),
        CampaignField(
          id: 12,
          fieldKey: 'dob',
          label: 'Date of Birth',
          fieldType: CampaignFieldType.date,
          isRequired: true,
        ),
        CampaignField(
          id: 13,
          fieldKey: 'city',
          label: 'City',
          fieldType: CampaignFieldType.dropdown,
          isRequired: true,
          options: ['Kolkata', 'Mumbai', 'Bengaluru', 'Delhi', 'Hyderabad'],
        ),
        CampaignField(
          id: 14,
          fieldKey: 'monthly_income',
          label: 'Monthly Income (INR)',
          fieldType: CampaignFieldType.number,
          isRequired: false,
          validationRules: {'min': 5000},
        ),
        CampaignField(
          id: 15,
          fieldKey: 'kyc_front',
          label: 'Government ID Front',
          fieldType: CampaignFieldType.file,
          isRequired: true,
        ),
      ],
    ),
    const Campaign(
      id: 2,
      title: 'Merchant QR & Soundbox Onboarding',
      category: 'Merchant',
      description:
          'Onboard retail merchants with shop photo and GST/Trade details.',
      status: 'published',
      allowDirectPublic: true,
      agentAccessStatus: 'approved',
      commissionAmount: 450.0,
      duplicateMobileScope: 'global',
      providerOtpEnabled: false,
      stages: [
        'Submitted',
        'Queued',
        'Assigned',
        'Processing',
        'In Review',
        'Approved',
      ],
      fields: [
        CampaignField(
          id: 21,
          fieldKey: 'shop_name',
          label: 'Business / Shop Name',
          fieldType: CampaignFieldType.text,
          isRequired: true,
        ),
        CampaignField(
          id: 22,
          fieldKey: 'business_type',
          label: 'Business Category',
          fieldType: CampaignFieldType.dropdown,
          isRequired: true,
          options: [
            'Grocery',
            'Pharmacy',
            'Electronics',
            'Restaurant',
            'Apparel',
          ],
        ),
        CampaignField(
          id: 23,
          fieldKey: 'shop_photo',
          label: 'Storefront Photo',
          fieldType: CampaignFieldType.file,
          isRequired: true,
        ),
      ],
    ),
    const Campaign(
      id: 3,
      title: 'Smart Broadband Fiber Lead',
      category: 'Telecom',
      description: 'High-speed home fiber installation lead registration.',
      status: 'published',
      allowDirectPublic: true,
      agentAccessStatus: 'approved',
      commissionAmount: 220.0,
      duplicateMobileScope: 'campaign',
      providerOtpEnabled: true,
      providerCode: 'fiber_verify',
      stages: ['Submitted', 'Queued', 'Assigned', 'Processing', 'Approved'],
      fields: [
        CampaignField(
          id: 31,
          fieldKey: 'install_address',
          label: 'Installation Address',
          fieldType: CampaignFieldType.text,
          isRequired: true,
        ),
        CampaignField(
          id: 32,
          fieldKey: 'plan_tier',
          label: 'Preferred Plan',
          fieldType: CampaignFieldType.dropdown,
          isRequired: true,
          options: ['100 Mbps Basic', '200 Mbps Pro', '500 Mbps Ultra'],
        ),
      ],
    ),
    const Campaign(
      id: 4,
      title: 'Platinum Credit Card Promo',
      category: 'Finance',
      description:
          'Premium lifetime free credit card offer. Request Admin approval to unlock.',
      status: 'published',
      visibility: 'public',
      allowDirectPublic: false,
      agentAccessStatus: 'none',
      commissionAmount: 550.0,
      duplicateMobileScope: 'campaign',
      providerOtpEnabled: false,
      fields: [
        CampaignField(
          id: 41,
          fieldKey: 'pan_number',
          label: 'PAN Number',
          fieldType: CampaignFieldType.text,
          isRequired: true,
        ),
      ],
    ),
  ];

  static final List<ApplicationRecord> applications = [
    const ApplicationRecord(
      id: 501,
      appUid: 'APP8A41C2',
      campaignId: 1,
      campaignTitle: 'Zero-Balance Digital Savings',
      customerName: 'Riya Chatterjee',
      customerMobile: '9830011223',
      customerEmail: 'riya@example.com',
      status: 'Verification Pending',
      queuePosition: null,
      verificationStatus: 'pending',
      providerOtpEnabled: true,
      providerRef: 'prv_live_9021',
      commissionSnapshot: 320.0,
      managerName: 'Priya Nair',
      createdAt: '2026-12-11 11:20:00',
      formData: {
        'pan_number': 'ABCDE1234F',
        'dob': '1996-05-14',
        'city': 'Kolkata',
      },
      documents: [
        ApplicationDocument(
          id: 1,
          fieldKey: 'kyc_front',
          originalName: 'pan_front.jpg',
          mimeType: 'image/jpeg',
        ),
      ],
      history: [
        ApplicationHistoryItem(
          fromStatus: 'Processing',
          toStatus: 'Verification Pending',
          actorName: 'Priya Nair',
          note: 'Provider OTP initiated',
          createdAt: '11:28 AM',
        ),
        ApplicationHistoryItem(
          fromStatus: 'Queued',
          toStatus: 'Assigned',
          actorName: 'Priya Nair',
          note: 'Claimed from queue',
          createdAt: '11:24 AM',
        ),
        ApplicationHistoryItem(
          fromStatus: 'Submitted',
          toStatus: 'Queued',
          actorName: 'Aarav Sen',
          note: 'Queued at #1',
          createdAt: '11:20 AM',
        ),
      ],
    ),
    const ApplicationRecord(
      id: 502,
      appUid: 'APP9C72D1',
      campaignId: 2,
      campaignTitle: 'Merchant QR & Soundbox Onboarding',
      customerName: 'Karan Stores',
      customerMobile: '9811122334',
      status: 'Queued',
      queuePosition: 2,
      verificationStatus: 'none',
      providerOtpEnabled: false,
      commissionSnapshot: 450.0,
      createdAt: '2026-12-11 11:42:00',
      formData: {
        'shop_name': 'Karan Electronics',
        'business_type': 'Electronics',
      },
      history: [
        ApplicationHistoryItem(
          fromStatus: 'Submitted',
          toStatus: 'Queued',
          actorName: 'Aarav Sen',
          note: 'Queued at #2',
          createdAt: '11:42 AM',
        ),
      ],
    ),
    const ApplicationRecord(
      id: 503,
      appUid: 'APP7F11B8',
      campaignId: 1,
      campaignTitle: 'Zero-Balance Digital Savings',
      customerName: 'Suman Mukherjee',
      customerMobile: '9831144556',
      status: 'Approved',
      verificationStatus: 'successful',
      providerOtpEnabled: true,
      commissionSnapshot: 320.0,
      managerName: 'Vikram Rao',
      createdAt: '2026-12-10 16:15:00',
      formData: {
        'pan_number': 'XYZPK9012M',
        'dob': '1993-09-02',
        'city': 'Kolkata',
      },
      history: [
        ApplicationHistoryItem(
          fromStatus: 'Completed',
          toStatus: 'Approved',
          actorName: 'Super Admin',
          note: 'Approved & commission credited',
          createdAt: 'Yesterday',
        ),
        ApplicationHistoryItem(
          fromStatus: 'Verification Successful',
          toStatus: 'Completed',
          actorName: 'Vikram Rao',
          note: 'KYC verified',
          createdAt: 'Yesterday',
        ),
      ],
    ),
  ];

  static const WalletSummary walletSummary = WalletSummary(
    currency: 'INR',
    totalCredits: 3240.0,
    totalDebits: 1500.0,
    pendingWithdrawals: 500.0,
    availableBalance: 1240.0,
  );

  static final List<WalletTransaction> transactions = [
    const WalletTransaction(
      id: 1,
      txType: 'credit',
      category: 'commission',
      amount: 320.0,
      referenceId: 'COM_7F11B8',
      description: 'Commission credited for APP7F11B8',
      createdAt: '2026-12-10 18:10',
    ),
    const WalletTransaction(
      id: 2,
      txType: 'debit',
      category: 'withdrawal',
      amount: 1500.0,
      referenceId: 'WDR_442190',
      description: 'Withdrawal paid • Ref UTR782910',
      createdAt: '2026-12-09 14:30',
    ),
    const WalletTransaction(
      id: 3,
      txType: 'credit',
      category: 'commission',
      amount: 450.0,
      referenceId: 'COM_3C10A2',
      description: 'Commission credited for APP3C10A2',
      createdAt: '2026-12-08 17:05',
    ),
  ];

  static final List<WithdrawalRequest> withdrawals = [
    const WithdrawalRequest(
      id: 1,
      requestUid: 'WDR9012A',
      amount: 500.0,
      payoutMethod: 'upi',
      payoutAccount: 'aarav@upi',
      status: 'pending',
      createdAt: '2026-12-11 09:30',
    ),
    const WithdrawalRequest(
      id: 2,
      requestUid: 'WDR8821B',
      amount: 1500.0,
      payoutMethod: 'bank_transfer',
      payoutAccount: 'HDFC •••• 4412',
      status: 'paid',
      paymentReference: 'UTR782910',
      createdAt: '2026-12-09 12:15',
    ),
  ];

  static final List<AppNotification> notifications = [
    const AppNotification(
      id: 10,
      eventType: 'verification_required',
      title: 'Verification Required: APP8A41C2',
      body: 'Official provider OTP initiated for Riya Chatterjee.',
      isRead: false,
      createdAt: '11:28 AM',
    ),
    const AppNotification(
      id: 9,
      eventType: 'campaign_published',
      title: 'New Campaign Live: Merchant QR Onboarding',
      body: 'Earn 450.00 per approved merchant onboarding.',
      isRead: false,
      createdAt: '10:05 AM',
    ),
    const AppNotification(
      id: 8,
      eventType: 'commission_credited',
      title: 'Commission Credited: 320.00',
      body: 'Credited to wallet for approved application APP7F11B8.',
      isRead: true,
      createdAt: 'Yesterday',
    ),
  ];
}
