import '../../core/utils/json_parse.dart';

class AppNotification {
  final int id;
  final String eventType;
  final String title;
  final String body;
  final String? deepLink;
  final String? iconUrl;
  final String? imageUrl;
  final bool isRead;
  final String createdAt;

  const AppNotification({
    required this.id,
    required this.eventType,
    required this.title,
    required this.body,
    this.deepLink,
    this.iconUrl,
    this.imageUrl,
    required this.isRead,
    required this.createdAt,
  });

  factory AppNotification.fromJson(Map<String, dynamic> json) {
    final rawIcon = (json['icon_url'] ?? '').toString().trim();
    final rawImg = (json['image_url'] ?? '').toString().trim();
    return AppNotification(
      id: parseInt(json['id']),
      eventType: (json['event_type'] ?? '').toString(),
      title: (json['title'] ?? '').toString(),
      body: (json['body'] ?? '').toString(),
      deepLink: json['deep_link']?.toString(),
      iconUrl: rawIcon.isEmpty ? null : rawIcon,
      imageUrl: rawImg.isEmpty ? null : rawImg,
      isRead: parseBool(json['is_read']),
      createdAt: (json['created_at'] ?? '').toString(),
    );
  }

  AppNotification copyWith({bool? isRead}) {
    return AppNotification(
      id: id,
      eventType: eventType,
      title: title,
      body: body,
      deepLink: deepLink,
      iconUrl: iconUrl,
      imageUrl: imageUrl,
      isRead: isRead ?? this.isRead,
      createdAt: createdAt,
    );
  }
}
