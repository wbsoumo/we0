import 'dart:async';
import 'package:flutter/material.dart';
import '../../core/theme/app_theme.dart';
import '../../core/widgets/glass_card.dart';
import '../../data/models/application_record.dart';
import '../../state/agent_store.dart';
import 'application_history_screen.dart';
import 'provider_otp_dialog.dart';

class ApplicationChatScreen extends StatefulWidget {
  final AgentStore store;
  final ApplicationRecord application;

  const ApplicationChatScreen({
    super.key,
    required this.store,
    required this.application,
  });

  @override
  State<ApplicationChatScreen> createState() => _ApplicationChatScreenState();
}

class _ApplicationChatScreenState extends State<ApplicationChatScreen> {
  final _msgCtrl = TextEditingController();
  final _scrollCtrl = ScrollController();
  late ApplicationRecord _record;
  Timer? _pollTimer;
  bool _sending = false;

  @override
  void initState() {
    super.initState();
    _record = widget.application;
    _refresh();
    if (!widget.store.previewMode) {
      _pollTimer = Timer.periodic(const Duration(seconds: 2), (_) => _refresh());
    }
  }

  @override
  void dispose() {
    _pollTimer?.cancel();
    _msgCtrl.dispose();
    _scrollCtrl.dispose();
    super.dispose();
  }

  Future<void> _refresh() async {
    try {
      final latest = await widget.store.fetchApplicationDetail(_record.id, markRead: true);
      if (mounted) {
        setState(() => _record = latest);
      }
    } catch (_) {}
  }

