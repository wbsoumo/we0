class WalletSummary {
  final String currency;
  final double totalCredits;
  final double totalDebits;
  final double pendingWithdrawals;
  final double availableBalance;

  const WalletSummary({
    required this.currency,
    required this.totalCredits,
    required this.totalDebits,
    required this.pendingWithdrawals,
    required this.availableBalance,
  });

  factory WalletSummary.fromJson(Map<String, dynamic> json) {
    return WalletSummary(
      currency: (json['currency'] ?? 'INR').toString(),
      totalCredits: (json['total_credits'] as num?)?.toDouble() ?? 0.0,
      totalDebits: (json['total_debits'] as num?)?.toDouble() ?? 0.0,
      pendingWithdrawals: (json['pending_withdrawals'] as num?)?.toDouble() ?? 0.0,
      availableBalance: (json['available_balance'] as num?)?.toDouble() ?? 0.0,
    );
  }
}

class WalletTransaction {
  final int id;
  final String txType;
  final String category;
  final double amount;
  final String referenceId;
  final String description;
  final String createdAt;

  const WalletTransaction({
    required this.id,
    required this.txType,
    required this.category,
    required this.amount,
    required this.referenceId,
    required this.description,
    required this.createdAt,
  });

  factory WalletTransaction.fromJson(Map<String, dynamic> json) {
    return WalletTransaction(
      id: (json['id'] as num?)?.toInt() ?? 0,
      txType: (json['tx_type'] ?? 'credit').toString(),
      category: (json['category'] ?? 'commission').toString(),
      amount: (json['amount'] as num?)?.toDouble() ?? 0.0,
      referenceId: (json['reference_id'] ?? '').toString(),
      description: (json['description'] ?? '').toString(),
      createdAt: (json['created_at'] ?? '').toString(),
    );
  }
}

class WithdrawalRequest {
  final int id;
  final String requestUid;
  final double amount;
  final String payoutMethod;
  final String payoutAccount;
  final String status;
  final String? paymentReference;
  final String createdAt;

  const WithdrawalRequest({
    required this.id,
    required this.requestUid,
    required this.amount,
    required this.payoutMethod,
    required this.payoutAccount,
    required this.status,
    this.paymentReference,
    required this.createdAt,
  });

  factory WithdrawalRequest.fromJson(Map<String, dynamic> json) {
    final details = (json['payout_details'] as Map?)?.cast<String, dynamic>() ?? const {};
    return WithdrawalRequest(
      id: (json['id'] as num?)?.toInt() ?? 0,
      requestUid: (json['request_uid'] ?? '').toString(),
      amount: (json['amount'] as num?)?.toDouble() ?? 0.0,
      payoutMethod: (json['payout_method'] ?? 'bank_transfer').toString(),
      payoutAccount: (details['account'] ?? json['payout_account'] ?? '').toString(),
      status: (json['status'] ?? 'pending').toString(),
      paymentReference: json['payment_reference']?.toString(),
      createdAt: (json['created_at'] ?? '').toString(),
    );
  }
}
