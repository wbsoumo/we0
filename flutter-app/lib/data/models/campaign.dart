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
      id: (json['id'] as num?)?.toInt() ?? 0,
      fieldKey: (json['field_key'] ?? '').toString(),
      label: (json['label'] ?? '').toString(),
      fieldType: type,
      isRequired: json['is_required'] == true || json['is_required'] == 1,
      options: (json['options'] as List?)?.map((e) => e.toString()).toList() ?? const [],
      validationRules: (json['validation_rules'] as Map?)?.cast<String, dynamic>() ?? const {},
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
  final double commissionAmount;
  final String duplicateMobileScope;
  final bool providerOtpEnabled;
  final String? providerCode;
  final int priorityWeight;
  final List<String> stages;
  final List<CampaignField> fields;

  const Campaign({
    required this.id,
    required this.title,
    required this.category,
    required this.description,
    this.logoUrl,
    required this.status,
    required this.commissionAmount,
    required this.duplicateMobileScope,
    required this.providerOtpEnabled,
    this.providerCode,
    this.priorityWeight = 1,
    this.stages = const [],
    this.fields = const [],
  });

  factory Campaign.fromJson(Map<String, dynamic> json) {
    return Campaign(
      id: (json['id'] as num?)?.toInt() ?? 0,
      title: (json['title'] ?? '').toString(),
      category: (json['category'] ?? 'General').toString(),
      description: (json['description'] ?? '').toString(),
      logoUrl: json['logo_url']?.toString(),
      status: (json['status'] ?? 'published').toString(),
      commissionAmount: (json['commission_amount'] as num?)?.toDouble() ?? 0.0,
      duplicateMobileScope: (json['duplicate_mobile_scope'] ?? 'campaign').toString(),
      providerOtpEnabled: json['provider_otp_enabled'] == true || json['provider_otp_enabled'] == 1,
      providerCode: json['provider_code']?.toString(),
      priorityWeight: (json['priority_weight'] as num?)?.toInt() ?? 1,
      stages: (json['stages'] as List?)?.map((e) => e.toString()).toList() ??
          const ['Submitted', 'Queued', 'Assigned', 'Processing', 'In Review', 'Approved'],
      fields: (json['fields'] as List?)
              ?.map((e) => CampaignField.fromJson((e as Map).cast<String, dynamic>()))
              .toList() ??
          const [],
    );
  }
}
