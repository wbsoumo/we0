<?php
declare(strict_types=1);

class XlsxExporter
{
    private static function xmlEscape(string $value): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
        return htmlspecialchars($clean, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private static function colLetter(int $index): string
    {
        $letter = '';
        $n = $index + 1;
        while ($n > 0) {
            $rem = ($n - 1) % 26;
            $letter = chr(65 + $rem) . $letter;
            $n = intdiv($n - 1, 26);
        }
        return $letter;
    }

    private static function sanitizeSheetName(string $name, array &$usedNames): string
    {
        $clean = preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', trim($name)) ?: 'Report';
        $clean = preg_replace('/\s+/', ' ', $clean) ?: 'Report';
        $base = mb_substr($clean, 0, 28, 'UTF-8');
        $candidate = $base;
        $i = 2;
        while (isset($usedNames[strtolower($candidate)])) {
            $suffix = ' ' . $i++;
            $candidate = mb_substr($base, 0, 31 - strlen($suffix), 'UTF-8') . $suffix;
        }
        $usedNames[strtolower($candidate)] = true;
        return $candidate;
    }

    private static function buildStylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="3">'
            . '<numFmt numFmtId="164" formatCode="#,##0"/>'
            . '<numFmt numFmtId="165" formatCode="#,##0.00"/>'
            . '<numFmt numFmtId="166" formatCode="0.0&quot;%&quot;"/>'
            . '</numFmts>'
            . '<fonts count="6">'
            . '<font><sz val="10"/><name val="Calibri"/><color rgb="FF1E293B"/></font>' // 0 normal
            . '<font><b/><sz val="14"/><name val="Calibri"/><color rgb="FF1E1B4B"/></font>' // 1 title
            . '<font><i/><sz val="9"/><name val="Calibri"/><color rgb="FF64748B"/></font>' // 2 subtitle
            . '<font><b/><sz val="10"/><name val="Calibri"/><color rgb="FFFFFFFF"/></font>' // 3 table header white
            . '<font><b/><sz val="10"/><name val="Calibri"/><color rgb="FF334155"/></font>' // 4 kpi label
            . '<font><b/><sz val="11"/><name val="Calibri"/><color rgb="FF4338CA"/></font>' // 5 kpi value
            . '</fonts>'
            . '<fills count="6">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFEEF2FF"/></patternFill></fill>' // 2 indigo soft
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF4338CA"/></patternFill></fill>' // 3 indigo dark header
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF8FAFC"/></patternFill></fill>' // 4 zebra soft gray
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFFFFFFF"/></patternFill></fill>' // 5 white
            . '</fills>'
            . '<borders count="2">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border>'
            . '<left style="thin"><color rgb="FFE2E8F0"/></left>'
            . '<right style="thin"><color rgb="FFE2E8F0"/></right>'
            . '<top style="thin"><color rgb="FFE2E8F0"/></top>'
            . '<bottom style="thin"><color rgb="FFE2E8F0"/></bottom>'
            . '</border>'
            . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="14">'
            // 0: default
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            // 1: title
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            // 2: subtitle
            . '<xf numFmtId="0" fontId="2" fillId="5" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            // 3: kpi label
            . '<xf numFmtId="0" fontId="4" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            // 4: kpi value
            . '<xf numFmtId="164" fontId="5" fillId="2" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 5: table header
            . '<xf numFmtId="0" fontId="3" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            // 6: odd text (white)
            . '<xf numFmtId="0" fontId="0" fillId="5" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            // 7: even text (zebra)
            . '<xf numFmtId="0" fontId="0" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            // 8: odd int
            . '<xf numFmtId="164" fontId="0" fillId="5" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 9: even int
            . '<xf numFmtId="164" fontId="0" fillId="4" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 10: odd money
            . '<xf numFmtId="165" fontId="0" fillId="5" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 11: even money
            . '<xf numFmtId="165" fontId="0" fillId="4" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 12: odd percent
            . '<xf numFmtId="166" fontId="0" fillId="5" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 13: even percent
            . '<xf numFmtId="166" fontId="0" fillId="4" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            . '</cellXfs>'
            . '</styleSheet>';
    }

