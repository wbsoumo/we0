import '../../core/utils/json_parse.dart';

enum CampaignFieldType { text, number, email, date, dropdown, file }

class CampaignField {
  final int id;
  final String fieldKey;
  final String label;
  final CampaignFieldType fieldType;
  final bool isRequired;
  final List<String> options;
  final Map<String, dynamic> validationRules;

  const CampaignField({
    required this.id,
    required this.fieldKey,
    required this.label,
    required this.fieldType,
    required this.isRequired,
    this.options = const [],
    this.validationRules = const {},
  });

  factory CampaignField.fromJson(Map<String, dynamic> json) {
    final rawType = (json['field_type'] ?? 'text').toString();
    final type = CampaignFieldType.values.firstWhere(
      (e) => e.name == rawType,
      orElse: () => CampaignFieldType.text,
    );
    return CampaignField(
      id: parseInt(json['id']),
      fieldKey: (json['field_key'] ?? '').toString(),
      label: (json['label'] ?? '').toString(),
      fieldType: type,
      isRequired: parseBool(json['is_required'], true),
      options:
          (json['options'] as List?)?.map((e) => e.toString()).toList() ??
          const [],
      validationRules: json['validation_rules'] is Map
          ? (json['validation_rules'] as Map).cast<String, dynamic>()
          : const {},
    );
  }
}

class Campaign {
  final int id;
  final String title;
  final String category;
  final String description;
  final String? logoUrl;
  final String status;
  final String visibility;
  final bool allowDirectPublic;
  final String agentAccessStatus;
  final double commissionAmount;
  final String duplicateMobileScope;
  final bool providerOtpEnabled;
  final String? providerCode;
  final int priorityWeight;
  final bool isLive;
  final Map<String, dynamic> settings;
  final List<String> stages;
  final List<CampaignField> fields;

  const Campaign({
    required this.id,
    required this.title,
    required this.category,
    required this.description,
    this.logoUrl,
    required this.status,
    this.visibility = 'public',
    this.allowDirectPublic = false,
    this.agentAccessStatus = 'approved',
    required this.commissionAmount,
    required this.duplicateMobileScope,
    required this.providerOtpEnabled,
    this.providerCode,
    this.priorityWeight = 1,
    this.isLive = true,
    this.settings = const {},
    this.stages = const [],
    this.fields = const [],
  });

  bool get canSubmitLeads =>
      (visibility == 'public' && allowDirectPublic) ||
      agentAccessStatus == 'approved';

  String get completionPayoutMode =>
      (settings['completion_payout_mode'] ?? 'verify_and_credit').toString();

  bool get allowsDirectCredit => completionPayoutMode == 'verify_and_credit';

  String get brandingBadge {
    final s = (settings['branding_badge'] ?? '').toString().trim();
    return s.isNotEmpty ? s : '$category KYC';
  }

  String get brandingSubtitle {
    final s = (settings['branding_subtitle'] ?? '').toString().trim();
    return s.isNotEmpty ? s : description;
  }

  String get submitButtonLabel {
    final s = (settings['submit_button_label'] ?? '').toString().trim();
    return s.isNotEmpty ? s : 'Submit to Queue';
  }

  Map<String, dynamic> get coreFields => settings['core_fields'] is Map
      ? (settings['core_fields'] as Map).cast<String, dynamic>()
      : const {};

  Campaign copyWith({String? agentAccessStatus}) {
    return Campaign(
      id: id,
      title: title,
      category: category,
      description: description,
      logoUrl: logoUrl,
      status: status,
      visibility: visibility,
      allowDirectPublic: allowDirectPublic,
      agentAccessStatus: agentAccessStatus ?? this.agentAccessStatus,
      commissionAmount: commissionAmount,
      duplicateMobileScope: duplicateMobileScope,
      providerOtpEnabled: providerOtpEnabled,
      providerCode: providerCode,
      priorityWeight: priorityWeight,
      isLive: isLive,
      settings: settings,
      stages: stages,
      fields: fields,
    );
  }

  factory Campaign.fromJson(Map<String, dynamic> json) {
    final vis = (json['visibility'] ?? 'public').toString();
    final directPub = parseBool(json['allow_direct_public']);
    final acc =
        (json['agent_access_status'] ??
                ((vis == 'public' && directPub) ? 'approved' : 'none'))
            .toString();
    final st = (json['status'] ?? 'published').toString();
    return Campaign(
      id: parseInt(json['id']),
      title: (json['title'] ?? '').toString(),
      category: (json['category'] ?? 'General').toString(),
      description: (json['description'] ?? '').toString(),
      logoUrl: json['logo_url']?.toString(),
      status: st,
      visibility: vis,
      allowDirectPublic: directPub,
      agentAccessStatus: acc,
      commissionAmount: parseDouble(json['commission_amount']),
      duplicateMobileScope: (json['duplicate_mobile_scope'] ?? 'campaign')
          .toString(),
      providerOtpEnabled: parseBool(json['provider_otp_enabled']),
      providerCode: json['provider_code']?.toString(),
      priorityWeight: parseInt(json['priority_weight'], 1),
      isLive: json.containsKey('is_live')
          ? parseBool(json['is_live'], true)
          : st == 'published',
      settings: json['settings'] is Map
          ? (json['settings'] as Map).cast<String, dynamic>()
          : const {},
      stages:
          (json['stages'] as List?)?.map((e) => e.toString()).toList() ??
          const [
            'Submitted',
            'Queued',
            'Assigned',
            'Processing',
            'In Review',
            'Approved',
          ],
      fields:
          (json['fields'] as List?)
              ?.whereType<Map>()
              .map((e) => CampaignField.fromJson(e.cast<String, dynamic>()))
              .toList() ??
          const [],
    );
  }
}
