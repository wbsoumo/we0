import 'dart:io';
import 'package:flutter/material.dart';
import 'package:image_picker/image_picker.dart';
import 'package:intl/intl.dart';
import '../queue/application_chat_screen.dart';
import '../../core/theme/app_theme.dart';
import '../../core/widgets/glass_card.dart';
import '../../data/models/application_record.dart';
import '../../data/models/campaign.dart';
import '../../state/agent_store.dart';

class DynamicRegistrationScreen extends StatefulWidget {
  final AgentStore store;
  final Campaign campaign;
  final VoidCallback onViewQueue;

  const DynamicRegistrationScreen({
    super.key,
    required this.store,
    required this.campaign,
    required this.onViewQueue,
  });

  @override
  State<DynamicRegistrationScreen> createState() => _DynamicRegistrationScreenState();
}

class _DynamicRegistrationScreenState extends State<DynamicRegistrationScreen> {
  final _formKey = GlobalKey<FormState>();
  final _nameCtrl = TextEditingController();
  final _mobileCtrl = TextEditingController();
  final _emailCtrl = TextEditingController();

  final Map<String, TextEditingController> _controllers = {};
  final Map<String, String?> _dropdownValues = {};
  final Map<String, XFile> _pickedFiles = {};
  final ImagePicker _picker = ImagePicker();

  bool _submitting = false;
  String? _error;
  ApplicationRecord? _submitted;

  @override
  void initState() {
    super.initState();
    for (final f in widget.campaign.fields) {
      if (f.fieldType != CampaignFieldType.dropdown && f.fieldType != CampaignFieldType.file) {
        _controllers[f.fieldKey] = TextEditingController();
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

  Future<void> _pickImage(String fieldKey, ImageSource source) async {
    try {
      final picked = await _picker.pickImage(source: source, imageQuality: 80, maxWidth: 1600);
      if (picked != null && mounted) {
        setState(() => _pickedFiles[fieldKey] = picked);
      }
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('Upload cancelled: $e')));
      }
    }
  }

  Future<void> _pickDate(CampaignField field) async {
    final picked = await showDatePicker(
      context: context,
      initialDate: DateTime(1995, 1, 1),
      firstDate: DateTime(1930),
      lastDate: DateTime.now(),
    );
    if (picked != null) {
      _controllers[field.fieldKey]?.text = DateFormat('yyyy-MM-dd').format(picked);
    }
  }

