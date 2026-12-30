import 'dart:async';
import 'dart:io';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:google_mlkit_document_scanner/google_mlkit_document_scanner.dart';
import 'package:image_picker/image_picker.dart';
import 'package:intl/intl.dart';
import '../../core/network/api_client.dart';
import '../../core/theme/app_theme.dart';
import '../../core/utils/app_feedback.dart';
import '../../core/widgets/glass_card.dart';
import '../../data/models/application_record.dart';
import '../../data/models/campaign.dart';
import '../../state/agent_store.dart';
import 'application_chat_screen.dart';

class DocumentResubmitScreen extends StatefulWidget {
  final AgentStore store;
  final ApplicationRecord application;

  const DocumentResubmitScreen({
    super.key,
    required this.store,
    required this.application,
  });

  @override
  State<DocumentResubmitScreen> createState() => _DocumentResubmitScreenState();
}

class _DocumentResubmitScreenState extends State<DocumentResubmitScreen> {
  final _formKey = GlobalKey<FormState>();
  final _picker = ImagePicker();
  final _nameCtrl = TextEditingController();
  final _mobileCtrl = TextEditingController();
  final _emailCtrl = TextEditingController();
  final _noteCtrl = TextEditingController();
  final Map<String, TextEditingController> _fieldCtrls = {};
  final Map<String, String> _dropdownValues = {};
  final Map<String, String> _pickedPaths = {};
  final Map<String, String> _pickedNames = {};

  late ApplicationRecord _record;
  bool _loading = true;
  bool _submitting = false;
  bool _controllersReady = false;
  String? _error;
  ApplicationRecord? _resubmitted;

  @override
  void initState() {
    super.initState();
    _record = widget.application;
    _hydrateControllers(_record);
    _loadLatestDetail();
  }

  Future<void> _loadLatestDetail() async {
    try {
      final latest = await widget.store.fetchApplicationDetail(_record.id);
      if (!mounted) return;
      setState(() {
        _record = latest;
        _hydrateControllers(latest);
        _loading = false;
      });
    } catch (e) {
      if (!mounted) return;
      setState(() => _loading = false);
    }
  }

  Campaign? get _campaign {
    for (final c in widget.store.campaigns) {
      if (c.id == _record.campaignId) return c;
    }
    return null;
  }

  List<CampaignField> get _resolvedFields {
    if (_record.fields.isNotEmpty) return _record.fields;
    return _campaign?.fields ?? const [];
  }

  Map<String, dynamic> get _resolvedCoreFields {
    if (_record.coreFields.isNotEmpty) return _record.coreFields;
    return _campaign?.coreFields ?? const {};
  }

  void _hydrateControllers(ApplicationRecord rec) {
    if (!_controllersReady) {
      _nameCtrl.text = rec.customerName;
      _mobileCtrl.text = rec.customerMobile;
      _emailCtrl.text = rec.customerEmail ?? '';
      _controllersReady = true;
    }
    for (final f in _resolvedFields) {
      final existing = rec.formData[f.fieldKey]?.toString() ?? '';
      if (f.fieldType == CampaignFieldType.dropdown) {
        if ((_dropdownValues[f.fieldKey] == null ||
                _dropdownValues[f.fieldKey]!.isEmpty) &&
            f.options.contains(existing)) {
          _dropdownValues[f.fieldKey] = existing;
        }
      } else if (f.fieldType != CampaignFieldType.file) {
        final ctrl = _fieldCtrls[f.fieldKey];
        if (ctrl == null) {
          _fieldCtrls[f.fieldKey] = TextEditingController(text: existing);
        } else if (ctrl.text.isEmpty && existing.isNotEmpty) {
          ctrl.text = existing;
        }
      }
    }
  }

  @override
  void dispose() {
    _nameCtrl.dispose();
    _mobileCtrl.dispose();
    _emailCtrl.dispose();
    _noteCtrl.dispose();
    for (final c in _fieldCtrls.values) {
      c.dispose();
    }
    super.dispose();
  }