    private static function buildSheetXml(array $sheet): string
    {
        $title = (string) ($sheet['title'] ?? 'PulseFlow Report');
        $subtitle = (string) ($sheet['subtitle'] ?? ('Generated: ' . date('Y-m-d H:i:s')));
        $summary = is_array($sheet['summary'] ?? null) ? $sheet['summary'] : [];
        $headers = array_values($sheet['headers'] ?? []);
        $types = array_values($sheet['types'] ?? []);
        $rows = array_values($sheet['rows'] ?? []);
        $colCount = max(1, count($headers));

        $colWidths = [];
        for ($c = 0; $c < $colCount; $c++) {
            $colWidths[$c] = max(12, mb_strlen((string) ($headers[$c] ?? ''), 'UTF-8') + 4);
        }

        $xmlRows = [];
        $merges = [];
        $rowIdx = 1;

        // Row 1: Title Banner
        $lastColLetter = self::colLetter($colCount - 1);
        $titleCells = '<c r="A' . $rowIdx . '" t="inlineStr" s="1"><is><t>' . self::xmlEscape($title) . '</t></is></c>';
        for ($c = 1; $c < $colCount; $c++) {
            $titleCells .= '<c r="' . self::colLetter($c) . $rowIdx . '" s="1"/>';
        }
        $xmlRows[] = '<row r="' . $rowIdx . '" ht="26" customHeight="1">' . $titleCells . '</row>';
        if ($colCount > 1) {
            $merges[] = "A{$rowIdx}:{$lastColLetter}{$rowIdx}";
        }
        $rowIdx++;

        // Row 2: Subtitle / Filters
        $subCells = '<c r="A' . $rowIdx . '" t="inlineStr" s="2"><is><t>' . self::xmlEscape($subtitle) . '</t></is></c>';
        for ($c = 1; $c < $colCount; $c++) {
            $subCells .= '<c r="' . self::colLetter($c) . $rowIdx . '" s="2"/>';
        }
        $xmlRows[] = '<row r="' . $rowIdx . '" ht="18" customHeight="1">' . $subCells . '</row>';
        if ($colCount > 1) {
            $merges[] = "A{$rowIdx}:{$lastColLetter}{$rowIdx}";
        }
        $rowIdx++;

        // Optional Summary KPI strip (pairs of Label + Value)
        if (!empty($summary)) {
            $kpiCells = '';
            $c = 0;
            foreach ($summary as $item) {
                $lbl = (string) ($item[0] ?? '');
                $val = $item[1] ?? 0;
                $c1 = self::colLetter($c);
                $c2 = self::colLetter($c + 1);
                $kpiCells .= '<c r="' . $c1 . $rowIdx . '" t="inlineStr" s="3"><is><t>' . self::xmlEscape($lbl) . '</t></is></c>';
                if (is_numeric($val)) {
                    $kpiCells .= '<c r="' . $c2 . $rowIdx . '" t="n" s="4"><v>' . (float) $val . '</v></c>';
                } else {
                    $kpiCells .= '<c r="' . $c2 . $rowIdx . '" t="inlineStr" s="4"><is><t>' . self::xmlEscape((string) $val) . '</t></is></c>';
                }
                $colWidths[$c] = max($colWidths[$c] ?? 12, mb_strlen($lbl, 'UTF-8') + 3);
                $colWidths[$c + 1] = max($colWidths[$c + 1] ?? 12, mb_strlen((string) $val, 'UTF-8') + 4);
                $c += 2;
            }
            $xmlRows[] = '<row r="' . $rowIdx . '" ht="20" customHeight="1">' . $kpiCells . '</row>';
            $rowIdx++;
        }

        // Blank separator row
        $rowIdx++;

        // Table Header Row
        $headerRowIdx = $rowIdx;
        $hdrCells = '';
        for ($c = 0; $c < count($headers); $c++) {
            $colRef = self::colLetter($c) . $rowIdx;
            $hdrCells .= '<c r="' . $colRef . '" t="inlineStr" s="5"><is><t>' . self::xmlEscape((string) $headers[$c]) . '</t></is></c>';
        }
        $xmlRows[] = '<row r="' . $rowIdx . '" ht="22" customHeight="1">' . $hdrCells . '</row>';
        $rowIdx++;

        // Data Rows
        foreach ($rows as $rIdx => $row) {
            $isEven = ($rIdx % 2 === 1);
            $cells = '';
            for ($c = 0; $c < count($headers); $c++) {
                $val = $row[$c] ?? '';
                $type = $types[$c] ?? 'auto';
                $colRef = self::colLetter($c) . $rowIdx;

                $strVal = is_scalar($val) ? (string) $val : '';
                $colWidths[$c] = min(48, max($colWidths[$c], mb_strlen($strVal, 'UTF-8') + 3));

                if ($type === 'int' || ($type === 'auto' && is_int($val))) {
                    $num = is_numeric($val) ? (float) $val : 0;
                    $style = $isEven ? 9 : 8;
                    $cells .= '<c r="' . $colRef . '" t="n" s="' . $style . '"><v>' . $num . '</v></c>';
                } elseif ($type === 'money' || ($type === 'auto' && is_float($val))) {
                    $num = is_numeric($val) ? (float) $val : 0.0;
                    $style = $isEven ? 11 : 10;
                    $cells .= '<c r="' . $colRef . '" t="n" s="' . $style . '"><v>' . $num . '</v></c>';
                } elseif ($type === 'percent') {
                    $cleanPct = rtrim(trim($strVal), '%');
                    if (is_numeric($cleanPct)) {
                        $style = $isEven ? 13 : 12;
                        $cells .= '<c r="' . $colRef . '" t="n" s="' . $style . '"><v>' . (float) $cleanPct . '</v></c>';
                    } else {
                        $style = $isEven ? 7 : 6;
                        $cells .= '<c r="' . $colRef . '" t="inlineStr" s="' . $style . '"><is><t>' . self::xmlEscape($strVal) . '</t></is></c>';
                    }
                } elseif ($type === 'auto' && $strVal !== '' && is_numeric($strVal) && !preg_match('/^0\d+/', $strVal)) {
                    $style = str_contains($strVal, '.') ? ($isEven ? 11 : 10) : ($isEven ? 9 : 8);
                    $cells .= '<c r="' . $colRef . '" t="n" s="' . $style . '"><v>' . (float) $strVal . '</v></c>';
                } else {
                    $style = $isEven ? 7 : 6;
                    $cells .= '<c r="' . $colRef . '" t="inlineStr" s="' . $style . '"><is><t>' . self::xmlEscape($strVal) . '</t></is></c>';
                }
            }
            $xmlRows[] = '<row r="' . $rowIdx . '" ht="18" customHeight="1">' . $cells . '</row>';
            $rowIdx++;
        }

        $colsXml = '<cols>';
        for ($c = 0; $c < $colCount; $c++) {
            $w = min(48, max(12, (int) ($colWidths[$c] ?? 14)));
            $colNum = $c + 1;
            $colsXml .= '<col min="' . $colNum . '" max="' . $colNum . '" width="' . $w . '" customWidth="1"/>';
        }
        $colsXml .= '</cols>';

        $mergeXml = '';
        if (!empty($merges)) {
            $mergeXml = '<mergeCells count="' . count($merges) . '">';
            foreach ($merges as $ref) {
                $mergeXml .= '<mergeCell ref="' . $ref . '"/>';
            }
            $mergeXml .= '</mergeCells>';
        }

        $lastDataRow = max($headerRowIdx, $rowIdx - 1);
        $autoFilterXml = count($headers) > 0
            ? '<autoFilter ref="A' . $headerRowIdx . ':' . self::colLetter(count($headers) - 1) . $lastDataRow . '"/>'
            : '';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0">'
            . '<pane ySplit="' . $headerRowIdx . '" topLeftCell="A' . ($headerRowIdx + 1) . '" activePane="bottomLeft" state="frozen"/>'
            . '</sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="18"/>'
            . $colsXml
            . '<sheetData>' . implode('', $xmlRows) . '</sheetData>'
            . $autoFilterXml
            . $mergeXml
            . '</worksheet>';
    }

