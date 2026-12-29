import 'dart:async';
import 'dart:io';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:image_picker/image_picker.dart';
import '../../core/network/api_client.dart';
import '../../core/theme/app_theme.dart';
import '../../core/utils/app_feedback.dart';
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

class _ApplicationChatScreenState extends State<ApplicationChatScreen>
    with WidgetsBindingObserver {
  final _msgCtrl = TextEditingController();
  final _scrollCtrl = ScrollController();
  final _picker = ImagePicker();
  late ApplicationRecord _record;
  Timer? _pollTimer;
  bool _sending = false;
  bool _refreshing = false;
  bool _inForeground = true;
  String? _pendingFilePath;
  String? _pendingFileName;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _record = widget.application;
    _refresh();
    _startChatPoll();
  }

  void _startChatPoll() {
    _pollTimer?.cancel();
    if (_inForeground) {
      _pollTimer = Timer.periodic(
        const Duration(seconds: 3),
        (_) => _refresh(),
      );
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    final fg = state == AppLifecycleState.resumed;
    if (_inForeground == fg) return;
    _inForeground = fg;
    if (fg) {
      _refresh();
      _startChatPoll();
    } else {
      _pollTimer?.cancel();
    }
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _pollTimer?.cancel();
    _msgCtrl.dispose();
    _scrollCtrl.dispose();
    super.dispose();
  }

  Future<void> _refresh() async {
    if (_refreshing) return;
    _refreshing = true;
    try {
      final latest = await widget.store.fetchApplicationDetail(
        _record.id,
        markRead: true,
      );
      if (mounted) {
        setState(() => _record = latest);
      }
    } catch (_) {
    } finally {
      _refreshing = false;
    }
  }

  Future<void> _pickAttachment() async {
    final choice = await showModalBottomSheet<String>(
      context: context,
      backgroundColor: Colors.white,
      shape: const RoundedRectangleBorder(
        borderRadius: BorderRadius.vertical(top: Radius.circular(20)),
      ),
      builder: (ctx) => SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(16, 12, 16, 16),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              ListTile(
                leading: const Icon(
                  Icons.camera_alt_rounded,
                  color: AppColors.blue,
                ),
                title: const Text('Take Photo (Camera)'),
                onTap: () => Navigator.of(ctx).pop('camera'),
              ),
              ListTile(
                leading: const Icon(
                  Icons.photo_library_rounded,
                  color: AppColors.emerald,
                ),
                title: const Text('Photo from Gallery'),
                onTap: () => Navigator.of(ctx).pop('gallery'),
              ),
              ListTile(
                leading: const Icon(
                  Icons.picture_as_pdf_rounded,
                  color: AppColors.rose,
                ),
                title: const Text('PDF or Document File'),
                onTap: () => Navigator.of(ctx).pop('file'),
              ),
            ],
          ),
        ),
      ),
    );
    if (choice == null || !mounted) return;
    try {
      const maxBytes = 5 * 1024 * 1024;
      if (choice == 'camera' || choice == 'gallery') {
        final img = await _picker.pickImage(
          source: choice == 'camera' ? ImageSource.camera : ImageSource.gallery,
          imageQuality: 72,
          maxWidth: 1280,
          maxHeight: 1280,
        );
        if (img != null && mounted) {
          final bytes = await File(img.path).length();
          if (bytes > maxBytes) {
            if (mounted) {
              AppToast.show(
                context,
                'Image exceeds 5 MB limit (${(bytes / (1024 * 1024)).toStringAsFixed(1)} MB).',
                isError: true,
              );
            }
            return;
          }
          setState(() {
            _pendingFilePath = img.path;
            _pendingFileName = img.name;
          });
        }
      } else {
        const docChannel = MethodChannel('com.pulseflow.in/alert_sound');
        final res = await docChannel.invokeMapMethod<String, dynamic>(
          'pickDocument',
        );
        final path = res?['path']?.toString();
        final name = res?['name']?.toString();
        if (path != null && path.isNotEmpty && mounted) {
          final bytes = await File(path).length();
          if (bytes > maxBytes) {
            if (mounted) {
              AppToast.show(
                context,
                'Document exceeds 5 MB limit (${(bytes / (1024 * 1024)).toStringAsFixed(1)} MB).',
                isError: true,
              );
            }
            return;
          }
          setState(() {
            _pendingFilePath = path;
            _pendingFileName = (name != null && name.isNotEmpty)
                ? name
                : path.split('/').last;
          });
        }
      }
    } catch (e) {
      if (mounted) {
        AppToast.show(context, 'Attachment failed: $e', isError: true);
      }
    }
  }

  Future<void> _send() async {
    final text = _msgCtrl.text.trim();
    final filePath = _pendingFilePath;
    final fileName = _pendingFileName;
    if ((text.isEmpty && (filePath == null || filePath.isEmpty)) || _sending) {
      return;
    }
    setState(() => _sending = true);
    try {
      final updated = await widget.store.sendChatMessage(
        _record.id,
        text,
        filePath: filePath,
        fileName: fileName,
      );
      _msgCtrl.clear();
      if (mounted) {
        AppHaptics.success();
        setState(() {
          _record = updated;
          _pendingFilePath = null;
          _pendingFileName = null;
        });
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
        AppToast.show(
          context,
          e.toString().replaceFirst('Exception: ', ''),
          isError: true,
        );
      }
    } finally {
      if (mounted) setState(() => _sending = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final liveFromStore = widget.store.applications
        .where((a) => a.id == _record.id)
        .toList();
    final cur =
        liveFromStore.isNotEmpty &&
            liveFromStore.first.notes.length >= _record.notes.length
        ? liveFromStore.first
        : _record;

    final messages = cur.notes.toList().reversed.toList();

    return GlassScaffold(
      appBar: AppBar(
        title: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              cur.appUid,
              style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w800),
            ),
            Text(
              '${cur.campaignTitle}${cur.managerName != null ? ' • ${cur.managerName}' : ''}',
              style: const TextStyle(
                fontSize: 11.5,
                color: AppColors.textMuted,
              ),
            ),
          ],
        ),
        actions: [
          IconButton(
            tooltip: 'Application Details',
            icon: const Icon(Icons.info_rounded),
            onPressed: () {
              AppHaptics.tap();
              Navigator.of(context).push(
                MaterialPageRoute(
                  builder: (_) => ApplicationDetailScreen(
                    store: widget.store,
                    application: cur,
                  ),
                ),
              );
            },
          ),
        ],
      ),
      body: SafeArea(
        child: Column(
          children: [
            Padding(
              padding: const EdgeInsets.fromLTRB(14, 8, 14, 6),
              child: GlassCard(
                padding: const EdgeInsets.symmetric(
                  horizontal: 14,
                  vertical: 10,
                ),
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
                            style: const TextStyle(
                              fontWeight: FontWeight.w700,
                              fontSize: 13.5,
                            ),
                          ),
                          Text(
                            cur.queuePosition != null
                                ? 'Queue #${cur.queuePosition} • ${cur.customerMobile}'
                                : cur.customerMobile,
                            style: const TextStyle(
                              color: AppColors.textMuted,
                              fontSize: 12,
                            ),
                          ),
                        ],
                      ),
                    ),
                    StatusBadge(status: cur.status),
                  ],
                ),
              ),
            ),
            if (cur.pendingOtpRequest != null)
              Padding(
                padding: const EdgeInsets.symmetric(
                  horizontal: 14,
                  vertical: 4,
                ),
                child: GradientButton(
                  label: cur.latestWrongOtpRequest != null
                      ? 'Wrong OTP — Enter Fresh OTP'
                      : 'Enter Requested OTP',
                  icon: Icons.pin_rounded,
                  onPressed: () async {
                    final req = cur.pendingOtpRequest!;
                    final wrong = cur.latestWrongOtpRequest;
                    final updated = await showDialog<ApplicationRecord>(
                      context: context,
                      builder: (_) => CustomerOtpRequestDialog(
                        store: widget.store,
                        application: cur,
                        request: req,
                        isWrongRetry: wrong != null,
                        wrongReason: wrong?.wrongReason,
                      ),
                    );
                    if (updated != null && mounted) {
                      setState(() => _record = updated);
                    }
                  },
                ),
              ),
            if (cur.status == 'Verification Pending' && cur.providerOtpEnabled)
              Padding(
                padding: const EdgeInsets.symmetric(
                  horizontal: 14,
                  vertical: 4,
                ),
                child: GradientButton(
                  label: 'Verify Provider OTP',
                  icon: Icons.verified_user_rounded,
                  onPressed: () async {
                    final updated = await showDialog<ApplicationRecord>(
                      context: context,
                      builder: (_) => ProviderOtpDialog(
                        store: widget.store,
                        application: cur,
                      ),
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
                            icon: Icons.chat_rounded,
                            title:
                                'No messages yet. Message the processing manager here.',
                          ),
                        ],
                      )
                    : ListView.builder(
                        controller: _scrollCtrl,
                        padding: const EdgeInsets.symmetric(
                          horizontal: 14,
                          vertical: 10,
                        ),
                        itemCount: messages.length,
                        itemBuilder: (_, i) {
                          final m = messages[i];
                          if (m.isSystem) {
                            return Center(
                              child: Container(
                                margin: const EdgeInsets.only(bottom: 10),
                                padding: const EdgeInsets.symmetric(
                                  horizontal: 12,
                                  vertical: 6,
                                ),
                                decoration: BoxDecoration(
                                  color: m.messageType == 'otp_event'
                                      ? AppColors.blue.withValues(alpha: 0.12)
                                      : Colors.white.withValues(alpha: 0.9),
                                  borderRadius: BorderRadius.circular(999),
                                  border: Border.all(
                                    color: m.messageType == 'otp_event'
                                        ? AppColors.blue.withValues(alpha: 0.3)
                                        : const Color(0xFFE2E8F0),
                                  ),
                                ),
                                child: Text(
                                  m.note,
                                  textAlign: TextAlign.center,
                                  style: TextStyle(
                                    fontSize: 12,
                                    fontWeight: FontWeight.w600,
                                    color: m.messageType == 'otp_event'
                                        ? AppColors.blue
                                        : AppColors.textMuted,
                                  ),
                                ),
                              ),
                            );
                          }
                          final mine = m.isAgent;
                          final token = widget.store.apiClient.bearerToken;
                          final isImageAtt =
                              m.documentId != null &&
                              (m.attachmentMime ?? '').startsWith('image/');
                          return Align(
                            alignment: mine
                                ? Alignment.centerRight
                                : Alignment.centerLeft,
                            child: Container(
                              constraints: BoxConstraints(
                                maxWidth:
                                    MediaQuery.of(context).size.width * 0.78,
                              ),
                              margin: const EdgeInsets.only(bottom: 10),
                              padding: const EdgeInsets.symmetric(
                                horizontal: 14,
                                vertical: 10,
                              ),
                              decoration: BoxDecoration(
                                gradient: mine
                                    ? AppColors.primaryGradient
                                    : null,
                                color: mine
                                    ? null
                                    : Colors.white.withValues(alpha: 0.92),
                                borderRadius: BorderRadius.only(
                                  topLeft: const Radius.circular(16),
                                  topRight: const Radius.circular(16),
                                  bottomLeft: Radius.circular(mine ? 16 : 4),
                                  bottomRight: Radius.circular(mine ? 4 : 16),
                                ),
                                border: mine
                                    ? null
                                    : Border.all(
                                        color: const Color(0xFFE2E8F0),
                                      ),
                                boxShadow: [
                                  BoxShadow(
                                    color: Colors.black.withValues(alpha: 0.04),
                                    blurRadius: 10,
                                    offset: const Offset(0, 4),
                                  ),
                                ],
                              ),
                              child: Column(
                                crossAxisAlignment: mine
                                    ? CrossAxisAlignment.end
                                    : CrossAxisAlignment.start,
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
                                  if (m.documentId != null) ...[
                                    const SizedBox(height: 6),
                                    if (isImageAtt)
                                      ClipRRect(
                                        borderRadius: BorderRadius.circular(10),
                                        child: Image.network(
                                          '${ApiClient.baseUrl}/documents/${m.documentId}',
                                          headers: token != null
                                              ? {
                                                  'Authorization':
                                                      'Bearer $token',
                                                  'X-Auth-Token': token,
                                                }
                                              : null,
                                          height: 140,
                                          fit: BoxFit.cover,
                                          errorBuilder: (_, _, _) => Row(
                                            mainAxisSize: MainAxisSize.min,
                                            children: [
                                              const Icon(
                                                Icons.image_rounded,
                                                size: 16,
                                              ),
                                              const SizedBox(width: 4),
                                              Flexible(
                                                child: Text(
                                                  m.attachmentName ?? 'Image',
                                                  style: const TextStyle(
                                                    fontSize: 12,
                                                  ),
                                                ),
                                              ),
                                            ],
                                          ),
                                        ),
                                      )
                                    else
                                      Container(
                                        padding: const EdgeInsets.symmetric(
                                          horizontal: 10,
                                          vertical: 6,
                                        ),
                                        decoration: BoxDecoration(
                                          color: mine
                                              ? Colors.white.withValues(
                                                  alpha: 0.16,
                                                )
                                              : const Color(0xFFF1F5F9),
                                          borderRadius: BorderRadius.circular(
                                            10,
                                          ),
                                        ),
                                        child: Row(
                                          mainAxisSize: MainAxisSize.min,
                                          children: [
                                            Icon(
                                              isImageAtt
                                                  ? Icons.image_rounded
                                                  : Icons
                                                        .picture_as_pdf_rounded,
                                              size: 16,
                                              color: mine
                                                  ? Colors.white
                                                  : AppColors.rose,
                                            ),
                                            const SizedBox(width: 6),
                                            Flexible(
                                              child: Text(
                                                m.attachmentName ?? 'Document',
                                                maxLines: 1,
                                                overflow: TextOverflow.ellipsis,
                                                style: TextStyle(
                                                  fontSize: 12,
                                                  fontWeight: FontWeight.w600,
                                                  color: mine
                                                      ? Colors.white
                                                      : AppColors.textPrimary,
                                                ),
                                              ),
                                            ),
                                          ],
                                        ),
                                      ),
                                  ],
                                  const SizedBox(height: 3),
                                  Text(
                                    m.note,
                                    style: TextStyle(
                                      fontSize: 14,
                                      color: mine
                                          ? Colors.white
                                          : AppColors.textPrimary,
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
                                              ? Colors.white.withValues(
                                                  alpha: 0.72,
                                                )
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
                                              : Colors.white.withValues(
                                                  alpha: 0.75,
                                                ),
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
            if (_pendingFilePath != null)
              Container(
                padding: const EdgeInsets.symmetric(
                  horizontal: 14,
                  vertical: 6,
                ),
                color: Colors.white.withValues(alpha: 0.95),
                child: Row(
                  children: [
                    Icon(
                      (_pendingFileName ?? '').toLowerCase().endsWith('.pdf')
                          ? Icons.picture_as_pdf_rounded
                          : Icons.image_rounded,
                      size: 18,
                      color: AppColors.blue,
                    ),
                    const SizedBox(width: 8),
                    Expanded(
                      child: Text(
                        _pendingFileName ??
                            File(_pendingFilePath!).uri.pathSegments.last,
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: const TextStyle(
                          fontSize: 12.5,
                          fontWeight: FontWeight.w600,
                        ),
                      ),
                    ),
                    IconButton(
                      icon: const Icon(Icons.close_rounded, size: 18),
                      onPressed: () => setState(() {
                        _pendingFilePath = null;
                        _pendingFileName = null;
                      }),
                    ),
                  ],
                ),
              ),
            Container(
              padding: const EdgeInsets.fromLTRB(8, 8, 12, 12),
              decoration: BoxDecoration(
                color: Colors.white.withValues(alpha: 0.9),
                border: const Border(top: BorderSide(color: Color(0xFFE2E8F0))),
              ),
              child: Row(
                children: [
                  IconButton(
                    tooltip: 'Attach Image / PDF',
                    icon: const Icon(
                      Icons.attach_file_rounded,
                      color: AppColors.blue,
                    ),
                    onPressed: _sending ? null : _pickAttachment,
                  ),
                  Expanded(
                    child: TextField(
                      controller: _msgCtrl,
                      textInputAction: TextInputAction.send,
                      onSubmitted: (_) => _send(),
                      decoration: const InputDecoration(
                        hintText: 'Write message to manager...',
                        isDense: true,
                        contentPadding: EdgeInsets.symmetric(
                          horizontal: 14,
                          vertical: 12,
                        ),
                      ),
                    ),
                  ),
                  const SizedBox(width: 8),
                  FilledButton(
                    onPressed: _sending ? null : _send,
                    style: FilledButton.styleFrom(
                      padding: const EdgeInsets.symmetric(
                        horizontal: 16,
                        vertical: 14,
                      ),
                      shape: RoundedRectangleBorder(
                        borderRadius: BorderRadius.circular(14),
                      ),
                    ),
                    child: _sending
                        ? const SizedBox(
                            width: 18,
                            height: 18,
                            child: CircularProgressIndicator(
                              strokeWidth: 2,
                              color: Colors.white,
                            ),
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
