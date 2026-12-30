import '../../core/utils/json_parse.dart';
import 'campaign.dart';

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

class OtpRequestItem {
  final int id;
  final String requestUid;
  final int applicationId;
  final int sequenceNo;
  final String purposeLabel;
  final String status;
  final String? otpMasked;
  final String? wrongReason;
  final String? requestedByName;
  final String? submittedAt;
  final String? verifiedAt;
  final String? expiresAt;
  final String createdAt;

  const OtpRequestItem({
    required this.id,
    required this.requestUid,
    required this.applicationId,
    required this.sequenceNo,
    required this.purposeLabel,
    required this.status,
    this.otpMasked,
    this.wrongReason,
    this.requestedByName,
    this.submittedAt,
    this.verifiedAt,
    this.expiresAt,
    required this.createdAt,
  });

  bool get isPending => status == 'pending';
  bool get isWrong => status == 'wrong_otp';

  factory OtpRequestItem.fromJson(Map<String, dynamic> json) {
    return OtpRequestItem(
      id: parseInt(json['id']),
      requestUid: (json['request_uid'] ?? '').toString(),
      applicationId: parseInt(json['application_id']),
      sequenceNo: parseInt(json['sequence_no'], 1),
      purposeLabel: (json['purpose_label'] ?? 'Customer OTP').toString(),
      status: (json['status'] ?? 'pending').toString(),
      otpMasked: json['otp_masked']?.toString(),
      wrongReason: json['wrong_reason']?.toString(),
      requestedByName: json['requested_by_name']?.toString(),
      submittedAt: json['submitted_at']?.toString(),
      verifiedAt: json['verified_at']?.toString(),
      expiresAt: json['expires_at']?.toString(),
      createdAt: (json['created_at'] ?? '').toString(),
    );
  }
}

class ApplicationChatNote {
  final int id;
  final int userId;
  final String authorName;
  final String authorRole;
  final String messageType;
  final String note;
  final int? documentId;
  final String? attachmentName;
  final String? attachmentMime;
  final String createdAt;
  final String? readAt;

  const ApplicationChatNote({
    required this.id,
    required this.userId,
    required this.authorName,
    required this.authorRole,
    this.messageType = 'text',
    required this.note,
    this.documentId,
    this.attachmentName,
    this.attachmentMime,
    required this.createdAt,
    this.readAt,
  });

  bool get isAgent => authorRole == 'field_agent';
  bool get isSystem => messageType == 'system' || messageType == 'otp_event';
  bool get isRead => readAt != null && readAt!.isNotEmpty;

