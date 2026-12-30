<?php
declare(strict_types=1);

class FormEngine
{
    public static function getCampaignFields(int $campaignId): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM campaign_fields WHERE campaign_id = ? ORDER BY sort_order ASC, id ASC');
        $stmt->execute([$campaignId]);
        $rows = $stmt->fetchAll();

        return array_map(static function (array $r): array {
            return [
                'id'               => (int) $r['id'],
                'field_key'        => (string) $r['field_key'],
                'label'            => (string) $r['label'],
                'field_type'       => (string) $r['field_type'],
                'is_required'      => (bool) $r['is_required'],
                'options'          => json_decode((string) ($r['options_json'] ?? '[]'), true) ?: [],
                'validation_rules' => json_decode((string) ($r['validation_rules_json'] ?? '{}'), true) ?: [],
                'sort_order'       => (int) $r['sort_order'],
            ];
        }, $rows);
    }

    public static function validateSubmission(
        array $campaign,
        array $formValues,
        array $uploadedFiles = [],
        array $base64Docs = [],
        bool $isDraft = false,
        array $existingDocKeys = [],
        array $stagedDocs = [],
        ?int $actorUserId = null
    ): array {
        $fields = $campaign['fields'] ?? self::getCampaignFields((int) $campaign['id']);
        $cleanData = [];
        $documentsToStore = [];
        $usedStagedTokens = [];

        foreach ($fields as $field) {
            $key = $field['field_key'];
            $label = $field['label'];
            $type = $field['field_type'];
            $required = !$isDraft && !empty($field['is_required']);
            $rules = $field['validation_rules'] ?? [];
            $preset = strtolower((string) ($rules['preset'] ?? ''));

            if (!Validator::isSafeFieldKey($key)) {
                Response::error("Prohibited field key '{$key}'.", 422);
            }

            if ($type === 'file') {
                $multipartFile = null;
                if (isset($uploadedFiles[$key]) && ($uploadedFiles[$key]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $multipartFile = $uploadedFiles[$key];
                } elseif (isset($uploadedFiles['doc_' . $key]) && ($uploadedFiles['doc_' . $key]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $multipartFile = $uploadedFiles['doc_' . $key];
                }
                $hasMultipart = $multipartFile !== null;
                $stagedToken = isset($stagedDocs[$key]) ? trim((string) $stagedDocs[$key]) : '';
                $resolvedStaged = ($stagedToken !== '' && $actorUserId !== null)
                    ? FileStorage::resolveStagedDocument($actorUserId, $key, $stagedToken)
                    : null;
                $hasStaged = $resolvedStaged !== null;
                $hasBase64 = !empty($base64Docs[$key]['data']);
                $hasExisting = in_array($key, $existingDocKeys, true);

                if ($required && !$hasMultipart && !$hasStaged && !$hasBase64 && !$hasExisting) {
                    Response::error("Document '{$label}' is required.", 422);
                }

                if ($hasMultipart) {
                    $stored = FileStorage::storeUploadedDocument($multipartFile);
                    $stored['field_key'] = $key;
                    $documentsToStore[] = $stored;
                    $cleanData[$key] = $stored['original_name'];
                } elseif ($hasStaged) {
                    $resolvedStaged['field_key'] = $key;
                    $documentsToStore[] = $resolvedStaged;
                    $cleanData[$key] = $resolvedStaged['original_name'];
                    $usedStagedTokens[] = $stagedToken;
                } elseif ($hasBase64) {
                    $stored = FileStorage::storeBase64Document(
                        (string) $base64Docs[$key]['data'],
                        (string) ($base64Docs[$key]['name'] ?? ($key . '.jpg'))
                    );
                    $stored['field_key'] = $key;
                    $documentsToStore[] = $stored;
                    $cleanData[$key] = $stored['original_name'];
                } elseif ($hasExisting && isset($formValues[$key])) {
                    $cleanData[$key] = Validator::cleanString((string) $formValues[$key], 255);
                }
                continue;
            }

            $val = trim((string) ($formValues[$key] ?? ''));
            if ($required && $val === '') {
                Response::error("Field '{$label}' is required.", 422);
            }
            if ($val === '') {
                $cleanData[$key] = '';
                continue;
            }

            if ($preset === 'aadhaar') {
                $digits = preg_replace('/\s+/', '', $val) ?? '';
                if (!preg_match('/^\d{12}$/', $digits)) {
                    Response::error("'{$label}' must be a valid 12-digit Aadhaar number.", 422);
                }
                $val = $digits;
            } elseif ($preset === 'pan') {
                $pan = strtoupper(preg_replace('/\s+/', '', $val) ?? '');
                if (!preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/', $pan)) {
                    Response::error("'{$label}' must match valid PAN format (e.g., ABCDE1234F).", 422);
                }
                $val = $pan;
            } elseif ($preset === 'name') {
                if (!preg_match('/^[A-Za-z][A-Za-z\s.\'-]{1,100}$/u', $val)) {
                    Response::error("'{$label}' must contain valid alphabetic name characters.", 422);
                }
            } elseif ($preset === 'mobile') {
                $digits = preg_replace('/\D+/', '', $val) ?? '';
                if (!preg_match('/^\d{10}$/', $digits)) {
                    Response::error("'{$label}' must be a valid 10-digit mobile number.", 422);
                }
                $val = $digits;
            }

            switch ($type) {
                case 'number':
                    if (!is_numeric($val)) {
                        Response::error("'{$label}' must be a valid number.", 422);
                    }
                    if (isset($rules['min']) && (float) $val < (float) $rules['min']) {
                        Response::error("'{$label}' must be at least {$rules['min']}.", 422);
                    }
                    if (isset($rules['max']) && (float) $val > (float) $rules['max']) {
                        Response::error("'{$label}' must be at most {$rules['max']}.", 422);
                    }
                    break;

                case 'email':
                    if (filter_var($val, FILTER_VALIDATE_EMAIL) === false) {
                        Response::error("'{$label}' must be a valid email address.", 422);
                    }
                    $val = strtolower($val);
                    break;

                case 'date':
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
                        Response::error("'{$label}' must be in YYYY-MM-DD format.", 422);
                    }
                    break;

                case 'dropdown':
                    $opts = $field['options'] ?? [];
                    if ($opts !== [] && !in_array($val, $opts, true)) {
                        Response::error("Invalid selection for '{$label}'.", 422);
                    }
                    break;

                case 'text':
                default:
                    $len = mb_strlen($val, 'UTF-8');
                    if (isset($rules['min_length']) && $len < (int) $rules['min_length']) {
                        Response::error("'{$label}' must be at least {$rules['min_length']} characters.", 422);
                    }
                    if (isset($rules['max_length']) && $len > (int) $rules['max_length']) {
                        Response::error("'{$label}' must be at most {$rules['max_length']} characters.", 422);
                    }
                    if (!empty($rules['pattern']) && @preg_match('/' . $rules['pattern'] . '/u', $val) === 0) {
                        Response::error("'{$label}' format is invalid.", 422);
                    }
                    break;
            }

            $cleanData[$key] = Validator::cleanString($val, 1000);
        }

        return [
            'form_data'     => $cleanData,
            'documents'     => $documentsToStore,
            'staged_tokens' => $usedStagedTokens,
        ];
    }
}
