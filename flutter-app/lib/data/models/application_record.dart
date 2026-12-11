class ApplicationHistoryItem {
  final String? fromStatus;
  final String toStatus;
  final String? actorName;
  final String? note;
  final String createdAt;

  const ApplicationHistoryItem({
    this.fromStatus,
    required this.toStatus,
    this.actorName,
    this.note,
    required this.createdAt,
  });

  factory ApplicationHistoryItem.fromJson(Map<String, dynamic> json) {
    return ApplicationHistoryItem(
      fromStatus: json['from_status']?.toString(),
      toStatus: (json['to_status'] ?? '').toString(),
      actorName: json['actor_name']?.toString(),
      note: json['note']?.toString(),
      createdAt: (json['created_at'] ?? '').toString(),
    );
  }
}

class ApplicationDocument {
  final int id;
  final String fieldKey;
  final String originalName;
  final String mimeType;

  const ApplicationDocument({
    required this.id,
    required this.fieldKey,
    required this.originalName,
    required this.mimeType,
  });

  factory ApplicationDocument.fromJson(Map<String, dynamic> json) {
    return ApplicationDocument(
      id: (json['id'] as num?)?.toInt() ?? 0,
      fieldKey: (json['field_key'] ?? '').toString(),
      originalName: (json['original_name'] ?? '').toString(),
      mimeType: (json['mime_type'] ?? 'image/jpeg').toString(),
    );
  }
}

class ApplicationRecord {
  final int id;
  final String appUid;
  final int campaignId;
  final String campaignTitle;
  final String customerName;
  final String customerMobile;
  final String? customerEmail;
  final String status;
  final int? queuePosition;
  final int priority;
  final String verificationStatus;
  final bool providerOtpEnabled;
  final String? providerRef;
  final double commissionSnapshot;
  final String? managerName;
  final String createdAt;
  final Map<String, dynamic> formData;
  final List<ApplicationDocument> documents;
  final List<ApplicationHistoryItem> history;

  const ApplicationRecord({
    required this.id,
    required this.appUid,
    required this.campaignId,
    required this.campaignTitle,
    required this.customerName,
    required this.customerMobile,
    this.customerEmail,
    required this.status,
    this.queuePosition,
    this.priority = 1,
    required this.verificationStatus,
    required this.providerOtpEnabled,
    this.providerRef,
    required this.commissionSnapshot,
    this.managerName,
    required this.createdAt,
    this.formData = const {},
    this.documents = const [],
    this.history = const [],
  });

  factory ApplicationRecord.fromJson(Map<String, dynamic> json) {
    return ApplicationRecord(
      id: (json['id'] as num?)?.toInt() ?? 0,
      appUid: (json['app_uid'] ?? '').toString(),
      campaignId: (json['campaign_id'] as num?)?.toInt() ?? 0,
      campaignTitle: (json['campaign_title'] ?? '').toString(),
      customerName: (json['customer_name'] ?? '').toString(),
      customerMobile: (json['customer_mobile'] ?? '').toString(),
      customerEmail: json['customer_email']?.toString(),
      status: (json['status'] ?? 'Submitted').toString(),
      queuePosition: (json['queue_position'] as num?)?.toInt(),
      priority: (json['priority'] as num?)?.toInt() ?? 1,
      verificationStatus: (json['verification_status'] ?? 'none').toString(),
      providerOtpEnabled: json['provider_otp_enabled'] == true || json['provider_otp_enabled'] == 1,
      providerRef: json['provider_ref']?.toString(),
      commissionSnapshot: (json['commission_snapshot'] as num?)?.toDouble() ?? 0.0,
      managerName: json['manager_name']?.toString(),
      createdAt: (json['created_at'] ?? '').toString(),
      formData: (json['form_data'] as Map?)?.cast<String, dynamic>() ?? const {},
      documents: (json['documents'] as List?)
              ?.map((e) => ApplicationDocument.fromJson((e as Map).cast<String, dynamic>()))
              .toList() ??
          const [],
      history: (json['history'] as List?)
              ?.map((e) => ApplicationHistoryItem.fromJson((e as Map).cast<String, dynamic>()))
              .toList() ??
          const [],
    );
  }
}