  ApplicationDocument? _existingDocFor(String fieldKey) {
    for (final d in _record.documents) {
      if (d.fieldKey == fieldKey) return d;
    }
    return null;
  }

  Future<void> _pickFile(String fieldKey, {String uploadSource = 'both'}) async {
    final allowScan =
        uploadSource == 'scanner' || uploadSource == 'scanner_gallery';
    final allowCam =
        !allowScan &&
        (uploadSource == 'both' || uploadSource == 'camera' || uploadSource.isEmpty);
    final allowGal =
        uploadSource == 'both' ||
        uploadSource == 'gallery' ||
        uploadSource == 'scanner_gallery' ||
        uploadSource.isEmpty;
    final allowDoc =
        uploadSource == 'both' || uploadSource == 'file' || uploadSource.isEmpty;

    String? choice;
    if (uploadSource == 'scanner') {
      choice = 'scanner';
    } else if (uploadSource == 'camera') {
      choice = 'camera';
    } else if (uploadSource == 'gallery') {
      choice = 'gallery';
    } else if (uploadSource == 'file') {
      choice = 'file';
    } else {
      choice = await showModalBottomSheet<String>(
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
                if (allowScan)
                  ListTile(
                    leading: const Icon(
                      Icons.document_scanner_rounded,
                      color: AppColors.blue,
                    ),
                    title: const Text('Scan Document'),
                    onTap: () => Navigator.of(ctx).pop('scanner'),
                  ),
                if (allowCam)
                  ListTile(
                    leading: const Icon(
                      Icons.camera_alt_rounded,
                      color: AppColors.blue,
                    ),
                    title: const Text('Capture with Camera'),
                    onTap: () => Navigator.of(ctx).pop('camera'),
                  ),
                if (allowGal)
                  ListTile(
                    leading: const Icon(
                      Icons.photo_library_rounded,
                      color: AppColors.emerald,
                    ),
                    title: const Text('Choose from Gallery'),
                    onTap: () => Navigator.of(ctx).pop('gallery'),
                  ),
                if (allowDoc)
                  ListTile(
                    leading: const Icon(
                      Icons.picture_as_pdf_rounded,
                      color: AppColors.rose,
                    ),
                    title: const Text('Choose PDF / Document File'),
                    onTap: () => Navigator.of(ctx).pop('file'),
                  ),
              ],
            ),
          ),
        ),
      );
    }

    if (choice == null || !mounted) return;
    const maxBytes = 10 * 1024 * 1024;
    try {
      if (choice == 'scanner') {
        final scanner = DocumentScanner(
          options: DocumentScannerOptions(
            documentFormats: const {DocumentFormat.jpeg},
            pageLimit: 1,
            mode: ScannerMode.full,
            isGalleryImport: uploadSource == 'scanner_gallery',
          ),
        );
        try {
          final result = await scanner.scanDocument();
          final images = result.images ?? const <String>[];
          if (images.isEmpty || !mounted) return;
          final path = images.first;
          final size = File(path).lengthSync();
          if (size <= 0 || size > maxBytes) {
            if (!mounted) return;
            AppToast.show(
              context,
              size <= 0
                  ? 'Scanned image is empty.'
                  : 'Scanned image exceeds 10 MB limit.',
              isError: true,
            );
            return;
          }
          AppHaptics.tap();
          setState(() {
            _pickedPaths[fieldKey] = path;
            _pickedNames[fieldKey] =
                '${fieldKey}_scan_${DateTime.now().millisecondsSinceEpoch}.jpg';
          });
        } on PlatformException catch (e) {
          if ((e.message ?? '').toLowerCase().contains('cancel')) return;
          rethrow;
        } finally {
          unawaited(scanner.close().catchError((_) {}));
        }
      } else if (choice == 'camera' || choice == 'gallery') {
        final img = await _picker.pickImage(
          source: choice == 'camera' ? ImageSource.camera : ImageSource.gallery,
          imageQuality: 78,
          maxWidth: 1600,
          maxHeight: 1600,
        );
        if (img != null && mounted) {
          final size = File(img.path).lengthSync();
          if (size <= 0 || size > maxBytes) {
            if (!mounted) return;
            AppToast.show(
              context,
              size <= 0
                  ? 'Selected photo is empty.'
                  : 'Photo exceeds 10 MB limit.',
              isError: true,
            );
            return;
          }
          AppHaptics.tap();
          setState(() {
            _pickedPaths[fieldKey] = img.path;
            _pickedNames[fieldKey] = img.name;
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
          final f = File(path);
          final size = f.lengthSync();
          if (size <= 0 || size > maxBytes) {
            if (!mounted) return;
            AppToast.show(
              context,
              size <= 0
                  ? 'Selected file is empty.'
                  : 'Document exceeds 10 MB limit.',
              isError: true,
            );
            return;
          }
          AppHaptics.tap();
          setState(() {
            _pickedPaths[fieldKey] = path;
            _pickedNames[fieldKey] = (name != null && name.isNotEmpty)
                ? name
                : f.uri.pathSegments.last;
          });
        }
      }
    } on PlatformException catch (e) {
      if (mounted) {
        AppToast.show(
          context,
          e.message ?? 'File picker unavailable.',
          isError: true,
        );
      }
    } catch (e) {
      if (mounted) {
        AppToast.show(context, 'File selection failed: $e', isError: true);
      }
    }
  }

  Future<void> _pickDate(CampaignField field) async {
    final initial =
        DateTime.tryParse(_fieldCtrls[field.fieldKey]?.text.trim() ?? '') ??
        DateTime(1995, 1, 1);
    final picked = await showDatePicker(
      context: context,
      initialDate: initial,
      firstDate: DateTime(1930),
      lastDate: DateTime.now(),
    );
    if (picked != null) {
      _fieldCtrls[field.fieldKey]?.text = DateFormat(
        'yyyy-MM-dd',
      ).format(picked);
    }
  }

  void _previewRemoteDoc(ApplicationDocument doc) {
    final token = widget.store.apiClient.bearerToken;
    final url = '${ApiClient.baseUrl}/documents/${doc.id}';
    showDialog(
      context: context,
      builder: (_) => Dialog(
        insetPadding: const EdgeInsets.all(16),
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Row(
                mainAxisAlignment: MainAxisAlignment.spaceBetween,
                children: [
                  Expanded(
                    child: Text(
                      doc.originalName,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: const TextStyle(fontWeight: FontWeight.w700),
                    ),
                  ),
                  IconButton(
                    icon: const Icon(Icons.close_rounded),
                    onPressed: () => Navigator.of(context).pop(),
                  ),
                ],
              ),
              const SizedBox(height: 8),
              if (doc.mimeType.startsWith('image/'))
                ConstrainedBox(
                  constraints: const BoxConstraints(maxHeight: 360),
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
                          const Text('Unable to load preview'),
                    ),
                  ),
                )
              else
                Padding(
                  padding: const EdgeInsets.symmetric(vertical: 24),
                  child: Column(
                    children: [
                      const Icon(
                        Icons.picture_as_pdf_rounded,
                        size: 48,
                        color: AppColors.blue,
                      ),
                      const SizedBox(height: 8),
                      Text(
                        '${doc.mimeType} • ${(doc.fileSize / 1024).toStringAsFixed(0)} KB',
                      ),
                    ],
                  ),
                ),
            ],
          ),
        ),
      ),
    );
  }

  Future<void> _submit() async {
    if (_submitting) return;
    if (!(_formKey.currentState?.validate() ?? false)) return;

    final fileFields = _resolvedFields
        .where((f) => f.fieldType == CampaignFieldType.file)
        .toList();
    for (final f in fileFields) {
      if (f.isRequired &&
          !_pickedPaths.containsKey(f.fieldKey) &&
          _existingDocFor(f.fieldKey) == null) {
        setState(() => _error = 'Please upload ${f.label}.');
        return;
      }
    }

    if (_pickedPaths.isEmpty && _noteCtrl.text.trim().isEmpty) {
      setState(
        () => _error =
            'Please upload updated documents or add a correction note before re-submitting.',
      );
      return;
    }

    setState(() {
      _submitting = true;
      _error = null;
    });

    try {
      final formData = <String, String>{};
      for (final f in _resolvedFields) {
        if (f.fieldType == CampaignFieldType.dropdown) {
          formData[f.fieldKey] = _dropdownValues[f.fieldKey] ?? '';
        } else if (f.fieldType != CampaignFieldType.file) {
          var v = _fieldCtrls[f.fieldKey]?.text.trim() ?? '';
          if ((f.validationRules['preset'] ?? '') == 'pan') {
            v = v.toUpperCase();
          }
          formData[f.fieldKey] = v;
        }
      }

      final updated = await widget.store.resubmitDocuments(
        appId: _record.id,
        customerName: _nameCtrl.text.trim(),
        customerMobile: _mobileCtrl.text.trim(),
        customerEmail: _emailCtrl.text.trim().isEmpty
            ? null
            : _emailCtrl.text.trim(),
        formData: formData,
        filePaths: Map<String, String>.from(_pickedPaths),
        fileNames: Map<String, String>.from(_pickedNames),
        note: _noteCtrl.text.trim(),
      );

      if (mounted) {
        AppHaptics.success();
        setState(() => _resubmitted = updated);
      }
    } catch (e) {
      AppHaptics.error();
      if (mounted) {
        setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
      }
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    if (_resubmitted != null) {
      final rec = _resubmitted!;
      return GlassScaffold(
        body: Center(
          child: Padding(
            padding: const EdgeInsets.all(24),
            child: GlassCard(
              padding: const EdgeInsets.all(24),
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Container(
                    width: 68,
                    height: 68,
                    decoration: BoxDecoration(
                      color: AppColors.emerald.withValues(alpha: 0.14),
                      shape: BoxShape.circle,
                    ),
                    child: const Icon(
                      Icons.verified_rounded,
                      color: AppColors.emerald,
                      size: 38,
                    ),
                  ),
                  const SizedBox(height: 16),
                  const Text(
                    'Documents Re-Submitted',
                    style: TextStyle(fontSize: 20, fontWeight: FontWeight.w800),
                  ),
                  const SizedBox(height: 6),
                  Text(
                    '${rec.appUid} • ${rec.status}',
                    style: const TextStyle(
                      color: AppColors.textMuted,
                      fontWeight: FontWeight.w600,
                    ),
                  ),
                  const SizedBox(height: 10),
                  const Text(
                    'Sent back for verification cleanly.',
                    textAlign: TextAlign.center,
                    style: TextStyle(
                      color: AppColors.textSecondary,
                      fontSize: 13,
                    ),
                  ),
                  const SizedBox(height: 22),
                  if (rec.hasManagerStarted) ...[
                    GradientButton(
                      label: 'Open Live Chat',
                      icon: Icons.chat_rounded,
                      onPressed: () {
                        Navigator.of(context).pushReplacement(
                          MaterialPageRoute(
                            builder: (_) => ApplicationChatScreen(
                              store: widget.store,
                              application: rec,
                            ),
                          ),
                        );
                      },
                    ),
                    const SizedBox(height: 10),
                    TextButton(
                      onPressed: () => Navigator.of(context).pop(rec),
                      child: const Text('Back'),
                    ),
                  ] else
                    GradientButton(
                      label: 'Back to Queue',
                      icon: Icons.layers_rounded,
                      onPressed: () => Navigator.of(context).pop(rec),
                    ),
                ],
              ),
            ),
          ),
        ),
      );
    }

    final fileFields = _resolvedFields
        .where((f) => f.fieldType == CampaignFieldType.file)
        .toList();
    final otherFields = _resolvedFields
        .where((f) => f.fieldType != CampaignFieldType.file)
        .toList();
    final core = _resolvedCoreFields;
    final nameLabel = (core['name_label'] ?? 'Customer Name').toString();
    final mobileLabel = (core['mobile_label'] ?? 'Customer Mobile').toString();
    final showEmail = core['show_email'] != false;
    final emailLabel = (core['email_label'] ?? 'Customer Email').toString();
    final remark = _record.documentsRequestRemark;

    return GlassScaffold(
      appBar: AppBar(title: const Text('Re-Upload Documents')),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : Form(
              key: _formKey,
              child: ListView(
                padding: const EdgeInsets.all(16),
                children: [
                  GlassCard(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Row(
                          mainAxisAlignment: MainAxisAlignment.spaceBetween,
                          children: [
                            Expanded(
                              child: Text(
                                '${_record.appUid} • ${_record.campaignTitle}',
                                style: const TextStyle(
                                  fontWeight: FontWeight.w800,
                                  fontSize: 15,
                                ),
                              ),
                            ),
                            StatusBadge(status: _record.status),
                          ],
                        ),
                        const SizedBox(height: 8),
                        Container(
                          width: double.infinity,
                          padding: const EdgeInsets.all(12),
                          decoration: BoxDecoration(
                            color: const Color(0xFFFFFBEB),
                            borderRadius: BorderRadius.circular(12),
                            border: Border.all(
                              color: const Color(0xFFFDE68A),
                            ),
                          ),
                          child: Row(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              const Icon(
                                Icons.upload_file_rounded,
                                color: Color(0xFFD97706),
                                size: 20,
                              ),
                              const SizedBox(width: 10),
                              Expanded(
                                child: Text(
                                  remark != null && remark.isNotEmpty
                                      ? 'Reviewer note: $remark'
                                      : 'Re-upload clear customer documents and verify details below.',
                                  style: const TextStyle(
                                    color: Color(0xFF92400E),
                                    fontSize: 13,
                                    fontWeight: FontWeight.w600,
                                  ),
                                ),
                              ),
                            ],
                          ),
                        ),
                      ],
                    ),
                  ),
                  const SizedBox(height: 14),
                  GlassCard(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        const Text(
                          'Required Documents',
                          style: TextStyle(
                            fontWeight: FontWeight.w800,
                            fontSize: 15.5,
                          ),
                        ),
                        const SizedBox(height: 12),
                        if (fileFields.isEmpty)
                          _buildDocumentSlot(
                            fieldKey: 'supporting_document',
                            label: 'Updated Document',
                            isRequired: true,
                            uploadSource: 'both',
                          )
                        else
                          ...fileFields.map((f) {
                            final src =
                                (f.validationRules['upload_source'] ?? 'both')
                                    .toString();
                            return _buildDocumentSlot(
                              fieldKey: f.fieldKey,
                              label: f.label,
                              isRequired: f.isRequired,
                              uploadSource: src,
                            );
                          }),
                      ],
                    ),
                  ),
                  const SizedBox(height: 14),
                  GlassCard(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        const Text(
                          'Customer & Form Verification',
                          style: TextStyle(
                            fontWeight: FontWeight.w800,
                            fontSize: 15.5,
                          ),
                        ),
                        const SizedBox(height: 12),
                        TextFormField(
                          controller: _nameCtrl,
                          textCapitalization: TextCapitalization.words,
                          decoration: InputDecoration(labelText: '$nameLabel *'),
                          validator: (v) =>
                              (v?.trim().isEmpty ?? true) ? 'Required' : null,
                        ),
                        const SizedBox(height: 12),
                        TextFormField(
                          controller: _mobileCtrl,
                          keyboardType: TextInputType.phone,
                          maxLength: 15,
                          decoration: InputDecoration(
                            labelText: '$mobileLabel *',
                            counterText: '',
                          ),
                          validator: (v) {
                            final digits = (v ?? '').replaceAll(
                              RegExp(r'\D'),
                              '',
                            );
                            if (digits.length < 10) {
                              return 'Enter valid mobile number';
                            }
                            return null;
                          },
                        ),
                        if (showEmail) ...[
                          const SizedBox(height: 12),
                          TextFormField(
                            controller: _emailCtrl,
                            keyboardType: TextInputType.emailAddress,
                            decoration: InputDecoration(labelText: emailLabel),
                          ),
                        ],
                        ...otherFields.map((f) => _buildDynamicInput(f)),
                        const SizedBox(height: 12),
                        TextFormField(
                          controller: _noteCtrl,
                          maxLines: 2,
                          decoration: const InputDecoration(
                            labelText: 'Remark for Verifier (optional)',
                            hintText: 'e.g. Uploaded clear PAN & Aadhaar photos',
                          ),
                        ),
                      ],
                    ),
                  ),
                  if (_error != null) ...[
                    const SizedBox(height: 12),
                    Text(
                      _error!,
                      style: const TextStyle(
                        color: AppColors.rose,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                  ],
                  const SizedBox(height: 16),
                  GradientButton(
                    label: 'Submit for Re-Verification',
                    icon: Icons.verified_user_rounded,
                    loading: _submitting,
                    onPressed: _submit,
                  ),
                  const SizedBox(height: 24),
                ],
              ),
            ),
    );
  }

  Widget _buildDocumentSlot({
    required String fieldKey,
    required String label,
    required bool isRequired,
    required String uploadSource,
  }) {
    final existing = _existingDocFor(fieldKey);
    final newPath = _pickedPaths[fieldKey];
    final newName = _pickedNames[fieldKey];
    final isNewImage =
        newPath != null &&
        (newPath.toLowerCase().endsWith('.jpg') ||
            newPath.toLowerCase().endsWith('.jpeg') ||
            newPath.toLowerCase().endsWith('.png') ||
            newPath.toLowerCase().endsWith('.webp'));

    return Container(
      margin: const EdgeInsets.only(bottom: 12),
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: newPath != null
            ? AppColors.emerald.withValues(alpha: 0.06)
            : const Color(0xFFF8FAFC),
        borderRadius: BorderRadius.circular(14),
        border: Border.all(
          color: newPath != null ? AppColors.emerald : AppColors.border,
        ),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Expanded(
                child: Text(
                  isRequired ? '$label *' : label,
                  style: const TextStyle(
                    fontWeight: FontWeight.w700,
                    fontSize: 13.5,
                  ),
                ),
              ),
              if (newPath != null)
                const Text(
                  'New File Ready',
                  style: TextStyle(
                    color: AppColors.emerald,
                    fontWeight: FontWeight.w700,
                    fontSize: 11.5,
                  ),
                )
              else if (existing != null)
                InkWell(
                  onTap: () => _previewRemoteDoc(existing),
                  child: const Text(
                    'View Current',
                    style: TextStyle(
                      color: AppColors.blue,
                      fontWeight: FontWeight.w700,
                      fontSize: 11.5,
                    ),
                  ),
                ),
            ],
          ),
          if (existing != null && newPath == null) ...[
            const SizedBox(height: 6),
            Text(
              'Current: ${existing.originalName}',
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: const TextStyle(
                color: AppColors.textMuted,
                fontSize: 12,
              ),
            ),
          ],
          if (newPath != null) ...[
            const SizedBox(height: 8),
            Row(
              children: [
                if (isNewImage)
                  ClipRRect(
                    borderRadius: BorderRadius.circular(8),
                    child: Image.file(
                      File(newPath),
                      width: 48,
                      height: 48,
                      fit: BoxFit.cover,
                    ),
                  )
                else
                  Container(
                    width: 48,
                    height: 48,
                    decoration: BoxDecoration(
                      color: AppColors.blue.withValues(alpha: 0.1),
                      borderRadius: BorderRadius.circular(8),
                    ),
                    child: const Icon(
                      Icons.picture_as_pdf_rounded,
                      color: AppColors.blue,
                    ),
                  ),
                const SizedBox(width: 10),
                Expanded(
                  child: Text(
                    newName ?? File(newPath).uri.pathSegments.last,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: const TextStyle(
                      fontWeight: FontWeight.w600,
                      fontSize: 12.5,
                    ),
                  ),
                ),
                IconButton(
                  tooltip: 'Clear new file',
                  icon: const Icon(Icons.close_rounded, size: 18),
                  onPressed: () {
                    setState(() {
                      _pickedPaths.remove(fieldKey);
                      _pickedNames.remove(fieldKey);
                    });
                  },
                ),
              ],
            ),
          ],
          const SizedBox(height: 8),
          SizedBox(
            width: double.infinity,
            child: OutlinedButton.icon(
              onPressed: () =>
                  _pickFile(fieldKey, uploadSource: uploadSource),
              icon: Icon(
                newPath != null
                    ? Icons.swap_horiz_rounded
                    : (uploadSource == 'scanner'
                          ? Icons.document_scanner_rounded
                          : Icons.cloud_upload_rounded),
                size: 18,
              ),
              label: Text(
                newPath != null
                    ? 'Replace Selected File'
                    : (uploadSource == 'scanner'
                          ? 'Scan Document'
                          : (existing != null
                                ? 'Re-Upload Document'
                                : 'Upload File')),
              ),
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildDynamicInput(CampaignField f) {
    final label = f.isRequired ? '${f.label} *' : f.label;
    final preset = (f.validationRules['preset'] ?? '').toString().toLowerCase();

    if (f.fieldType == CampaignFieldType.dropdown) {
      final cur = _dropdownValues[f.fieldKey];
      return Padding(
        padding: const EdgeInsets.only(top: 12),
        child: DropdownButtonFormField<String>(
          initialValue: f.options.contains(cur) ? cur : null,
          decoration: InputDecoration(labelText: label),
          items: f.options
              .map((o) => DropdownMenuItem(value: o, child: Text(o)))
              .toList(),
          onChanged: (v) {
            if (v != null) setState(() => _dropdownValues[f.fieldKey] = v);
          },
          validator: (v) =>
              f.isRequired && (v == null || v.isEmpty) ? 'Required' : null,
        ),
      );
    }

    if (f.fieldType == CampaignFieldType.date) {
      return Padding(
        padding: const EdgeInsets.only(top: 12),
        child: TextFormField(
          controller: _fieldCtrls[f.fieldKey],
          readOnly: true,
          onTap: () => _pickDate(f),
          decoration: InputDecoration(
            labelText: label,
            suffixIcon: const Icon(Icons.calendar_today_rounded, size: 18),
          ),
          validator: (v) =>
              f.isRequired && (v == null || v.isEmpty) ? 'Required' : null,
        ),
      );
    }

    return Padding(
      padding: const EdgeInsets.only(top: 12),
      child: TextFormField(
        controller: _fieldCtrls[f.fieldKey],
        textCapitalization: preset == 'pan'
            ? TextCapitalization.characters
            : (preset == 'name'
                  ? TextCapitalization.words
                  : TextCapitalization.none),
        maxLength: preset == 'aadhaar' ? 12 : (preset == 'pan' ? 10 : null),
        keyboardType:
            (f.fieldType == CampaignFieldType.number ||
                preset == 'aadhaar' ||
                preset == 'mobile')
            ? TextInputType.number
            : (f.fieldType == CampaignFieldType.email
                  ? TextInputType.emailAddress
                  : TextInputType.text),
        decoration: InputDecoration(labelText: label, counterText: ''),
        validator: (v) {
          final s = v?.trim() ?? '';
          if (f.isRequired && s.isEmpty) return 'Required';
          if (s.isEmpty) return null;
          if (preset == 'aadhaar' && !RegExp(r'^\d{12}$').hasMatch(s)) {
            return 'Enter 12-digit Aadhaar';
          }
          if (preset == 'pan' &&
              !RegExp(r'^[A-Z]{5}[0-9]{4}[A-Z]$').hasMatch(s.toUpperCase())) {
            return 'Invalid PAN format';
          }
          return null;
        },
      ),
    );
  }
}
