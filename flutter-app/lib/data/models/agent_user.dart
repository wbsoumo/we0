import '../../core/utils/json_parse.dart';

class AgentUser {
  final int id;
  final String? agentCode;
  final String fullName;
  final String mobile;
  final String? email;
  final String role;
  final String status;

  const AgentUser({
    required this.id,
    this.agentCode,
    required this.fullName,
    required this.mobile,
    this.email,
    required this.role,
    required this.status,
  });

  factory AgentUser.fromJson(Map<String, dynamic> json) {
    return AgentUser(
      id: parseInt(json['id']),
      agentCode: json['agent_code']?.toString(),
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
      agentCode: agentCode,
      fullName: fullName ?? this.fullName,
      mobile: mobile,
      email: email ?? this.email,
      role: role,
      status: status,
    );
  }
}
