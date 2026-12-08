<?php
/**
 * Pure-PHP Multi-Sheet Excel (.xlsx) Exporter
 * รองรับ Merge Cells, สไตล์ตารางมาตรฐาน (เส้นขอบดำ, ตัวอักษรสีแดงสำหรับมาสาย),
 * และตั้งค่าหน้ากระดาษแนวนอน (Landscape Fit-to-1-Page-Wide) พร้อมสั่งปริ้นได้ทันที
 */

function xlsxXmlEscape(string $str): string {
    $str = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $str);
    return htmlspecialchars($str, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function xlsxColumnLetter(int $colIndex): string {
    $letter = '';
    while ($colIndex > 0) {
        $mod = ($colIndex - 1) % 26;
        $letter = chr(65 + $mod) . $letter;
        $colIndex = intdiv($colIndex - 1, 26);
    }
    return $letter;
}

function xlsxSanitizeSheetName(string $name, array &$usedNames): string {
    $clean = preg_replace('/[\\\\\/\?\*\[\]\:]/u', ' ', trim($name));
    if ($clean === '') {
        $clean = 'Sheet';
    }
    $clean = mb_substr($clean, 0, 31, 'UTF-8');
    $base = $clean;
    $i = 2;
    while (in_array(mb_strtolower($clean, 'UTF-8'), $usedNames, true)) {
        $suffix = " ({$i})";
        $clean = mb_substr($base, 0, 31 - mb_strlen($suffix, 'UTF-8'), 'UTF-8') . $suffix;
        $i++;
    }
    $usedNames[] = mb_strtolower($clean, 'UTF-8');
    return $clean;
}

/**
 * Style IDs ใน xl/styles.xml:
 * 0 = Default (normal, no border)
 * 1 = Title banner (bold 12pt black, left, no border)
 * 2 = Blue summary header (bold 11pt white on blue, center, gray border)
 * 3 = Normal summary data (11pt black, left, gray border)
 * 4 = Total row (bold 11pt black on light gray, gray border)
 * 5 = Late highlight fill (bold 11pt dark red on soft red, center, gray border)
 * 6 = Print-template Header (bold 11pt black on white, center/center, crisp black border)
 * 7 = Print-template Data Center (11pt black on white, center/center, crisp black border)
 * 8 = Print-template Data Left (11pt black on white, left/center, crisp black border)
 * 9 = Print-template Data Right (11pt black on white, right/center, crisp black border)
 * 10 = Print-template Late Red Text (11pt red #DC2626 on white, center/center, crisp black border)
 * 11 = Print-template Leave Text (11pt blue #1D4ED8 on white, center/center, crisp black border)
 */
function xlsxBuildSheetXml(array $sheet): string {
    $headers     = $sheet['headers'] ?? [];
    $headerRows  = $sheet['header_rows'] ?? [];
    $rows        = $sheet['rows'] ?? [];
    $merges      = $sheet['merges'] ?? [];
    $customCols  = $sheet['col_widths'] ?? [];
    $title       = trim((string)($sheet['title'] ?? ''));
    $blankAfterTitle = !empty($sheet['blank_after_title']);
    $landscape   = !array_key_exists('landscape', $sheet) || !empty($sheet['landscape']);

    $colWidths = [];
    foreach ($headers as $idx => $h) {
        $colWidths[$idx] = max(10, min(46, mb_strlen((string)$h, 'UTF-8') + 6));
    }

    $xmlRows = [];
    $rowNum = 1;

    if ($title !== '') {
        $xmlRows[] = '<row r="' . $rowNum . '" ht="24" customHeight="1">'
            . '<c r="A' . $rowNum . '" t="inlineStr" s="1"><is><t>' . xlsxXmlEscape($title) . '</t></is></c>'
            . '</row>';
        $rowNum++;
        if ($blankAfterTitle) {
            $xmlRows[] = '<row r="' . $rowNum . '" ht="10" customHeight="1"/>';
            $rowNum++;
        }
    }

    // โหมดหัวตารางหลายแถว (เช่น ตารางรายสัปดาห์ 2 แถวพร้อมผสานเซลล์)
    if (!empty($headerRows)) {
        foreach ($headerRows as $hRow) {
            $hCells  = $hRow['cells'] ?? $hRow;
            $hStyle  = (int)($hRow['style'] ?? 6);
            $hHeight = isset($hRow['height']) ? (float)$hRow['height'] : 22;
            $cellsXml = '';
            foreach ($hCells as $cIdx => $hVal) {
                $cellStyle = $hStyle;
                if (is_array($hVal) && array_key_exists('v', $hVal)) {
                    $cellStyle = (int)($hVal['s'] ?? $hStyle);
                    $hVal = $hVal['v'];
                }
                $ref = xlsxColumnLetter($cIdx + 1) . $rowNum;
                $txt = (string)$hVal;
                $cellsXml .= '<c r="' . $ref . '" t="inlineStr" s="' . $cellStyle . '"><is><t>' . xlsxXmlEscape($txt) . '</t></is></c>';
            }
            $xmlRows[] = '<row r="' . $rowNum . '" ht="' . $hHeight . '" customHeight="1">' . $cellsXml . '</row>';
            $rowNum++;
        }
    } elseif (!empty($headers)) {
        $cellsXml = '';
        foreach ($headers as $cIdx => $hText) {
            $ref = xlsxColumnLetter($cIdx + 1) . $rowNum;
            $cellsXml .= '<c r="' . $ref . '" t="inlineStr" s="2"><is><t>' . xlsxXmlEscape((string)$hText) . '</t></is></c>';
        }
        $xmlRows[] = '<row r="' . $rowNum . '" ht="22" customHeight="1">' . $cellsXml . '</row>';
        $rowNum++;
    }

    foreach ($rows as $rowItem) {
        $rowStyle = 3;
        $rowHeight = null;
        if (is_array($rowItem) && array_key_exists('cells', $rowItem)) {
            $cells = $rowItem['cells'];
            $rowStyle = (int)($rowItem['style'] ?? 3);
            $rowHeight = isset($rowItem['height']) ? (float)$rowItem['height'] : null;
        } else {
            $cells = $rowItem;
        }

        $cellsXml = '';
        foreach ($cells as $cIdx => $val) {
            $ref = xlsxColumnLetter($cIdx + 1) . $rowNum;
            $cellStyle = $rowStyle;

            if (is_array($val) && array_key_exists('v', $val)) {
                $cellStyle = (int)($val['s'] ?? $rowStyle);
                $val = $val['v'];
            }

            if (!isset($customCols[$cIdx])) {
                $strLen = mb_strlen((string)$val, 'UTF-8') + 4;
                $colWidths[$cIdx] = max($colWidths[$cIdx] ?? 10, min(46, $strLen));
            }

            if (is_int($val) || is_float($val)) {
                $cellsXml .= '<c r="' . $ref . '" t="n" s="' . $cellStyle . '"><v>' . $val . '</v></c>';
            } else {
                $text = (string)$val;
                $preserve = (strpos($text, "\n") !== false || preg_match('/^\s|\s$/u', $text)) ? ' xml:space="preserve"' : '';
                $cellsXml .= '<c r="' . $ref . '" t="inlineStr" s="' . $cellStyle . '"><is><t' . $preserve . '>' . xlsxXmlEscape($text) . '</t></is></c>';
            }
        }
        $htAttr = $rowHeight !== null ? (' ht="' . $rowHeight . '" customHeight="1"') : '';
        $xmlRows[] = '<row r="' . $rowNum . '"' . $htAttr . '>' . $cellsXml . '</row>';
        $rowNum++;
    }

    // ส่วนลงนามรับรองท้ายชีต (ถ้าเปิดใช้งาน)
    if (!empty($sheet['include_signatures'])) {
        $rowNum++;
        $sigBlocks = $sheet['signature_blocks'] ?? [
            ['col' => 1, 'role' => 'ผู้จัดทำรายงาน (Admin)'],
            ['col' => 6, 'role' => 'ผู้ตรวจสอบ (ผู้จัดการ / หัวหน้างาน)'],
            ['col' => 12, 'role' => 'ผู้อนุมัติ (ผู้อำนวยการ)'],
        ];
        $sigLines = [
            ['text' => 'ลงชื่อ ..................................................', 'ht' => 24],
            ['text' => '( ........................................................ )', 'ht' => 20],
            ['text' => null, 'ht' => 20],
            ['text' => 'วันที่ ........... / ........... / ...............', 'ht' => 20],
        ];
        foreach ($sigLines as $lineCfg) {
            $cellsXml = '';
            foreach ($sigBlocks as $blk) {
                $colIdx = $blk['col'];
                $txt = $lineCfg['text'] ?? $blk['role'];
                $ref = xlsxColumnLetter($colIdx) . $rowNum;
                $cellsXml .= '<c r="' . $ref . '" t="inlineStr" s="0"><is><t>' . xlsxXmlEscape($txt) . '</t></is></c>';
            }
            $xmlRows[] = '<row r="' . $rowNum . '" ht="' . $lineCfg['ht'] . '" customHeight="1">' . $cellsXml . '</row>';
            $rowNum++;
        }
    }

    foreach ($customCols as $cIdx => $w) {
        $colWidths[$cIdx] = $w;
    }

    $colsXml = '';
    if (!empty($colWidths)) {
        $colsXml = '<cols>';
        ksort($colWidths);
        foreach ($colWidths as $cIdx => $width) {
            $colNo = $cIdx + 1;
            $colsXml .= '<col min="' . $colNo . '" max="' . $colNo . '" width="' . $width . '" customWidth="1"/>';
        }
        $colsXml .= '</cols>';
    }

    $mergeXml = '';
    if (!empty($merges)) {
        $mergeXml = '<mergeCells count="' . count($merges) . '">';
        foreach ($merges as $ref) {
            $mergeXml .= '<mergeCell ref="' . xlsxXmlEscape($ref) . '"/>';
        }
        $mergeXml .= '</mergeCells>';
    }

    $sheetPr = $landscape ? '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>' : '';
    $pageSetup = $landscape
        ? '<pageMargins left="0.3" right="0.3" top="0.4" bottom="0.4" header="0.2" footer="0.2"/>'
          . '<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
        : '';

    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . $sheetPr
        . $colsXml
        . '<sheetData>' . implode('', $xmlRows) . '</sheetData>'
        . $mergeXml
        . $pageSetup
        . '</worksheet>';
}

/**
 * สร้างไบนารีไฟล์ ZIP มาตรฐานด้วย Pure PHP
 */
function xlsxBuildZipBinary(array $files): string {
    $useDeflate = function_exists('gzdeflate');
    $localData = '';
    $centralDir = '';
    $offset = 0;
    $count = 0;

    $now = getdate();
    $dosTime = (($now['hours'] << 11) | ($now['minutes'] << 5) | ($now['seconds'] >> 1));
    $dosDate = ((max(1980, $now['year']) - 1980) << 9) | ($now['mon'] << 5) | $now['mday'];

    foreach ($files as $filename => $content) {
        $uncompressedSize = strlen($content);
        $crc = crc32($content);
        if ($useDeflate) {
            $compressed = gzdeflate($content, 6);
            $method = 8;
        } else {
            $compressed = $content;
            $method = 0;
        }
        $compressedSize = strlen($compressed);
        $nameLen = strlen($filename);

        $localHeader = pack(
            'VvvvvvVVVvv',
            0x04034b50,
            20,
            0,
            $method,
            $dosTime,
            $dosDate,
            $crc,
            $compressedSize,
            $uncompressedSize,
            $nameLen,
            0
        ) . $filename;

        $centralHeader = pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014b50,
            20,
            20,
            0,
            $method,
            $dosTime,
            $dosDate,
            $crc,
            $compressedSize,
            $uncompressedSize,
            $nameLen,
            0,
            0,
            0,
            0,
            0,
            $offset
        ) . $filename;

        $localData .= $localHeader . $compressed;
        $centralDir .= $centralHeader;
        $offset = strlen($localData);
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
        strlen($localData),
        0
    );

    return $localData . $centralDir . $eocd;
}