  Future<void> _send() async {
    final text = _msgCtrl.text.trim();
    if (text.isEmpty || _sending) return;
    setState(() => _sending = true);
    try {
      final updated = await widget.store.sendChatMessage(_record.id, text);
      _msgCtrl.clear();
      if (mounted) {
        setState(() => _record = updated);
        WidgetsBinding.instance.addPostFrameCallback((_) {
          if (_scrollCtrl.hasClients) {
            _scrollCtrl.animateTo(
              _scrollCtrl.position.maxScrollExtent,
              duration: const Duration(milliseconds: 220),
              curve: Curves.easeOut,
            );
          }
        });
      }
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
        );
      }
    } finally {
      if (mounted) setState(() => _sending = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final liveFromStore = widget.store.applications.where((a) => a.id == _record.id).toList();
    final cur = liveFromStore.isNotEmpty && liveFromStore.first.notes.length >= _record.notes.length
        ? liveFromStore.first
        : _record;

    final messages = cur.notes.toList().reversed.toList();

    return GlassScaffold(
      appBar: AppBar(
        title: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(cur.appUid, style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w800)),
            Text(
              '${cur.campaignTitle}${cur.managerName != null ? ' • ${cur.managerName}' : ''}',
              style: const TextStyle(fontSize: 11.5, color: AppColors.textMuted),
            ),
          ],
        ),
        actions: [
          IconButton(
            tooltip: 'Application Details',
            icon: const Icon(Icons.info_outline_rounded),
            onPressed: () => Navigator.of(context).push(
              MaterialPageRoute(
                builder: (_) => ApplicationDetailScreen(store: widget.store, application: cur),
              ),
            ),
          ),
        ],
      ),
      body: SafeArea(
        child: Column(
          children: [
            Padding(
              padding: const EdgeInsets.fromLTRB(14, 8, 14, 6),
              child: GlassCard(
                padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
                radius: 16,
                child: Row(
                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                  children: [
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            cur.customerName,
                            style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 13.5),
                          ),
                          Text(
                            cur.queuePosition != null
                                ? 'Queue #${cur.queuePosition} • ${cur.customerMobile}'
                                : cur.customerMobile,
                            style: const TextStyle(color: AppColors.textMuted, fontSize: 12),
                          ),
                        ],
                      ),
                    ),
                    StatusBadge(status: cur.status),
                  ],
                ),
              ),
            ),
            if (cur.status == 'Verification Pending' && cur.providerOtpEnabled)
              Padding(
                padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 4),
                child: GradientButton(
                  label: 'Verify Provider OTP',
                  icon: Icons.verified_user_rounded,
                  onPressed: () async {
                    final updated = await showDialog<ApplicationRecord>(
                      context: context,
                      builder: (_) => ProviderOtpDialog(store: widget.store, application: cur),
                    );
                    if (updated != null && mounted) {
                      setState(() => _record = updated);
                    }
                  },
                ),
              ),
            Expanded(
              child: RefreshIndicator(
                onRefresh: _refresh,
                child: messages.isEmpty
                    ? ListView(
                        padding: const EdgeInsets.all(24),
                        children: const [
                          SizedBox(height: 36),
                          EmptyStateView(
                            icon: Icons.chat_bubble_outline_rounded,
                            title: 'No messages yet. Message the processing manager here.',
                          ),
                        ],
                      )
                    : ListView.builder(
                        controller: _scrollCtrl,
                        padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
                        itemCount: messages.length,
                        itemBuilder: (_, i) {
                          final m = messages[i];
                          final mine = m.isAgent;
                          return Align(
                            alignment: mine ? Alignment.centerRight : Alignment.centerLeft,
                            child: Container(
                              constraints: BoxConstraints(
                                maxWidth: MediaQuery.of(context).size.width * 0.78,
                              ),
                              margin: const EdgeInsets.only(bottom: 10),
                              padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
                              decoration: BoxDecoration(
                                gradient: mine ? AppColors.primaryGradient : null,
                                color: mine ? null : Colors.white.withValues(alpha: 0.92),
                                borderRadius: BorderRadius.only(
                                  topLeft: const Radius.circular(16),
                                  topRight: const Radius.circular(16),
                                  bottomLeft: Radius.circular(mine ? 16 : 4),
                                  bottomRight: Radius.circular(mine ? 4 : 16),
                                ),
                                border: mine
                                    ? null
                                    : Border.all(color: const Color(0xFFE2E8F0)),
                                boxShadow: [
                                  BoxShadow(
                                    color: Colors.black.withValues(alpha: 0.04),
                                    blurRadius: 10,
                                    offset: const Offset(0, 4),
                                  ),
                                ],
                              ),
                              child: Column(
                                crossAxisAlignment:
                                    mine ? CrossAxisAlignment.end : CrossAxisAlignment.start,
                                children: [
                                  Text(
                                    mine ? 'You' : m.authorName,
                                    style: TextStyle(
                                      fontSize: 11,
                                      fontWeight: FontWeight.w700,
                                      color: mine
                                          ? Colors.white.withValues(alpha: 0.85)
                                          : AppColors.blue,
                                    ),
                                  ),
                                  const SizedBox(height: 3),
                                  Text(
                                    m.note,
                                    style: TextStyle(
                                      fontSize: 14,
                                      color: mine ? Colors.white : AppColors.textPrimary,
                                    ),
                                  ),
                                  const SizedBox(height: 4),
                                  Row(
                                    mainAxisSize: MainAxisSize.min,
                                    children: [
                                      Text(
                                        m.createdAt.length >= 16
                                            ? m.createdAt.substring(11, 16)
                                            : m.createdAt,
                                        style: TextStyle(
                                          fontSize: 10,
                                          color: mine
                                              ? Colors.white.withValues(alpha: 0.72)
                                              : AppColors.textMuted,
                                        ),
                                      ),
                                      if (mine) ...[
                                        const SizedBox(width: 4),
                                        Icon(
                                          Icons.done_all_rounded,
                                          size: 15,
                                          color: m.isRead
                                              ? const Color(0xFF38BDF8)
                                              : Colors.white.withValues(alpha: 0.75),
                                        ),
                                      ],
                                    ],
                                  ),
                                ],
                              ),
                            ),
                          );
                        },
                      ),
              ),
            ),
            Container(
              padding: const EdgeInsets.fromLTRB(12, 8, 12, 12),
              decoration: BoxDecoration(
                color: Colors.white.withValues(alpha: 0.9),
                border: const Border(top: BorderSide(color: Color(0xFFE2E8F0))),
              ),
              child: Row(
                children: [
                  Expanded(
                    child: TextField(
                      controller: _msgCtrl,
                      textInputAction: TextInputAction.send,
                      onSubmitted: (_) => _send(),
                      decoration: const InputDecoration(
                        hintText: 'Write message to manager...',
                        isDense: true,
                        contentPadding: EdgeInsets.symmetric(horizontal: 14, vertical: 12),
                      ),
                    ),
                  ),
                  const SizedBox(width: 8),
                  FilledButton(
                    onPressed: _sending ? null : _send,
                    style: FilledButton.styleFrom(
                      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 14),
                      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                    ),
                    child: _sending
                        ? const SizedBox(
                            width: 18,
                            height: 18,
                            child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white),
                          )
                        : const Icon(Icons.send_rounded, size: 19),
                  ),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}