  Future<void> _submit() async {
    if (!_formKey.currentState!.validate()) return;

    for (final f in widget.campaign.fields) {
      if (f.fieldType == CampaignFieldType.file && f.isRequired && !_pickedFiles.containsKey(f.fieldKey)) {
        setState(() => _error = 'Please upload ${f.label}.');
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
          formData[f.fieldKey] = _controllers[f.fieldKey]?.text.trim() ?? '';
        }
      }

      final filePaths = <String, String>{
        for (final entry in _pickedFiles.entries) entry.key: entry.value.path,
      };

      final record = await widget.store.submitApplication(
        campaign: widget.campaign,
        customerName: _nameCtrl.text.trim(),
        customerMobile: _mobileCtrl.text.trim(),
        customerEmail: _emailCtrl.text.trim().isEmpty ? null : _emailCtrl.text.trim(),
        formData: formData,
        filePaths: filePaths,
      );

      if (mounted) setState(() => _submitted = record);
    } catch (e) {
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
              builder: (_) => ApplicationChatScreen(store: widget.store, application: rec),
            ),
          );
        },
      );
    }

    return GlassScaffold(
      appBar: AppBar(title: Text(widget.campaign.title)),
      body: Form(
        key: _formKey,
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            GlassCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  const Text('Customer Details', style: TextStyle(fontWeight: FontWeight.w700, fontSize: 15.5)),
                  const SizedBox(height: 12),
                  TextFormField(
                    controller: _nameCtrl,
                    decoration: const InputDecoration(labelText: 'Customer Name *'),
                    validator: (v) => (v == null || v.trim().isEmpty) ? 'Required' : null,
                  ),
                  const SizedBox(height: 12),
                  TextFormField(
                    controller: _mobileCtrl,
                    keyboardType: TextInputType.phone,
                    decoration: const InputDecoration(labelText: 'Customer Mobile *'),
                    validator: (v) => (v == null || v.trim().length < 10) ? 'Valid 10+ digit mobile required' : null,
                  ),
                  const SizedBox(height: 12),
                  TextFormField(
                    controller: _emailCtrl,
                    keyboardType: TextInputType.emailAddress,
                    decoration: const InputDecoration(labelText: 'Customer Email'),
                  ),
                ],
              ),
            ),
            const SizedBox(height: 14),
            GlassCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  const Text('Campaign Requirements', style: TextStyle(fontWeight: FontWeight.w700, fontSize: 15.5)),
                  const SizedBox(height: 12),
                  ...widget.campaign.fields.map(_buildDynamicField),
                ],
              ),
            ),
            if (_error != null) ...[
              const SizedBox(height: 12),
              GlassCard(
                child: Text(_error!, style: const TextStyle(color: AppColors.rose, fontWeight: FontWeight.w600)),
              ),
            ],
            const SizedBox(height: 18),
            GradientButton(
              label: 'Submit to Queue',
              icon: Icons.send_rounded,
              loading: _submitting,
              onPressed: _submit,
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
            items: f.options.map((o) => DropdownMenuItem(value: o, child: Text(o))).toList(),
            onChanged: (v) => setState(() => _dropdownValues[f.fieldKey] = v),
            validator: (v) => (f.isRequired && (v == null || v.isEmpty)) ? 'Required' : null,
          ),
        );
      case CampaignFieldType.file:
        final picked = _pickedFiles[f.fieldKey];
        return Padding(
          padding: const EdgeInsets.only(bottom: 14),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text('${f.label}$reqMark', style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 13.5)),
              const SizedBox(height: 8),
              Row(
                children: [
                  Expanded(
                    child: OutlinedButton.icon(
                      onPressed: () => _pickImage(f.fieldKey, ImageSource.camera),
                      icon: const Icon(Icons.camera_alt_rounded, size: 18),
                      label: const Text('Camera'),
                    ),
                  ),
                  const SizedBox(width: 10),
                  Expanded(
                    child: OutlinedButton.icon(
                      onPressed: () => _pickImage(f.fieldKey, ImageSource.gallery),
                      icon: const Icon(Icons.photo_library_rounded, size: 18),
                      label: const Text('Gallery'),
                    ),
                  ),
                ],
              ),
              if (picked != null) ...[
                const SizedBox(height: 8),
                Container(
                  padding: const EdgeInsets.all(8),
                  decoration: BoxDecoration(
                    color: AppColors.emerald.withValues(alpha: 0.08),
                    borderRadius: BorderRadius.circular(12),
                    border: Border.all(color: AppColors.emerald.withValues(alpha: 0.3)),
                  ),
                  child: Row(
                    children: [
                      ClipRRect(
                        borderRadius: BorderRadius.circular(8),
                        child: Image.file(File(picked.path), width: 44, height: 44, fit: BoxFit.cover, errorBuilder: (_, _, _) => const Icon(Icons.insert_drive_file)),
                      ),
                      const SizedBox(width: 10),
                      Expanded(child: Text(picked.name, maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontSize: 12.5, fontWeight: FontWeight.w600))),
                      IconButton(
                        icon: const Icon(Icons.close, size: 18),
                        onPressed: () => setState(() => _pickedFiles.remove(f.fieldKey)),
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
            validator: (v) => (f.isRequired && (v == null || v.isEmpty)) ? 'Required' : null,
          ),
        );
      default:
        final kb = switch (f.fieldType) {
          CampaignFieldType.number => TextInputType.number,
          CampaignFieldType.email => TextInputType.emailAddress,
          _ => TextInputType.text,
        };
        return Padding(
          padding: const EdgeInsets.only(bottom: 12),
          child: TextFormField(
            controller: _controllers[f.fieldKey],
            keyboardType: kb,
            decoration: InputDecoration(labelText: '${f.label}$reqMark'),
            validator: (v) {
              final text = v?.trim() ?? '';
              if (f.isRequired && text.isEmpty) return 'Required';
              if (text.isNotEmpty && f.fieldType == CampaignFieldType.email && !text.contains('@')) return 'Invalid email';
              final minLen = (f.validationRules['min_length'] as num?)?.toInt();
              if (text.isNotEmpty && minLen != null && text.length < minLen) return 'Minimum $minLen characters';
              return null;
            },
          ),
        );
    }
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
                  child: const Icon(Icons.check_circle_rounded, size: 42, color: AppColors.emerald),
                ),
                const SizedBox(height: 18),
                const Text('Application Queued', style: TextStyle(fontSize: 22, fontWeight: FontWeight.w800)),
                const SizedBox(height: 8),
                Text(record.appUid, style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w700, color: AppColors.blue)),
                const SizedBox(height: 6),
                Text('Queue Position: #${record.queuePosition ?? 1}', style: const TextStyle(fontSize: 14, color: AppColors.textMuted)),
                const SizedBox(height: 22),
                GradientButton(
                  label: 'Track Live Queue',
                  icon: Icons.layers_rounded,
                  onPressed: onTrackQueue,
                ),
                const SizedBox(height: 10),
                OutlinedButton.icon(
                  onPressed: onOpenChat,
                  icon: const Icon(Icons.chat_bubble_outline_rounded, size: 18),
                  label: const Text('Open Team Chat'),
                  style: OutlinedButton.styleFrom(
                    minimumSize: const Size.fromHeight(46),
                    shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
