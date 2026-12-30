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
import 'document_resubmit_screen.dart';
import 'provider_otp_dialog.dart';
import 'review_feedback_screen.dart';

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
  int _lastMessageCount = 0;
  String? _pendingFilePath;
  String? _pendingFileName;
  bool _uploadingAttachment = false;
  double _uploadProgress = 0.0;
  ApplicationDocument? _uploadedDocument;
  bool _markingCompleted = false;

  Future<void> _openReviewScreen(ApplicationRecord cur) async {
    AppHaptics.tap();
    final updated = await Navigator.of(context).push<ApplicationRecord>(
      MaterialPageRoute(
        builder: (_) => ReviewFeedbackScreen(
          store: widget.store,
          application: cur,
        ),
      ),
    );
    if (updated != null && mounted) {
      setState(() => _record = updated);
    }
  }

  Future<void> _markCompleted(ApplicationRecord cur) async {
    if (_markingCompleted) return;
    setState(() => _markingCompleted = true);
    AppHaptics.tap();
    try {
      final updated = await widget.store.markSessionCompleted(cur.id);
      if (!mounted) return;
      AppHaptics.success();
      setState(() => _record = updated);
      AppToast.show(context, 'Marked as completed! Tap the review link to rate.');
    } catch (e) {
      if (!mounted) return;
      AppToast.show(context, e.toString(), isError: true);
    } finally {
      if (mounted) setState(() => _markingCompleted = false);
    }
  }
  String? _uploadError;
  int _uploadGen = 0;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _record = widget.application;
    _lastMessageCount = _record.notes.length;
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
        final hasNew = latest.notes.length > _lastMessageCount;
        _lastMessageCount = latest.notes.length;
        setState(() => _record = latest);
        if (hasNew) {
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
      const maxBytes = 10 * 1024 * 1024;
      if (choice == 'camera' || choice == 'gallery') {
        final img = await _picker.pickImage(
          source: choice == 'camera' ? ImageSource.camera : ImageSource.gallery,
          imageQuality: 78,
          maxWidth: 1600,
          maxHeight: 1600,
        );
        if (img != null && mounted) {
          final bytes = File(img.path).lengthSync();
          if (bytes <= 0) {
            if (mounted) {
              AppToast.show(context, 'Selected photo is empty.', isError: true);
            }
            return;
          }
          if (bytes > maxBytes) {
            if (mounted) {
              AppToast.show(
                context,
                'Image exceeds 10 MB limit (${(bytes / (1024 * 1024)).toStringAsFixed(1)} MB).',
                isError: true,
              );
            }
            return;
          }
          AppHaptics.tap();
          _beginAttachmentUpload(img.path, img.name);
        }
      } else {
        const docChannel = MethodChannel('com.pulseflow.in/alert_sound');
        final res = await docChannel.invokeMapMethod<String, dynamic>(
          'pickDocument',
        );
        final path = res?['path']?.toString();
        final name = res?['name']?.toString();
        if (path != null && path.isNotEmpty && mounted) {
          final bytes = File(path).lengthSync();
          if (bytes <= 0) {
            if (mounted) {
              AppToast.show(
                context,
                'Selected document is empty.',
                isError: true,
              );
            }
            return;
          }
          if (bytes > maxBytes) {
            if (mounted) {
              AppToast.show(
                context,
                'Document exceeds 10 MB limit (${(bytes / (1024 * 1024)).toStringAsFixed(1)} MB).',
                isError: true,
              );
            }
            return;
          }
          AppHaptics.tap();
          _beginAttachmentUpload(
            path,
            (name != null && name.isNotEmpty) ? name : path.split('/').last,
          );
        }
      }
    } on PlatformException catch (e) {
      if (mounted) {
        AppToast.show(
          context,
          e.message ?? 'Unable to open picker.',
          isError: true,
        );
      }
    } catch (e) {
      if (mounted) {
        AppToast.show(context, 'Attachment failed: $e', isError: true);
      }
    }
  }

  Future<void> _beginAttachmentUpload(String path, String name) async {
    final gen = ++_uploadGen;
    setState(() {
      _pendingFilePath = path;
      _pendingFileName = name;
      _uploadingAttachment = true;
      _uploadProgress = 0.05;
      _uploadedDocument = null;
      _uploadError = null;
    });
    try {
      final doc = await widget.store.uploadChatAttachment(
        _record.id,
        path,
        fileName: name,
        onProgress: (p) {
          if (mounted && gen == _uploadGen) {
            setState(() => _uploadProgress = p);
          }
        },
      );
      if (mounted && gen == _uploadGen) {
        AppHaptics.success();
        setState(() {
          _uploadingAttachment = false;
          _uploadProgress = 1.0;
          _uploadedDocument = doc;
          _uploadError = null;
        });
      }
    } catch (e) {
      if (mounted && gen == _uploadGen) {
        AppHaptics.error();
        setState(() {
          _uploadingAttachment = false;
          _uploadProgress = 0.0;
          _uploadedDocument = null;
          _uploadError = e.toString().replaceFirst('Exception: ', '');
        });
      }
    }
  }

  void _clearPendingAttachment() {
    _uploadGen++;
    setState(() {
      _pendingFilePath = null;
      _pendingFileName = null;
      _uploadingAttachment = false;
      _uploadProgress = 0.0;
      _uploadedDocument = null;
      _uploadError = null;
    });
  }

  void _openChatImageViewer(int documentId, String title, String? token) {
    final url = '${ApiClient.baseUrl}/documents/$documentId';
    showDialog<void>(
      context: context,
      builder: (dCtx) => Dialog(
        insetPadding: const EdgeInsets.all(16),
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Row(
                mainAxisAlignment: MainAxisAlignment.spaceBetween,
                children: [
                  Expanded(
                    child: Text(
                      title,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: const TextStyle(fontWeight: FontWeight.w700),
                    ),
                  ),
                  IconButton(
                    icon: const Icon(Icons.close_rounded),
                    onPressed: () => Navigator.of(dCtx).pop(),
                  ),
                ],
              ),
              const SizedBox(height: 8),
              ConstrainedBox(
                constraints: const BoxConstraints(maxHeight: 420),
                child: InteractiveViewer(
                  child: Image.network(
                    url,
                    headers: token != null
                        ? {
                            'Authorization': 'Bearer $token',
                            'X-Auth-Token': token,
                          }
                        : null,
                    fit: BoxFit.contain,
                    errorBuilder: (_, _, _) =>
                        const Text('Unable to load image preview.'),
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }

  Future<void> _openChatDocumentViewer(
    int documentId,
    String fileName,
    String mime,
  ) async {
    AppHaptics.tap();
    AppToast.show(context, 'Opening $fileName...');
    try {
      final bytes = await widget.store.apiClient.getBytes(
        'documents/$documentId',
      );
      final safe = fileName.replaceAll(RegExp(r'[^A-Za-z0-9._-]'), '_');
      final tmp = File('${Directory.systemTemp.path}/pf_${documentId}_$safe');
      await tmp.writeAsBytes(bytes, flush: true);
      const docChannel = MethodChannel('com.pulseflow.in/alert_sound');
      await docChannel.invokeMethod('openFile', {
        'path': tmp.path,
        'mime': mime,
      });
    } catch (e) {
      if (mounted) {
        AppToast.show(
          context,
          e.toString().replaceFirst('Exception: ', ''),
          isError: true,
        );
      }
    }
  }

  Future<void> _send() async {
    final text = _msgCtrl.text.trim();
    final uploadedDoc = _uploadedDocument;
    if (_sending || _uploadingAttachment || _uploadError != null) {
      return;
    }
    if (text.isEmpty && uploadedDoc == null) {
      return;
    }
    setState(() => _sending = true);
    try {
      final updated = await widget.store.sendChatMessage(
        _record.id,
        text,
        documentId: uploadedDoc?.id,
      );
      _msgCtrl.clear();
      if (mounted) {
        AppHaptics.success();
        _uploadGen++;
        setState(() {
          _record = updated;
          _lastMessageCount = updated.notes.length;
          _pendingFilePath = null;
          _pendingFileName = null;
          _uploadingAttachment = false;
          _uploadProgress = 0.0;
          _uploadedDocument = null;
          _uploadError = null;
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
            if (cur.canShowMarkCompletedButton)
              Padding(
                padding: const EdgeInsets.symmetric(
                  horizontal: 14,
                  vertical: 4,
                ),
                child: GlassCard(
                  padding: const EdgeInsets.symmetric(
                    horizontal: 14,
                    vertical: 10,
                  ),
                  radius: 16,
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      if ((cur.sessionAction ?? '').isNotEmpty)
                        Padding(
                          padding: const EdgeInsets.only(bottom: 8),
                          child: Text(
                            'Manager selected action: ${cur.sessionAction!.replaceAll('_', ' ').toUpperCase()}',
                            style: const TextStyle(
                              fontSize: 12,
                              fontWeight: FontWeight.w700,
                              color: AppColors.emerald,
                            ),
                          ),
                        ),
                      GradientButton(
                        label: 'Mark as Completed',
                        icon: Icons.check_circle_rounded,
                        loading: _markingCompleted,
                        onPressed: () => _markCompleted(cur),
                      ),
                    ],
                  ),
                ),
              ),
            if (cur.isSessionCompleted)
              Padding(
                padding: const EdgeInsets.symmetric(
                  horizontal: 14,
                  vertical: 4,
                ),
                child: GlassCard(
                  padding: const EdgeInsets.symmetric(
                    horizontal: 14,
                    vertical: 10,
                  ),
                  radius: 16,
                  child: Row(
                    children: [
                      const Icon(
                        Icons.star_rounded,
                        color: Color(0xFFF59E0B),
                        size: 22,
                      ),
                      const SizedBox(width: 8),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              cur.hasMyReview
                                  ? 'Session Review Saved (${cur.myReview?.overallRating ?? 5}/5 ★)'
                                  : 'Session Completed',
                              style: const TextStyle(
                                fontSize: 12.5,
                                fontWeight: FontWeight.w700,
                              ),
                            ),
                            InkWell(
                              onTap: () => _openReviewScreen(cur),
                              child: Text(
                                cur.hasMyReview
                                    ? 'View or Update Review →'
                                    : 'Tap here to Review & Rate Agent →',
                                style: const TextStyle(
                                  fontSize: 12.5,
                                  fontWeight: FontWeight.w800,
                                  color: AppColors.blue,
                                  decoration: TextDecoration.underline,
                                ),
                              ),
                            ),
                          ],
                        ),
                      ),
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
                      ? 'Re-enter ${cur.pendingOtpRequest!.purposeLabel} (Wrong OTP)'
                      : 'Enter ${cur.pendingOtpRequest!.purposeLabel}',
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
            if (cur.status == 'Documents Required')
              Padding(
                padding: const EdgeInsets.symmetric(
                  horizontal: 14,
                  vertical: 4,
                ),
                child: GradientButton(
                  label: 'Re-Upload Required Documents',
                  icon: Icons.upload_file_rounded,
                  onPressed: () async {
                    final updated = await Navigator.of(context)
                        .push<ApplicationRecord>(
                          MaterialPageRoute(
                            builder: (_) => DocumentResubmitScreen(
                              store: widget.store,
                              application: cur,
                            ),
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
                            title: 'Start conversation',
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
                            final hasReviewLink =
                                m.note.contains('review.php?token=') ||
                                m.note.contains('Submit your review') ||
                                m.note.contains('Submit Review:');
                            return Center(
                              child: Container(
                                margin: const EdgeInsets.only(bottom: 10),
                                padding: const EdgeInsets.symmetric(
                                  horizontal: 12,
                                  vertical: 8,
                                ),
                                decoration: BoxDecoration(
                                  color: hasReviewLink
                                      ? AppColors.emerald.withValues(alpha: 0.1)
                                      : (m.messageType == 'otp_event'
                                            ? AppColors.blue.withValues(
                                                alpha: 0.12,
                                              )
                                            : Colors.white.withValues(
                                                alpha: 0.9,
                                              )),
                                  borderRadius: BorderRadius.circular(16),
                                  border: Border.all(
                                    color: hasReviewLink
                                        ? AppColors.emerald.withValues(
                                            alpha: 0.35,
                                          )
                                        : (m.messageType == 'otp_event'
                                              ? AppColors.blue.withValues(
                                                  alpha: 0.3,
                                                )
                                              : const Color(0xFFE2E8F0)),
                                  ),
                                ),
                                child: Column(
                                  mainAxisSize: MainAxisSize.min,
                                  children: [
                                    Text(
                                      m.note.replaceAll(
                                        RegExp(r'https?://[^\s]+/review\.php\?token=[^\s]+'),
                                        '',
                                      ).trim(),
                                      textAlign: TextAlign.center,
                                      style: TextStyle(
                                        fontSize: 12,
                                        fontWeight: FontWeight.w600,
                                        color: m.messageType == 'otp_event'
                                            ? AppColors.blue
                                            : AppColors.textMuted,
                                      ),
                                    ),
                                    if (hasReviewLink) ...[
                                      const SizedBox(height: 4),
                                      InkWell(
                                        onTap: () => _openReviewScreen(cur),
                                        child: const Text(
                                          'Open Review Page & Rate Agent →',
                                          style: TextStyle(
                                            fontSize: 12.5,
                                            fontWeight: FontWeight.w800,
                                            color: AppColors.blue,
                                            decoration:
                                                TextDecoration.underline,
                                          ),
                                        ),
                                      ),
                                    ],
                                  ],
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
                                      GestureDetector(
                                        onTap: () => _openChatImageViewer(
                                          m.documentId!,
                                          m.attachmentName ?? 'Image',
                                          token,
                                        ),
                                        child: ClipRRect(
                                          borderRadius:
                                              BorderRadius.circular(10),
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
                                            loadingBuilder: (_, child, prog) =>
                                                prog == null
                                                ? child
                                                : const SizedBox(
                                                    width: 140,
                                                    height: 100,
                                                    child: Center(
                                                      child:
                                                          CircularProgressIndicator(
                                                            strokeWidth: 2,
                                                          ),
                                                    ),
                                                  ),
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
                                        ),
                                      )
                                    else
                                      InkWell(
                                        onTap: () => _openChatDocumentViewer(
                                          m.documentId!,
                                          m.attachmentName ?? 'document.pdf',
                                          m.attachmentMime ?? 'application/pdf',
                                        ),
                                        borderRadius: BorderRadius.circular(10),
                                        child: Container(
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
                                                Icons.picture_as_pdf_rounded,
                                                size: 16,
                                                color: mine
                                                    ? Colors.white
                                                    : AppColors.rose,
                                              ),
                                              const SizedBox(width: 6),
                                              Flexible(
                                                child: Text(
                                                  m.attachmentName ??
                                                      'Document',
                                                  maxLines: 1,
                                                  overflow:
                                                      TextOverflow.ellipsis,
                                                  style: TextStyle(
                                                    fontSize: 12,
                                                    fontWeight: FontWeight.w600,
                                                    color: mine
                                                        ? Colors.white
                                                        : AppColors.textPrimary,
                                                  ),
                                                ),
                                              ),
                                              const SizedBox(width: 6),
                                              Icon(
                                                Icons.open_in_new_rounded,
                                                size: 14,
                                                color: mine
                                                    ? Colors.white70
                                                    : AppColors.blue,
                                              ),
                                            ],
                                          ),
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
                padding: const EdgeInsets.fromLTRB(14, 8, 8, 8),
                decoration: BoxDecoration(
                  color: Colors.white.withValues(alpha: 0.96),
                  border: const Border(
                    top: BorderSide(color: Color(0xFFE2E8F0)),
                  ),
                ),
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Row(
                      children: [
                        if (!(_pendingFileName ?? _pendingFilePath!)
                            .toLowerCase()
                            .endsWith('.pdf'))
                          ClipRRect(
                            borderRadius: BorderRadius.circular(8),
                            child: Image.file(
                              File(_pendingFilePath!),
                              width: 38,
                              height: 38,
                              fit: BoxFit.cover,
                              errorBuilder: (_, _, _) => const Icon(
                                Icons.image_rounded,
                                size: 22,
                                color: AppColors.blue,
                              ),
                            ),
                          )
                        else
                          const Icon(
                            Icons.picture_as_pdf_rounded,
                            size: 24,
                            color: AppColors.rose,
                          ),
                        const SizedBox(width: 10),
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text(
                                _pendingFileName ??
                                    File(
                                      _pendingFilePath!,
                                    ).uri.pathSegments.last,
                                maxLines: 1,
                                overflow: TextOverflow.ellipsis,
                                style: const TextStyle(
                                  fontSize: 12.5,
                                  fontWeight: FontWeight.w700,
                                ),
                              ),
                              if (_uploadingAttachment)
                                Text(
                                  'Uploading ${(_uploadProgress * 100).round()}%...',
                                  style: const TextStyle(
                                    fontSize: 11,
                                    color: AppColors.blue,
                                    fontWeight: FontWeight.w600,
                                  ),
                                )
                              else if (_uploadError != null)
                                Text(
                                  'Upload failed: $_uploadError',
                                  maxLines: 1,
                                  overflow: TextOverflow.ellipsis,
                                  style: const TextStyle(
                                    fontSize: 11,
                                    color: AppColors.rose,
                                    fontWeight: FontWeight.w600,
                                  ),
                                )
                              else
                                const Text(
                                  'Uploaded • Ready to send',
                                  style: TextStyle(
                                    fontSize: 11,
                                    color: AppColors.emerald,
                                    fontWeight: FontWeight.w700,
                                  ),
                                ),
                            ],
                          ),
                        ),
                        if (_uploadError != null)
                          IconButton(
                            tooltip: 'Retry Upload',
                            icon: const Icon(
                              Icons.refresh_rounded,
                              size: 19,
                              color: AppColors.blue,
                            ),
                            onPressed: () => _beginAttachmentUpload(
                              _pendingFilePath!,
                              _pendingFileName ?? 'attachment',
                            ),
                          ),
                        IconButton(
                          tooltip: 'Cancel Attachment',
                          icon: const Icon(Icons.close_rounded, size: 19),
                          onPressed: _clearPendingAttachment,
                        ),
                      ],
                    ),
                    if (_uploadingAttachment) ...[
                      const SizedBox(height: 6),
                      ClipRRect(
                        borderRadius: BorderRadius.circular(999),
                        child: LinearProgressIndicator(
                          value: _uploadProgress > 0 ? _uploadProgress : null,
                          minHeight: 4,
                        ),
                      ),
                    ],
                  ],
                ),
              ),
            if (cur.isChatClosed)
              Container(
                width: double.infinity,
                padding: const EdgeInsets.symmetric(
                  horizontal: 16,
                  vertical: 14,
                ),
                decoration: BoxDecoration(
                  color: AppColors.surfaceSubtle,
                  border: const Border(
                    top: BorderSide(color: Color(0xFFE2E8F0)),
                  ),
                ),
                child: const Row(
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: [
                    Icon(
                      Icons.lock_outline_rounded,
                      size: 16,
                      color: AppColors.textMuted,
                    ),
                    SizedBox(width: 8),
                    Text(
                      'Session Completed — Chat Closed',
                      style: TextStyle(
                        fontSize: 13,
                        fontWeight: FontWeight.w700,
                        color: AppColors.textMuted,
                      ),
                    ),
                  ],
                ),
              )
            else
              Container(
                padding: const EdgeInsets.fromLTRB(8, 8, 12, 12),
                decoration: BoxDecoration(
                  color: Colors.white.withValues(alpha: 0.9),
                  border: const Border(
                    top: BorderSide(color: Color(0xFFE2E8F0)),
                  ),
                ),
                child: Row(
                  children: [
                    IconButton(
                      tooltip: 'Attach Image / PDF',
                      icon: const Icon(
                        Icons.attach_file_rounded,
                        color: AppColors.blue,
                      ),
                      onPressed: (_sending || _uploadingAttachment)
                          ? null
                          : _pickAttachment,
                    ),
                    Expanded(
                      child: TextField(
                        controller: _msgCtrl,
                        minLines: 1,
                        maxLines: 4,
                        keyboardType: TextInputType.multiline,
                        textInputAction: TextInputAction.newline,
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
                    ValueListenableBuilder<TextEditingValue>(
                      valueListenable: _msgCtrl,
                      builder: (_, val, _) {
                        final canSend =
                            !_sending &&
                            !_uploadingAttachment &&
                            _uploadError == null &&
                            (_uploadedDocument != null ||
                                val.text.trim().isNotEmpty);
                        return FilledButton(
                          onPressed: canSend ? _send : null,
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
                        );
                      },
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
