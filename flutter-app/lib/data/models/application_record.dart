import '../../core/utils/json_parse.dart';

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

class ApplicationChatNote {
  final int id;
  final int userId;
  final String authorName;
  final String authorRole;
  final String note;
  final String createdAt;
  final String? readAt;

  const ApplicationChatNote({
    required this.id,
    required this.userId,
    required this.authorName,
    required this.authorRole,
    required this.note,
    required this.createdAt,
    this.readAt,
  });

  bool get isAgent => authorRole == 'field_agent';
  bool get isRead => readAt != null && readAt!.isNotEmpty;

  factory ApplicationChatNote.fromJson(Map<String, dynamic> json) {
    final rawReadAt = json['read_at']?.toString().trim();
    return ApplicationChatNote(
      id: parseInt(json['id']),
      userId: parseInt(json['user_id']),
      authorName: (json['author_name'] ?? 'Team').toString(),
      authorRole: (json['author_role'] ?? 'backend_manager').toString(),
      note: (json['note'] ?? '').toString(),
      createdAt: (json['created_at'] ?? '').toString(),
      readAt: (rawReadAt == null || rawReadAt.isEmpty) ? null : rawReadAt,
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
      id: parseInt(json['id']),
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
  final List<ApplicationChatNote> notes;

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
    this.notes = const [],
  });

  factory ApplicationRecord.fromJson(Map<String, dynamic> json) {
    return ApplicationRecord(
      id: parseInt(json['id']),
      appUid: (json['app_uid'] ?? '').toString(),
      campaignId: parseInt(json['campaign_id']),
      campaignTitle: (json['campaign_title'] ?? '').toString(),
      customerName: (json['customer_name'] ?? '').toString(),
      customerMobile: (json['customer_mobile'] ?? '').toString(),
      customerEmail: json['customer_email']?.toString(),
      status: (json['status'] ?? 'Submitted').toString(),
      queuePosition: parseIntOrNull(json['queue_position']),
      priority: parseInt(json['priority'], 1),
      verificationStatus: (json['verification_status'] ?? 'none').toString(),
      providerOtpEnabled: parseBool(json['provider_otp_enabled']),
      providerRef: json['provider_ref']?.toString(),
      commissionSnapshot: parseDouble(json['commission_snapshot']),
      managerName: json['manager_name']?.toString(),
      createdAt: (json['created_at'] ?? '').toString(),
      formData: json['form_data'] is Map ? (json['form_data'] as Map).cast<String, dynamic>() : const {},
      documents: (json['documents'] as List?)
              ?.whereType<Map>()
              .map((e) => ApplicationDocument.fromJson(e.cast<String, dynamic>()))
              .toList() ??
          const [],
      history: (json['history'] as List?)
              ?.whereType<Map>()
              .map((e) => ApplicationHistoryItem.fromJson(e.cast<String, dynamic>()))
              .toList() ??
          const [],
      notes: (json['notes'] as List?)
              ?.whereType<Map>()
              .map((e) => ApplicationChatNote.fromJson(e.cast<String, dynamic>()))
              .toList() ??
          const [],
    );
  }
}