  factory ApplicationChatNote.fromJson(Map<String, dynamic> json) {
    final rawReadAt = json['read_at']?.toString().trim();
    return ApplicationChatNote(
      id: parseInt(json['id']),
      userId: parseInt(json['user_id']),
      authorName: (json['author_name'] ?? 'Team').toString(),
      authorRole: (json['author_role'] ?? 'backend_manager').toString(),
      messageType: (json['message_type'] ?? 'text').toString(),
      note: (json['note'] ?? '').toString(),
      documentId: parseIntOrNull(json['document_id']),
      attachmentName: json['attachment_name']?.toString(),
      attachmentMime: json['attachment_mime']?.toString(),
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
  final int fileSize;

  const ApplicationDocument({
    required this.id,
    required this.fieldKey,
    required this.originalName,
    required this.mimeType,
    this.fileSize = 0,
  });

  factory ApplicationDocument.fromJson(Map<String, dynamic> json) {
    return ApplicationDocument(
      id: parseInt(json['id']),
      fieldKey: (json['field_key'] ?? '').toString(),
      originalName: (json['original_name'] ?? '').toString(),
      mimeType: (json['mime_type'] ?? 'image/jpeg').toString(),
      fileSize: parseInt(json['file_size']),
    );
  }
}

class ApplicationReview {
  final int id;
  final int applicationId;
  final int overallRating;
  final int qBehavior;
  final int qProfessionalism;
  final int qCommunication;
  final int qSpeed;
  final String? adminMessage;
  final String? reviewerName;
  final String? revieweeName;
  final String createdAt;

  const ApplicationReview({
    required this.id,
    required this.applicationId,
    required this.overallRating,
    required this.qBehavior,
    required this.qProfessionalism,
    required this.qCommunication,
    required this.qSpeed,
    this.adminMessage,
    this.reviewerName,
    this.revieweeName,
    this.createdAt = '',
  });

  factory ApplicationReview.fromJson(Map<String, dynamic> json) {
    return ApplicationReview(
      id: parseInt(json['id']),
      applicationId: parseInt(json['application_id']),
      overallRating: parseInt(json['overall_rating'], 5),
      qBehavior: parseInt(json['q_behavior'], 5),
      qProfessionalism: parseInt(json['q_professionalism'], 5),
      qCommunication: parseInt(json['q_communication'], 5),
      qSpeed: parseInt(json['q_speed'], 5),
      adminMessage: json['admin_message']?.toString(),
      reviewerName: json['reviewer_name']?.toString(),
      revieweeName: json['reviewee_name']?.toString(),
      createdAt: (json['created_at'] ?? '').toString(),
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
  final String? sessionAction;
  final int? queuePosition;
  final int priority;
  final String verificationStatus;
  final bool providerOtpEnabled;
  final String? providerRef;
  final double commissionSnapshot;
  final String? managerName;
  final String? completedAt;
  final String? agentCompletedAt;
  final String? reviewUrl;
  final bool canAgentMarkComplete;
  final bool hasMyReview;
  final ApplicationReview? myReview;
  final String createdAt;
  final Map<String, dynamic> formData;
  final List<ApplicationDocument> documents;
  final List<ApplicationHistoryItem> history;
  final List<ApplicationChatNote> notes;
  final List<OtpRequestItem> otpRequests;
  final List<CampaignField> fields;
  final Map<String, dynamic> coreFields;

  const ApplicationRecord({
    required this.id,
    required this.appUid,
    required this.campaignId,
    required this.campaignTitle,
    required this.customerName,
    required this.customerMobile,
    this.customerEmail,
    required this.status,
    this.sessionAction,
    this.queuePosition,
    this.priority = 1,
    required this.verificationStatus,
    required this.providerOtpEnabled,
    this.providerRef,
    required this.commissionSnapshot,
    this.managerName,
    this.completedAt,
    this.agentCompletedAt,
    this.reviewUrl,
    this.canAgentMarkComplete = false,
    this.hasMyReview = false,
    this.myReview,
    required this.createdAt,
    this.formData = const {},
    this.documents = const [],
    this.history = const [],
    this.notes = const [],
    this.otpRequests = const [],
    this.fields = const [],
    this.coreFields = const {},
  });

  bool get requiresDocuments => status == 'Documents Required';

  bool get isSessionCompleted =>
      (agentCompletedAt != null && agentCompletedAt!.isNotEmpty) ||
      (completedAt != null && completedAt!.isNotEmpty);

  bool get canShowMarkCompletedButton =>
      canAgentMarkComplete && !isSessionCompleted;

  bool get isChatClosed =>
      isSessionCompleted || status == 'Approved' || status == 'Rejected';

  bool get hasManagerStarted => !const [
    'Draft',
    'New',
    'Submitted',
    'Queued',
    'Assigned',
    'Re-Verify',
  ].contains(status);

  String? get documentsRequestRemark {
    for (final h in history) {
      if (h.toStatus == 'Documents Required' && (h.note ?? '').trim().isNotEmpty) {
        return h.note!.trim();
      }
    }
    for (final n in notes) {
      if (!n.isAgent && !n.isSystem && n.note.trim().isNotEmpty) {
        return n.note.trim();
      }
    }
    return null;
  }

  OtpRequestItem? get pendingOtpRequest {
    for (final r in otpRequests) {
      if (r.isPending) return r;
    }
    return null;
  }

  OtpRequestItem? get latestWrongOtpRequest {
    final pending = pendingOtpRequest;
    if (pending == null) return null;
    for (final r in otpRequests) {
      if (r.id == pending.id) continue;
      if (r.isWrong &&
          r.sequenceNo == pending.sequenceNo - 1 &&
          r.purposeLabel.trim().toLowerCase() ==
              pending.purposeLabel.trim().toLowerCase()) {
        return r;
      }
      if (r.sequenceNo < pending.sequenceNo) break;
    }
    return null;
  }

  factory ApplicationRecord.fromJson(Map<String, dynamic> json) {
    return ApplicationRecord(
      id: parseInt(json['id']),
      appUid: (json['app_uid'] ?? '').toString(),
      campaignId: parseInt(json['campaign_id']),
      campaignTitle: (json['campaign_title'] ?? '').toString(),
      customerName: (json['customer_name'] ?? '').toString(),
      customerMobile: (json['customer_mobile'] ?? '').toString(),
      customerEmail: json['customer_email']?.toString(),
      status: (json['status'] ?? 'New').toString(),
      sessionAction: json['session_action']?.toString(),
      queuePosition: parseIntOrNull(json['queue_position']),
      priority: parseInt(json['priority'], 1),
      verificationStatus: (json['verification_status'] ?? 'none').toString(),
      providerOtpEnabled: parseBool(json['provider_otp_enabled']),
      providerRef: json['provider_ref']?.toString(),
      commissionSnapshot: parseDouble(json['commission_snapshot']),
      managerName: json['manager_name']?.toString(),
      completedAt: json['completed_at']?.toString(),
      agentCompletedAt: json['agent_completed_at']?.toString(),
      reviewUrl: json['review_url']?.toString(),
      canAgentMarkComplete: parseBool(json['can_agent_mark_complete']),
      hasMyReview: parseBool(json['has_my_review']),
      myReview: json['my_review'] is Map
          ? ApplicationReview.fromJson(
              (json['my_review'] as Map).cast<String, dynamic>(),
            )
          : null,
      createdAt: (json['created_at'] ?? '').toString(),
      formData: json['form_data'] is Map
          ? (json['form_data'] as Map).cast<String, dynamic>()
          : const {},
      documents:
          (json['documents'] as List?)
              ?.whereType<Map>()
              .map(
                (e) => ApplicationDocument.fromJson(e.cast<String, dynamic>()),
              )
              .toList() ??
          const [],
      history:
          (json['history'] as List?)
              ?.whereType<Map>()
              .map(
                (e) =>
                    ApplicationHistoryItem.fromJson(e.cast<String, dynamic>()),
              )
              .toList() ??
          const [],
      notes:
          (json['notes'] as List?)
              ?.whereType<Map>()
              .map(
                (e) => ApplicationChatNote.fromJson(e.cast<String, dynamic>()),
              )
              .toList() ??
          const [],
      otpRequests:
          (json['otp_requests'] as List?)
              ?.whereType<Map>()
              .map((e) => OtpRequestItem.fromJson(e.cast<String, dynamic>()))
              .toList() ??
          const [],
      fields:
          (json['fields'] as List?)
              ?.whereType<Map>()
              .map((e) => CampaignField.fromJson(e.cast<String, dynamic>()))
              .toList() ??
          const [],
      coreFields: json['core_fields'] is Map
          ? (json['core_fields'] as Map).cast<String, dynamic>()
          : const {},
    );
  }
}