    /**
     * Build a multi-sheet OOXML .xlsx binary string.
     */
    public static function buildWorkbook(array $sheets): string
    {
        if (empty($sheets)) {
            $sheets = [['name' => 'Report', 'title' => 'Empty Report', 'headers' => ['Message'], 'rows' => [['No records available']]]];
        }

        $usedNames = [];
        $prepared = [];
        foreach ($sheets as $sheet) {
            $sheet['name'] = self::sanitizeSheetName((string) ($sheet['name'] ?? 'Sheet'), $usedNames);
            $prepared[] = $sheet;
        }

        $files = [];
        $overrides = [
            '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>',
            '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>',
        ];
        $sheetTags = '';
        $wbRels = [
            '<Relationship Id="rIdStyles" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>',
        ];

        foreach ($prepared as $idx => $sheet) {
            $num = $idx + 1;
            $path = "xl/worksheets/sheet{$num}.xml";
            $files[$path] = self::buildSheetXml($sheet);
            $overrides[] = '<Override PartName="/' . $path . '" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $sheetTags .= '<sheet name="' . self::xmlEscape($sheet['name']) . '" sheetId="' . $num . '" r:id="rIdSheet' . $num . '"/>';
            $wbRels[] = '<Relationship Id="rIdSheet' . $num . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $num . '.xml"/>';
        }

        $files['[Content_Types].xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . implode('', $overrides)
            . '</Types>';

        $files['_rels/.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';

        $files['xl/workbook.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $sheetTags . '</sheets>'
            . '</workbook>';

        $files['xl/_rels/workbook.xml.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . implode('', $wbRels)
            . '</Relationships>';

        $files['xl/styles.xml'] = self::buildStylesXml();

        if (class_exists('ZipArchive')) {
            $tmp = tempnam(sys_get_temp_dir(), 'pfxlsx_');
            if ($tmp !== false) {
                $zip = new ZipArchive();
                if ($zip->open($tmp, ZipArchive::OVERWRITE) === true) {
                    foreach ($files as $name => $content) {
                        $zip->addFromString($name, $content);
                    }
                    $zip->close();
                    $bin = (string) file_get_contents($tmp);
                    @unlink($tmp);
                    return $bin;
                }
                @unlink($tmp);
            }
        }

        return self::buildStoreZip($files);
    }

    /**
     * Pure-PHP Store-ZIP fallback if ZipArchive is disabled on a server.
     */
    private static function buildStoreZip(array $files): string
    {
        $data = '';
        $centralDir = '';
        $offset = 0;
        $count = 0;

        foreach ($files as $name => $content) {
            $nameLen = strlen($name);
            $len = strlen($content);
            $crc = crc32($content);

            $localHeader = pack(
                'VvvvvvVVVvv',
                0x04034b50,
                20,
                0,
                0,
                0,
                0,
                $crc,
                $len,
                $len,
                $nameLen,
                0
            ) . $name;

            $data .= $localHeader . $content;

            $centralHeader = pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50,
                20,
                20,
                0,
                0,
                0,
                0,
                $crc,
                $len,
                $len,
                $nameLen,
                0,
                0,
                0,
                0,
                0,
                $offset
            ) . $name;

            $centralDir .= $centralHeader;
            $offset += strlen($localHeader) + $len;
            $count++;
        }

        $eocd = pack(
            'VvvvvVVv',
            0x06054b50,
            0,
            0,
            $count,
            $count,
            strlen($centralDir),
            $offset,
            0
        );

        return $data . $centralDir . $eocd;
    }

    public static function outputWorkbook(string $filename, array $sheets): void
    {
        $safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename) ?: 'report.xlsx';
        if (!str_ends_with(strtolower($safeName), '.xlsx')) {
            $safeName .= '.xlsx';
        }
        $bin = self::buildWorkbook($sheets);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $safeName . '"');
        header('Content-Length: ' . strlen($bin));
        header('Cache-Control: max-age=0, no-cache, must-revalidate');
        echo $bin;
        exit;
    }
}
