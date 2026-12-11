import '../../core/utils/json_parse.dart';

class AgentUser {
  final int id;
  final String fullName;
  final String mobile;
  final String? email;
  final String role;
  final String status;

  const AgentUser({
    required this.id,
    required this.fullName,
    required this.mobile,
    this.email,
    required this.role,
    required this.status,
  });

  factory AgentUser.fromJson(Map<String, dynamic> json) {
    return AgentUser(
      id: parseInt(json['id']),
      fullName: (json['full_name'] ?? '').toString(),
      mobile: (json['mobile'] ?? '').toString(),
      email: json['email']?.toString(),
      role: (json['role'] ?? 'field_agent').toString(),
      status: (json['status'] ?? 'active').toString(),
    );
  }

  AgentUser copyWith({String? fullName, String? email}) {
    return AgentUser(
      id: id,
      fullName: fullName ?? this.fullName,
      mobile: mobile,
      email: email ?? this.email,
      role: role,
      status: status,
    );
  }
}