/**
 * สร้างไบนารีไฟล์ Excel (.xlsx) จากชุดชีต
 */
function buildXlsxBinary(array $sheets): string {
    $usedNames = [];
    $sheetOverrides = '';
    $workbookSheets = '';
    $workbookRels = '';
    $zipFiles = [];

    foreach ($sheets as $idx => $sheet) {
        $num = $idx + 1;
        $rId = 'rId' . $num;
        $sheetName = xlsxSanitizeSheetName((string)($sheet['name'] ?? "Sheet{$num}"), $usedNames);

        $sheetOverrides .= '<Override PartName="/xl/worksheets/sheet' . $num . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $workbookSheets .= '<sheet name="' . xlsxXmlEscape($sheetName) . '" sheetId="' . $num . '" r:id="' . $rId . '"/>';
        $workbookRels   .= '<Relationship Id="' . $rId . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $num . '.xml"/>';

        $zipFiles['xl/worksheets/sheet' . $num . '.xml'] = xlsxBuildSheetXml($sheet);
    }

    $styleRelId = 'rId' . (count($sheets) + 1);
    $workbookRels .= '<Relationship Id="' . $styleRelId . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

    $zipFiles['[Content_Types].xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . $sheetOverrides
        . '</Types>';

    $zipFiles['_rels/.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';

    $zipFiles['xl/workbook.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets>' . $workbookSheets . '</sheets>'
        . '</workbook>';

    $zipFiles['xl/_rels/workbook.xml.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . $workbookRels
        . '</Relationships>';

    $zipFiles['xl/styles.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="7">'
        .   '<font><sz val="11"/><name val="Tahoma"/></font>'                                              // 0: normal black
        .   '<font><b/><sz val="12"/><color rgb="FF000000"/><name val="Tahoma"/></font>'                   // 1: title bold black
        .   '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Tahoma"/></font>'                   // 2: header bold white
        .   '<font><b/><sz val="11"/><color rgb="FFB91C1C"/><name val="Tahoma"/></font>'                   // 3: bold dark red
        .   '<font><b/><sz val="11"/><color rgb="FF000000"/><name val="Tahoma"/></font>'                   // 4: bold black 11pt
        .   '<font><sz val="11"/><color rgb="FFDC2626"/><name val="Tahoma"/></font>'                       // 5: late red text (#DC2626)
        .   '<font><sz val="10"/><color rgb="FF1D4ED8"/><name val="Tahoma"/></font>'                       // 6: leave blue text
        . '</fonts>'
        . '<fills count="5">'
        .   '<fill><patternFill patternType="none"/></fill>'                                               // 0
        .   '<fill><patternFill patternType="gray125"/></fill>'                                            // 1
        .   '<fill><patternFill patternType="solid"><fgColor rgb="FF1D4ED8"/><bgColor indexed="64"/></patternFill></fill>' // 2: blue
        .   '<fill><patternFill patternType="solid"><fgColor rgb="FFE2E8F0"/><bgColor indexed="64"/></patternFill></fill>' // 3: gray total
        .   '<fill><patternFill patternType="solid"><fgColor rgb="FFFEE2E2"/><bgColor indexed="64"/></patternFill></fill>' // 4: soft red
        . '</fills>'
        . '<borders count="3">'
        .   '<border><left/><right/><top/><bottom/><diagonal/></border>'                                   // 0: none
        .   '<border>'                                                                                     // 1: thin slate gray
        .     '<left style="thin"><color rgb="FFCBD5E1"/></left>'
        .     '<right style="thin"><color rgb="FFCBD5E1"/></right>'
        .     '<top style="thin"><color rgb="FFCBD5E1"/></top>'
        .     '<bottom style="thin"><color rgb="FFCBD5E1"/></bottom>'
        .     '<diagonal/>'
        .   '</border>'
        .   '<border>'                                                                                     // 2: crisp black border (print template)
        .     '<left style="thin"><color rgb="FF000000"/></left>'
        .     '<right style="thin"><color rgb="FF000000"/></right>'
        .     '<top style="thin"><color rgb="FF000000"/></top>'
        .     '<bottom style="thin"><color rgb="FF000000"/></bottom>'
        .     '<diagonal/>'
        .   '</border>'
        . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="12">'
        .   '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'                                                                                                                          // 0
        .   '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment vertical="center"/></xf>'                                                      // 1: title
        .   '<xf numFmtId="0" fontId="2" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'    // 2: blue header
        .   '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'                                                     // 3: normal data
        .   '<xf numFmtId="0" fontId="4" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'                         // 4: total row
        .   '<xf numFmtId="0" fontId="3" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'    // 5: late highlight fill
        .   '<xf numFmtId="0" fontId="4" fillId="0" borderId="2" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'                  // 6: template header
        .   '<xf numFmtId="0" fontId="0" fillId="0" borderId="2" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'                                 // 7: template center
        .   '<xf numFmtId="0" fontId="0" fillId="0" borderId="2" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'                                   // 8: template left (name)
        .   '<xf numFmtId="0" fontId="0" fillId="0" borderId="2" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'                                  // 9: template right (seq)
        .   '<xf numFmtId="0" fontId="5" fillId="0" borderId="2" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'                  // 10: template late red text
        .   '<xf numFmtId="0" fontId="6" fillId="0" borderId="2" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'                  // 11: template leave text
        . '</cellXfs>'
        . '</styleSheet>';

    return xlsxBuildZipBinary($zipFiles);
}

/**
 * ส่งไฟล์ Excel (.xlsx) ดาวน์โหลดไปยังเบราว์เซอร์ทันที
 */
function outputXlsxDownload(string $filename, array $sheets): void {
    $binary = buildXlsxBinary($sheets);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $asciiFallback = preg_replace('/[^A-Za-z0-9_\-\.]/', '_', $filename);
    if ($asciiFallback === '' || $asciiFallback === '.xlsx') {
        $asciiFallback = 'report.xlsx';
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $asciiFallback . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
    header('Content-Length: ' . strlen($binary));
    header('Cache-Control: max-age=0');
    echo $binary;
    exit;
}
