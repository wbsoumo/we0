import 'dart:async';
import 'dart:io';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:google_mlkit_document_scanner/google_mlkit_document_scanner.dart';
import 'package:image_picker/image_picker.dart';
import 'package:intl/intl.dart';
import '../queue/application_chat_screen.dart';
import '../../core/theme/app_theme.dart';
import '../../core/utils/app_feedback.dart';
import '../../core/widgets/glass_card.dart';
import '../../data/models/application_record.dart';
import '../../data/models/campaign.dart';
import '../../state/agent_store.dart';

class DynamicRegistrationScreen extends StatefulWidget {
  final AgentStore store;
  final Campaign campaign;
  final VoidCallback onViewQueue;
  final ApplicationRecord? editingDraft;

  const DynamicRegistrationScreen({
    super.key,
    required this.store,
    required this.campaign,
    required this.onViewQueue,
    this.editingDraft,
  });

  @override
  State<DynamicRegistrationScreen> createState() =>
      _DynamicRegistrationScreenState();
}

class _DynamicRegistrationScreenState extends State<DynamicRegistrationScreen> {
  static const int _maxUploadBytes = 5 * 1024 * 1024;
  final _formKey = GlobalKey<FormState>();
  final _nameCtrl = TextEditingController();
  final _mobileCtrl = TextEditingController();
  final _emailCtrl = TextEditingController();

  final Map<String, TextEditingController> _controllers = {};
  final Map<String, String?> _dropdownValues = {};
  final Map<String, XFile> _pickedFiles = {};
  final Map<String, String> _stagedTokens = {};
  final Map<String, double> _uploadProgress = {};
  final Map<String, bool> _uploadingFields = {};
  final Map<String, String> _uploadErrors = {};
  final Map<String, int> _uploadEpochs = {};
  final Map<String, Future<void>> _inflightUploads = {};
  Future<void> _uploadSerialChain = Future<void>.value();
  final Set<String> _existingDocKeys = {};
  final ImagePicker _picker = ImagePicker();

  bool _submitting = false;
  String? _error;
  ApplicationRecord? _submitted;

  @override
  void initState() {
    super.initState();
    final draft = widget.editingDraft;
    if (draft != null) {
      _nameCtrl.text = draft.customerName;
      _mobileCtrl.text = draft.customerMobile;
      _emailCtrl.text = draft.customerEmail ?? '';
      for (final d in draft.documents) {
        _existingDocKeys.add(d.fieldKey);
      }
    }
    for (final f in widget.campaign.fields) {
      if (f.fieldType == CampaignFieldType.dropdown) {
        final raw = draft?.formData[f.fieldKey]?.toString();
        _dropdownValues[f.fieldKey] =
            (raw != null && f.options.contains(raw)) ? raw : null;
      } else if (f.fieldType != CampaignFieldType.file) {
        _controllers[f.fieldKey] = TextEditingController(
          text: draft?.formData[f.fieldKey]?.toString() ?? '',
        );
      }
    }
  }

  @override
  void dispose() {
    _nameCtrl.dispose();
    _mobileCtrl.dispose();
    _emailCtrl.dispose();
    for (final c in _controllers.values) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _scanDocument(
    String fieldKey, {
    bool allowGalleryImport = false,
  }) async {
    final scanner = DocumentScanner(
      options: DocumentScannerOptions(
        documentFormats: const {DocumentFormat.jpeg},
        pageLimit: 1,
        mode: ScannerMode.full,
        isGalleryImport: allowGalleryImport,
      ),
    );
    try {
      final result = await scanner.scanDocument();
      final images = result.images ?? const <String>[];
      if (images.isEmpty || !mounted) return;
      final scannedPath = images.first;
      final bytes = await File(scannedPath).length();
      if (bytes <= 0) {
        if (mounted) {
          AppToast.show(context, 'Scanned image is empty.', isError: true);
        }
        return;
      }
      if (bytes > _maxUploadBytes) {
        if (mounted) {
          AppToast.show(
            context,
            'Scanned image exceeds 5 MB limit (${(bytes / (1024 * 1024)).toStringAsFixed(1)} MB).',
            isError: true,
          );
        }
        return;
      }
      final picked = XFile(
        scannedPath,
        name: '${fieldKey}_scan_${DateTime.now().millisecondsSinceEpoch}.jpg',
      );
      setState(() {
        _pickedFiles[fieldKey] = picked;
        _stagedTokens.remove(fieldKey);
        _uploadErrors.remove(fieldKey);
      });
      _startBackgroundUpload(fieldKey, picked);
    } on PlatformException catch (e) {
      final msg = (e.message ?? '').toLowerCase();
      if (msg.contains('cancel')) return;
      if (mounted) {
        AppToast.show(
          context,
          'Scanner failed: ${e.message ?? e.code}',
          isError: true,
        );
      }
    } catch (e) {
      if (mounted) {
        AppToast.show(context, 'Scanner error: $e', isError: true);
      }
    } finally {
      unawaited(scanner.close().catchError((_) {}));
    }
  }

  Future<void> _pickImage(String fieldKey, ImageSource source) async {
    try {
      final picked = await _picker.pickImage(
        source: source,
        imageQuality: 72,
        maxWidth: 1280,
        maxHeight: 1280,
      );
      if (picked != null && mounted) {
        final bytes = await File(picked.path).length();
        if (bytes > _maxUploadBytes) {
          if (mounted) {
            AppToast.show(
              context,
              'File exceeds 5 MB limit (${(bytes / (1024 * 1024)).toStringAsFixed(1)} MB). Please pick a smaller image.',
              isError: true,
            );
          }
          return;
        }
        setState(() {
          _pickedFiles[fieldKey] = picked;
          _stagedTokens.remove(fieldKey);
          _uploadErrors.remove(fieldKey);
        });
        _startBackgroundUpload(fieldKey, picked);
      }
    } catch (e) {
      if (mounted) {
        AppToast.show(context, 'Upload cancelled: $e', isError: true);
      }
    }
  }

  void _startBackgroundUpload(String fieldKey, XFile picked) {
    final epoch = (_uploadEpochs[fieldKey] ?? 0) + 1;
    _uploadEpochs[fieldKey] = epoch;
    setState(() {
      _uploadingFields[fieldKey] = true;
      _uploadProgress[fieldKey] = 0.08;
      _uploadErrors.remove(fieldKey);
      _stagedTokens.remove(fieldKey);
    });

    final future = _uploadSerialChain.then((_) async {
      if ((_uploadEpochs[fieldKey] ?? 0) != epoch) return;
      // Short settle delay lets Android restore app network sockets after Camera/Scanner closes
      await Future<void>.delayed(const Duration(milliseconds: 350));
      if ((_uploadEpochs[fieldKey] ?? 0) != epoch) return;
      try {
        final token = await widget.store.stageDocument(
          fieldKey: fieldKey,
          filePath: picked.path,
          fileName: picked.name,
          onProgress: (p) {
            if (!mounted || (_uploadEpochs[fieldKey] ?? 0) != epoch) return;
            setState(() => _uploadProgress[fieldKey] = p);
          },
        );
        if (!mounted || (_uploadEpochs[fieldKey] ?? 0) != epoch) return;
        setState(() {
          _stagedTokens[fieldKey] = token;
          _uploadingFields[fieldKey] = false;
          _uploadProgress[fieldKey] = 1.0;
          _uploadErrors.remove(fieldKey);
        });
        AppHaptics.tap();
      } catch (e) {
        if (!mounted || (_uploadEpochs[fieldKey] ?? 0) != epoch) return;
        setState(() {
          _uploadingFields[fieldKey] = false;
          _uploadProgress.remove(fieldKey);
          _uploadErrors[fieldKey] = e.toString().replaceFirst('Exception: ', '');
        });
      } finally {
        if ((_uploadEpochs[fieldKey] ?? 0) == epoch) {
          _inflightUploads.remove(fieldKey);
        }
      }
    });
    _uploadSerialChain = future.catchError((_) {});
    _inflightUploads[fieldKey] = future;
  }

  void _clearPickedFile(String fieldKey) {
    _uploadEpochs[fieldKey] = (_uploadEpochs[fieldKey] ?? 0) + 1;
    _inflightUploads.remove(fieldKey);
    setState(() {
      _pickedFiles.remove(fieldKey);
      _stagedTokens.remove(fieldKey);
      _uploadingFields.remove(fieldKey);
      _uploadProgress.remove(fieldKey);
      _uploadErrors.remove(fieldKey);
    });
  }

  Future<void> _pickDate(CampaignField field) async {
    final picked = await showDatePicker(
      context: context,
      initialDate: DateTime(1995, 1, 1),
      firstDate: DateTime(1930),
      lastDate: DateTime.now(),
    );
    if (picked != null) {
      _controllers[field.fieldKey]?.text = DateFormat(
        'yyyy-MM-dd',
      ).format(picked);
    }
  }

  Future<void> _submit({bool saveAsDraft = false}) async {
    if (!saveAsDraft) {
      if (!_formKey.currentState!.validate()) return;
      for (final f in widget.campaign.fields) {
        if (f.fieldType == CampaignFieldType.file &&
            f.isRequired &&
            !_pickedFiles.containsKey(f.fieldKey) &&
            !_existingDocKeys.contains(f.fieldKey)) {
          setState(() => _error = 'Please upload ${f.label}.');
          return;
        }
      }
    } else {
      if (_nameCtrl.text.trim().isEmpty ||
          _mobileCtrl.text.trim().length < 10) {
        setState(
          () => _error =
              'Enter customer name and valid 10-digit mobile to save draft.',
        );
        return;
      }
    }

    setState(() {
      _submitting = true;
      _error = null;
    });

    try {
      final formData = <String, String>{};
      for (final f in widget.campaign.fields) {
        if (f.fieldType == CampaignFieldType.dropdown) {
          formData[f.fieldKey] = _dropdownValues[f.fieldKey] ?? '';
        } else if (f.fieldType != CampaignFieldType.file) {
          var v = _controllers[f.fieldKey]?.text.trim() ?? '';
          if ((f.validationRules['preset'] ?? '') == 'pan') {
            v = v.toUpperCase();
          }
          formData[f.fieldKey] = v;
        }
      }

      // Wait for any in-progress background photo uploads cleanly first
      if (_inflightUploads.isNotEmpty) {
        await Future.wait(_inflightUploads.values.toList());
      }
      // Retry any picked file that failed background upload so Submit never hangs
      for (final entry in _pickedFiles.entries) {
        final key = entry.key;
        if (!_stagedTokens.containsKey(key)) {
          _startBackgroundUpload(key, entry.value);
          final pending = _inflightUploads[key];
          if (pending != null) {
            await pending;
          }
          if (!_stagedTokens.containsKey(key)) {
            throw Exception(
              _uploadErrors[key] ?? 'Photo "$key" failed to upload. Tap Retry.',
            );
          }
        }
      }

      final filePaths = <String, String>{
        for (final entry in _pickedFiles.entries)
          if (!_stagedTokens.containsKey(entry.key))
            entry.key: entry.value.path,
      };
      final stagedTokens = <String, String>{..._stagedTokens};

      final ApplicationRecord record;
      if (widget.editingDraft != null) {
        final updated = await widget.store.updateDraftApplication(
          appId: widget.editingDraft!.id,
          customerName: _nameCtrl.text.trim(),
          customerMobile: _mobileCtrl.text.trim(),
          customerEmail: _emailCtrl.text.trim().isEmpty
              ? null
              : _emailCtrl.text.trim(),
          formData: formData,
          filePaths: filePaths,
          stagedTokens: stagedTokens,
        );
        record = saveAsDraft
            ? updated
            : await widget.store.launchDraftApplication(updated.id);
      } else {
        record = await widget.store.submitApplication(
          campaign: widget.campaign,
          customerName: _nameCtrl.text.trim(),
          customerMobile: _mobileCtrl.text.trim(),
          customerEmail: _emailCtrl.text.trim().isEmpty
              ? null
              : _emailCtrl.text.trim(),
          formData: formData,
          saveAsDraft: saveAsDraft,
          filePaths: filePaths,
          stagedTokens: stagedTokens,
        );
      }

      if (mounted) {
        AppHaptics.success();
        setState(() => _submitted = record);
      }
    } catch (e) {
      AppHaptics.error();
      setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    if (_submitted != null) {
      return _SubmissionSuccessScreen(
        record: _submitted!,
        onTrackQueue: () {
          Navigator.of(context).popUntil((r) => r.isFirst);
          widget.onViewQueue();
        },
        onOpenChat: () {
          final rec = _submitted!;
          Navigator.of(context).popUntil((r) => r.isFirst);
          widget.onViewQueue();
          Navigator.of(context).push(
            MaterialPageRoute(
              builder: (_) =>
                  ApplicationChatScreen(store: widget.store, application: rec),
            ),
          );
        },
      );
    }

    final core = widget.campaign.coreFields;
    final nameLabel = (core['name_label'] ?? 'Customer Name').toString();
    final enforceName = core['enforce_name_format'] != false;
    final mobileLabel = (core['mobile_label'] ?? 'Customer Mobile').toString();
    final enforceMobile = core['enforce_indian_mobile'] != false;
    final showEmail = core['show_email'] != false;
    final requireEmail = core['require_email'] == true;
    final emailLabel = (core['email_label'] ?? 'Customer Email').toString();

    return GlassScaffold(
      appBar: AppBar(title: Text(widget.campaign.title)),
      body: Form(
        key: _formKey,
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            GlassCard(
              gradient: AppColors.fintechGradient,
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    mainAxisAlignment: MainAxisAlignment.spaceBetween,
                    children: [
                      Container(
                        padding: const EdgeInsets.symmetric(
                          horizontal: 10,
                          vertical: 4,
                        ),
                        decoration: BoxDecoration(
                          color: Colors.white.withValues(alpha: 0.2),
                          borderRadius: BorderRadius.circular(999),
                        ),
                        child: Text(
                          widget.campaign.brandingBadge,
                          style: const TextStyle(
                            color: Colors.white,
                            fontSize: 12,
                            fontWeight: FontWeight.w700,
                          ),
                        ),
                      ),
                      StatusBadge(
                        status: widget.campaign.isLive
                            ? 'published'
                            : widget.campaign.status,
                      ),
                    ],
                  ),
                  if (widget.campaign.brandingSubtitle.isNotEmpty) ...[
                    const SizedBox(height: 8),
                    Text(
                      widget.campaign.brandingSubtitle,
                      style: TextStyle(
                        color: Colors.white.withValues(alpha: 0.9),
                        fontSize: 12.5,
                      ),
                    ),
                  ],
                  if (!widget.campaign.isLive) ...[
                    const SizedBox(height: 8),
                    Text(
                      'Campaign not live yet — fill details and tap Save for Later (Draft).',
                      style: TextStyle(
                        color: Colors.amber.shade100,
                        fontSize: 12,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                  ],
                ],
              ),
            ),
            const SizedBox(height: 14),
            GlassCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  const Text(
                    'Customer Details',
                    style: TextStyle(
                      fontWeight: FontWeight.w700,
                      fontSize: 15.5,
                    ),
                  ),
                  const SizedBox(height: 12),
                  TextFormField(
                    controller: _nameCtrl,
                    textCapitalization: TextCapitalization.words,
                    decoration: InputDecoration(labelText: '$nameLabel *'),
                    validator: (v) {
                      final s = v?.trim() ?? '';
                      if (s.isEmpty) return 'Required';
                      if (enforceName &&
                          !RegExp(
                            r"^[A-Za-z][A-Za-z\s.'-]{1,100}$",
                          ).hasMatch(s)) {
                        return 'Enter valid alphabetic name';
                      }
                      return null;
                    },
                  ),
                  const SizedBox(height: 12),
                  TextFormField(
                    controller: _mobileCtrl,
                    keyboardType: TextInputType.phone,
                    maxLength: enforceMobile ? 10 : 15,
                    decoration: InputDecoration(
                      labelText: '$mobileLabel *',
                      counterText: '',
                    ),
                    validator: (v) {
                      final digits = (v ?? '').replaceAll(RegExp(r'\D'), '');
                      if (enforceMobile) {
                        if (!RegExp(r'^[0-9]{10}$').hasMatch(digits)) {
                          return 'Enter valid 10-digit mobile';
                        }
                      } else if (digits.length < 10) {
                        return 'Valid 10+ digit mobile required';
                      }
                      return null;
                    },
                  ),
                  if (showEmail) ...[
                    const SizedBox(height: 12),
                    TextFormField(
                      controller: _emailCtrl,
                      keyboardType: TextInputType.emailAddress,
                      decoration: InputDecoration(
                        labelText: requireEmail ? '$emailLabel *' : emailLabel,
                      ),
                      validator: (v) {
                        final s = v?.trim() ?? '';
                        if (requireEmail && s.isEmpty) {
                          return 'Email is required';
                        }
                        if (s.isNotEmpty &&
                            !RegExp(
                              r'^[^@\s]+@[^@\s]+\.[^@\s]+$',
                            ).hasMatch(s)) {
                          return 'Enter valid email address';
                        }
                        return null;
                      },
                    ),
                  ],
                ],
              ),
            ),
            const SizedBox(height: 14),
            GlassCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  const Text(
                    'Campaign Requirements',
                    style: TextStyle(
                      fontWeight: FontWeight.w700,
                      fontSize: 15.5,
                    ),
                  ),
                  const SizedBox(height: 12),
                  ...widget.campaign.fields.map(_buildDynamicField),
                ],
              ),
            ),
            if (_error != null) ...[
              const SizedBox(height: 12),
              GlassCard(
                child: Text(
                  _error!,
                  style: const TextStyle(
                    color: AppColors.rose,
                    fontWeight: FontWeight.w600,
                  ),
                ),
              ),
            ],
            const SizedBox(height: 18),
            if (widget.campaign.isLive) ...[
              GradientButton(
                label: widget.campaign.submitButtonLabel,
                icon: Icons.send_rounded,
                loading: _submitting,
                onPressed: () => _submit(saveAsDraft: false),
              ),
              const SizedBox(height: 10),
              OutlinedButton.icon(
                onPressed: _submitting
                    ? null
                    : () => _submit(saveAsDraft: true),
                icon: const Icon(Icons.bookmark_add_rounded, size: 19),
                label: const Text('Save for Later (Draft)'),
                style: OutlinedButton.styleFrom(
                  minimumSize: const Size.fromHeight(48),
                  shape: RoundedRectangleBorder(
                    borderRadius: BorderRadius.circular(12),
                  ),
                ),
              ),
            ] else
              GradientButton(
                label: 'Save for Later (Draft)',
                icon: Icons.bookmark_add_rounded,
                loading: _submitting,
                onPressed: () => _submit(saveAsDraft: true),
              ),
            const SizedBox(height: 24),
          ],
        ),
      ),
    );
  }

  Widget _buildDynamicField(CampaignField f) {
    final reqMark = f.isRequired ? ' *' : '';
    switch (f.fieldType) {
      case CampaignFieldType.dropdown:
        return Padding(
          padding: const EdgeInsets.only(bottom: 12),
          child: DropdownButtonFormField<String>(
            initialValue: _dropdownValues[f.fieldKey],
            decoration: InputDecoration(labelText: '${f.label}$reqMark'),
            items: f.options
                .map((o) => DropdownMenuItem(value: o, child: Text(o)))
                .toList(),
            onChanged: (v) => setState(() => _dropdownValues[f.fieldKey] = v),
            validator: (v) =>
                (f.isRequired && (v == null || v.isEmpty)) ? 'Required' : null,
          ),
        );
      case CampaignFieldType.file:
        final picked = _pickedFiles[f.fieldKey];
        final uploadSrc = (f.validationRules['upload_source'] ?? 'both')
            .toString();
        final useScanner =
            uploadSrc == 'scanner' || uploadSrc == 'scanner_gallery';
        final allowCamera =
            !useScanner && (uploadSrc == 'both' || uploadSrc == 'camera');
        final allowGallery =
            uploadSrc == 'both' ||
            uploadSrc == 'gallery' ||
            uploadSrc == 'scanner_gallery';
        return Padding(
          padding: const EdgeInsets.only(bottom: 14),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                '${f.label}$reqMark',
                style: const TextStyle(
                  fontWeight: FontWeight.w600,
                  fontSize: 13.5,
                ),
              ),
              const SizedBox(height: 8),
              Row(
                children: [
                  if (useScanner)
                    Expanded(
                      child: OutlinedButton.icon(
                        onPressed: () => _scanDocument(
                          f.fieldKey,
                          allowGalleryImport: uploadSrc == 'scanner_gallery',
                        ),
                        icon: const Icon(
                          Icons.document_scanner_rounded,
                          size: 18,
                          color: AppColors.blue,
                        ),
                        label: const Text('Scan Document'),
                      ),
                    ),
                  if (allowCamera)
                    Expanded(
                      child: OutlinedButton.icon(
                        onPressed: () =>
                            _pickImage(f.fieldKey, ImageSource.camera),
                        icon: const Icon(Icons.camera_alt_rounded, size: 18),
                        label: const Text('Camera'),
                      ),
                    ),
                  if ((useScanner || allowCamera) && allowGallery)
                    const SizedBox(width: 10),
                  if (allowGallery)
                    Expanded(
                      child: OutlinedButton.icon(
                        onPressed: () =>
                            _pickImage(f.fieldKey, ImageSource.gallery),
                        icon: const Icon(Icons.photo_library_rounded, size: 18),
                        label: const Text('Gallery'),
                      ),
                    ),
                ],
              ),
              if (picked != null) ...[
                const SizedBox(height: 8),
                Builder(
                  builder: (context) {
                    final isUploading = _uploadingFields[f.fieldKey] == true;
                    final stagedToken = _stagedTokens[f.fieldKey];
                    final isUploaded =
                        stagedToken != null && stagedToken.isNotEmpty;
                    final uploadErr = _uploadErrors[f.fieldKey];
                    final progress = (_uploadProgress[f.fieldKey] ?? 0.08)
                        .clamp(0.0, 1.0);
                    final pct = (progress * 100).round();

                    final Color cardBg = uploadErr != null
                        ? AppColors.rose.withValues(alpha: 0.07)
                        : (isUploaded
                              ? AppColors.emerald.withValues(alpha: 0.08)
                              : AppColors.blue.withValues(alpha: 0.06));
                    final Color cardBorder = uploadErr != null
                        ? AppColors.rose.withValues(alpha: 0.35)
                        : (isUploaded
                              ? AppColors.emerald.withValues(alpha: 0.38)
                              : AppColors.blue.withValues(alpha: 0.25));

                    return InkWell(
                      onTap: () => _previewPickedFile(picked),
                      borderRadius: BorderRadius.circular(12),
                      child: Container(
                        padding: const EdgeInsets.all(8),
                        decoration: BoxDecoration(
                          color: cardBg,
                          borderRadius: BorderRadius.circular(12),
                          border: Border.all(color: cardBorder),
                        ),
                        child: Column(
                          mainAxisSize: MainAxisSize.min,
                          children: [
                            Row(
                              children: [
                                ClipRRect(
                                  borderRadius: BorderRadius.circular(8),
                                  child: Image.file(
                                    File(picked.path),
                                    width: 44,
                                    height: 44,
                                    fit: BoxFit.cover,
                                    errorBuilder: (_, _, _) => const Icon(
                                      Icons.insert_drive_file_rounded,
                                    ),
                                  ),
                                ),
                                const SizedBox(width: 10),
                                Expanded(
                                  child: Column(
                                    crossAxisAlignment:
                                        CrossAxisAlignment.start,
                                    children: [
                                      Text(
                                        picked.name,
                                        maxLines: 1,
                                        overflow: TextOverflow.ellipsis,
                                        style: const TextStyle(
                                          fontSize: 12.5,
                                          fontWeight: FontWeight.w600,
                                        ),
                                      ),
                                      const SizedBox(height: 2),
                                      if (isUploading)
                                        Text(
                                          pct >= 92
                                              ? 'Finalizing on server...'
                                              : 'Uploading $pct%...',
                                          style: const TextStyle(
                                            fontSize: 11,
                                            color: AppColors.blue,
                                            fontWeight: FontWeight.w700,
                                          ),
                                        )
                                      else if (uploadErr != null)
                                        Text(
                                          uploadErr,
                                          maxLines: 1,
                                          overflow: TextOverflow.ellipsis,
                                          style: const TextStyle(
                                            fontSize: 11,
                                            color: AppColors.rose,
                                            fontWeight: FontWeight.w600,
                                          ),
                                        )
                                      else if (isUploaded)
                                        Text(
                                          'Uploaded • ${_formatFileSize(picked.path)}',
                                          style: const TextStyle(
                                            fontSize: 11,
                                            color: AppColors.emerald,
                                            fontWeight: FontWeight.w700,
                                          ),
                                        )
                                      else
                                        Text(
                                          _formatFileSize(picked.path),
                                          style: const TextStyle(
                                            fontSize: 11,
                                            color: AppColors.textMuted,
                                            fontWeight: FontWeight.w600,
                                          ),
                                        ),
                                    ],
                                  ),
                                ),
                                if (isUploading)
                                  const Padding(
                                    padding: EdgeInsets.only(right: 6),
                                    child: SizedBox(
                                      width: 18,
                                      height: 18,
                                      child: CircularProgressIndicator(
                                        strokeWidth: 2,
                                        color: AppColors.blue,
                                      ),
                                    ),
                                  )
                                else if (isUploaded)
                                  const Padding(
                                    padding: EdgeInsets.only(right: 4),
                                    child: Icon(
                                      Icons.check_circle_rounded,
                                      color: AppColors.emerald,
                                      size: 22,
                                    ),
                                  )
                                else if (uploadErr != null)
                                  IconButton(
                                    tooltip: 'Retry Upload',
                                    icon: const Icon(
                                      Icons.refresh_rounded,
                                      color: AppColors.rose,
                                      size: 20,
                                    ),
                                    onPressed: () =>
                                        _startBackgroundUpload(f.fieldKey, picked),
                                  ),
                                IconButton(
                                  icon: const Icon(Icons.close_rounded, size: 18),
                                  onPressed: () => _clearPickedFile(f.fieldKey),
                                ),
                              ],
                            ),
                            if (isUploading) ...[
                              const SizedBox(height: 6),
                              ClipRRect(
                                borderRadius: BorderRadius.circular(999),
                                child: LinearProgressIndicator(
                                  value: progress,
                                  minHeight: 4,
                                  backgroundColor: AppColors.blue.withValues(
                                    alpha: 0.14,
                                  ),
                                  valueColor:
                                      const AlwaysStoppedAnimation<Color>(
                                        AppColors.blue,
                                      ),
                                ),
                              ),
                            ],
                          ],
                        ),
                      ),
                    );
                  },
                ),
              ] else if (_existingDocKeys.contains(f.fieldKey)) ...[
                const SizedBox(height: 8),
                Container(
                  padding: const EdgeInsets.symmetric(
                    horizontal: 10,
                    vertical: 8,
                  ),
                  decoration: BoxDecoration(
                    color: AppColors.emerald.withValues(alpha: 0.08),
                    borderRadius: BorderRadius.circular(10),
                    border: Border.all(
                      color: AppColors.emerald.withValues(alpha: 0.32),
                    ),
                  ),
                  child: const Row(
                    children: [
                      Icon(
                        Icons.check_circle_rounded,
                        color: AppColors.emerald,
                        size: 19,
                      ),
                      SizedBox(width: 8),
                      Expanded(
                        child: Text(
                          'Previously uploaded in draft • Pick above to replace',
                          style: TextStyle(
                            fontSize: 11.5,
                            color: AppColors.emerald,
                            fontWeight: FontWeight.w600,
                          ),
                        ),
                      ),
                    ],
                  ),
                ),
              ],
            ],
          ),
        );
      case CampaignFieldType.date:
        return Padding(
          padding: const EdgeInsets.only(bottom: 12),
          child: TextFormField(
            controller: _controllers[f.fieldKey],
            readOnly: true,
            onTap: () => _pickDate(f),
            decoration: InputDecoration(
              labelText: '${f.label}$reqMark',
              suffixIcon: const Icon(Icons.calendar_today_rounded, size: 18),
            ),
            validator: (v) =>
                (f.isRequired && (v == null || v.isEmpty)) ? 'Required' : null,
          ),
        );
      default:
        final preset = (f.validationRules['preset'] ?? '')
            .toString()
            .toLowerCase();
        final kb = switch (preset) {
          'aadhaar' || 'mobile' => TextInputType.number,
          _ => switch (f.fieldType) {
            CampaignFieldType.number => TextInputType.number,
            CampaignFieldType.email => TextInputType.emailAddress,
            _ => TextInputType.text,
          },
        };
        final maxLenRule = switch (preset) {
          'aadhaar' => 12,
          'pan' || 'mobile' => 10,
          _ => (f.validationRules['max_length'] as num?)?.toInt(),
        };
        return Padding(
          padding: const EdgeInsets.only(bottom: 12),
          child: TextFormField(
            controller: _controllers[f.fieldKey],
            keyboardType: kb,
            maxLength: maxLenRule,
            inputFormatters: [
              if (preset == 'aadhaar' || preset == 'mobile')
                FilteringTextInputFormatter.digitsOnly,
              if (preset == 'pan') _UpperCaseTextFormatter(),
            ],
            textCapitalization: preset == 'pan'
                ? TextCapitalization.characters
                : (preset == 'name'
                      ? TextCapitalization.words
                      : TextCapitalization.none),
            decoration: InputDecoration(
              labelText: '${f.label}$reqMark',
              counterText: preset == 'aadhaar' ? null : '',
            ),
            validator: (v) {
              final text = v?.trim() ?? '';
              if (f.isRequired && text.isEmpty) return 'Required';
              if (text.isEmpty) return null;

              if (preset == 'aadhaar' &&
                  !RegExp(r'^\d{12}$').hasMatch(text.replaceAll(' ', ''))) {
                return 'Enter exact 12-digit Aadhaar number';
              }
              if (preset == 'pan' &&
                  !RegExp(
                    r'^[A-Z]{5}[0-9]{4}[A-Z]$',
                  ).hasMatch(text.toUpperCase())) {
                return 'Enter valid PAN (e.g. ABCDE1234F)';
              }
              if (preset == 'name' &&
                  !RegExp(r"^[A-Za-z][A-Za-z\s.'-]{1,100}$").hasMatch(text)) {
                return 'Enter valid alphabetic name';
              }
              if (preset == 'mobile' &&
                  !RegExp(
                    r'^\d{10}$',
                  ).hasMatch(text.replaceAll(RegExp(r'\D'), ''))) {
                return 'Enter valid 10-digit mobile number';
              }
              if (f.fieldType == CampaignFieldType.email &&
                  !RegExp(r'^[^@\s]+@[^@\s]+\.[^@\s]+$').hasMatch(text)) {
                return 'Invalid email';
              }
              final minLen = (f.validationRules['min_length'] as num?)?.toInt();
              if (minLen != null && text.length < minLen) {
                return 'Minimum $minLen characters';
              }
              return null;
            },
          ),
        );
    }
  }

  String _formatFileSize(String path) {
    try {
      final bytes = File(path).lengthSync();
      if (bytes >= 1024 * 1024) {
        return '${(bytes / (1024 * 1024)).toStringAsFixed(1)} MB • Tap to preview';
      }
      return '${(bytes / 1024).toStringAsFixed(0)} KB • Tap to preview';
    } catch (_) {
      return 'Tap to preview';
    }
  }

  void _previewPickedFile(XFile file) {
    showDialog<void>(
      context: context,
      builder: (ctx) => Dialog(
        insetPadding: const EdgeInsets.all(16),
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Row(
                children: [
                  Expanded(
                    child: Text(
                      file.name,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: const TextStyle(fontWeight: FontWeight.w700),
                    ),
                  ),
                  IconButton(
                    icon: const Icon(Icons.close_rounded),
                    onPressed: () => Navigator.of(ctx).pop(),
                  ),
                ],
              ),
              const SizedBox(height: 8),
              ConstrainedBox(
                constraints: const BoxConstraints(maxHeight: 420),
                child: InteractiveViewer(
                  child: Image.file(File(file.path), fit: BoxFit.contain),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _UpperCaseTextFormatter extends TextInputFormatter {
  @override
  TextEditingValue formatEditUpdate(
    TextEditingValue oldValue,
    TextEditingValue newValue,
  ) {
    return newValue.copyWith(text: newValue.text.toUpperCase());
  }
}

class _SubmissionSuccessScreen extends StatelessWidget {
  final ApplicationRecord record;
  final VoidCallback onTrackQueue;
  final VoidCallback onOpenChat;

  const _SubmissionSuccessScreen({
    required this.record,
    required this.onTrackQueue,
    required this.onOpenChat,
  });

  @override
  Widget build(BuildContext context) {
    return GlassScaffold(
      body: Center(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: GlassCard(
            padding: const EdgeInsets.all(28),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                Container(
                  width: 72,
                  height: 72,
                  decoration: BoxDecoration(
                    color: AppColors.emerald.withValues(alpha: 0.14),
                    borderRadius: BorderRadius.circular(22),
                  ),
                  child: const Icon(
                    Icons.check_circle_rounded,
                    size: 42,
                    color: AppColors.emerald,
                  ),
                ),
                const SizedBox(height: 18),
                Text(
                  record.status == 'Draft'
                      ? 'Saved for Later (Draft)'
                      : 'Application Queued',
                  style: const TextStyle(
                    fontSize: 22,
                    fontWeight: FontWeight.w800,
                  ),
                ),
                const SizedBox(height: 8),
                Text(
                  record.appUid,
                  style: const TextStyle(
                    fontSize: 16,
                    fontWeight: FontWeight.w700,
                    color: AppColors.blue,
                  ),
                ),
                const SizedBox(height: 6),
                Text(
                  record.status == 'Draft'
                      ? 'Go to Live Queue -> Proceed Draft Lead when campaign goes live.'
                      : 'Queue Position: #${record.queuePosition ?? 1}',
                  textAlign: TextAlign.center,
                  style: const TextStyle(
                    fontSize: 14,
                    color: AppColors.textMuted,
                  ),
                ),
                const SizedBox(height: 22),
                GradientButton(
                  label: record.status == 'Draft'
                      ? 'Go to Queue & Drafts'
                      : 'Track Live Queue',
                  icon: Icons.layers_rounded,
                  onPressed: onTrackQueue,
                ),
                if (record.hasManagerStarted) ...[
                  const SizedBox(height: 10),
                  OutlinedButton.icon(
                    onPressed: onOpenChat,
                    icon: const Icon(Icons.chat_rounded, size: 18),
                    label: const Text('Open Team Chat'),
                    style: OutlinedButton.styleFrom(
                      minimumSize: const Size.fromHeight(46),
                      shape: RoundedRectangleBorder(
                        borderRadius: BorderRadius.circular(12),
                      ),
                    ),
                  ),
                ],
              ],
            ),
          ),
        ),
      ),
    );
  }
}
