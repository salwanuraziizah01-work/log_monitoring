<?php
date_default_timezone_set('Asia/Jakarta');

// =========================================================================
// KONFIGURASI DEFAULT AMBANG BATAS PERINGATAN (ALERT)
// =========================================================================
$alertDefaults = [
    'max_on_hours'       => 16, // Peringatan jika menyala terus-menerus >= 16 jam tanpa shutdown/sleep
    'min_crash_count'    => 2,  // Peringatan jika crash (Event 41/6008) >= 2 kali pada periode aktif
    'stale_report_days'  => 2,  // Peringatan jika tidak melapor >= 2 hari dari waktu sekarang
    'lookback_log_files' => 30, // Jumlah file log terakhir yang dipindai untuk melacak PC pasif/offline
];

$logDir = __DIR__ . '/logs';
$availableDates  = [];
$availableMonths = [];
$allLogFiles     = [];

if (is_dir($logDir)) {
    $allLogFiles = glob($logDir . '/log_*.jsonl') ?: [];
    rsort($allLogFiles);
    foreach ($allLogFiles as $file) {
        if (preg_match('/log_(\d{4}-\d{2}-\d{2})\.jsonl$/', basename($file), $m)) {
            $availableDates[] = $m[1];
            $availableMonths[substr($m[1], 0, 7)] = true;
        }
    }
    rsort($availableDates);
    $availableMonths = array_keys($availableMonths);
    rsort($availableMonths);
}

// Parameter Filter & Ambang Batas (bisa dioverride via UI)
$mode = $_GET['mode'] ?? 'daily';
if (!in_array($mode, ['daily', 'weekly', 'monthly'], true)) {
    $mode = 'daily';
}

$rawDate  = $_GET['date'] ?? '';
$rawMonth = $_GET['month'] ?? '';

$selectedDate  = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate) ? $rawDate : ($availableDates[0] ?? date('Y-m-d'));
$selectedMonth = preg_match('/^\d{4}-\d{2}$/', $rawMonth) ? $rawMonth : ($availableMonths[0] ?? substr($selectedDate, 0, 7));
$selectedHost  = trim($_GET['host'] ?? '');
$selectedCat   = $_GET['cat'] ?? '';
$showAll24h    = ($mode === 'daily') && isset($_GET['all24h']) && $_GET['all24h'] === '1';
$exportType    = $_GET['export'] ?? '';

// Default Detail Log Event: tampilkan SEMUA log dari seluruh file
$evRange = $_GET['ev_range'] ?? 'all';
if (!in_array($evRange, ['all', 'period', '12h', '1d', '1w', '1m'], true)) {
    $evRange = 'all';
}
$showRawDup = isset($_GET['raw_dup']) && $_GET['raw_dup'] === '1';

$maxOnHours      = isset($_GET['alert_on']) && is_numeric($_GET['alert_on'])
    ? max(1, min(720, (int)$_GET['alert_on']))
    : $alertDefaults['max_on_hours'];
$minCrashCount   = isset($_GET['alert_crash']) && is_numeric($_GET['alert_crash'])
    ? max(1, min(100, (int)$_GET['alert_crash']))
    : $alertDefaults['min_crash_count'];
$staleReportDays = isset($_GET['alert_stale']) && is_numeric($_GET['alert_stale'])
    ? max(1, min(90, (int)$_GET['alert_stale']))
    : $alertDefaults['stale_report_days'];

// =========================================================================
// HELPER FUNCTIONS
// =========================================================================
function e(string $val): string {
    return htmlspecialchars($val, ENT_QUOTES, 'UTF-8');
}

function mapEvent(int $id): array {
    $map = [
        12   => ['label' => 'OS Startup',          'cat' => 'startup',  'color' => '#16a34a', 'bg' => '#dcfce7'],
        6005 => ['label' => 'EventLog Start',      'cat' => 'startup',  'color' => '#15803d', 'bg' => '#dcfce7'],
        13   => ['label' => 'OS Shutdown',         'cat' => 'shutdown', 'color' => '#475569', 'bg' => '#e2e8f0'],
        6006 => ['label' => 'EventLog Stop',       'cat' => 'shutdown', 'color' => '#475569', 'bg' => '#e2e8f0'],
        1074 => ['label' => 'Shutdown/Restart',    'cat' => 'shutdown', 'color' => '#334155', 'bg' => '#e2e8f0'],
        42   => ['label' => 'Sleep',               'cat' => 'sleep',    'color' => '#b45309', 'bg' => '#fef3c7'],
        506  => ['label' => 'Modern Standby',      'cat' => 'sleep',    'color' => '#b45309', 'bg' => '#fef3c7'],
        107  => ['label' => 'Wake from Sleep',     'cat' => 'wake',     'color' => '#0369a1', 'bg' => '#e0f2fe'],
        507  => ['label' => 'Exit Standby',        'cat' => 'wake',     'color' => '#0369a1', 'bg' => '#e0f2fe'],
        41   => ['label' => 'Kernel-Power Crash',  'cat' => 'crash',    'color' => '#b91c1c', 'bg' => '#fee2e2'],
        6008 => ['label' => 'Unexpected Shutdown', 'cat' => 'crash',    'color' => '#b91c1c', 'bg' => '#fee2e2'],
    ];
    return $map[$id] ?? ['label' => "Event $id", 'cat' => 'other', 'color' => '#6b7280', 'bg' => '#f3f4f6'];
}

function mapCategoryToState(string $cat): ?string {
    switch ($cat) {
        case 'startup':
        case 'wake':
            return 'on';
        case 'sleep':
            return 'sleep';
        case 'shutdown':
            return 'off';
        default:
            return null;
    }
}

function formatDuration(int $seconds): string {
    if ($seconds <= 0) return '0m';
    $hours = intdiv($seconds, 3600);
    $mins  = intdiv($seconds % 3600, 60);
    if ($hours > 0 && $mins > 0) return "{$hours}j {$mins}m";
    if ($hours > 0) return "{$hours}j";
    return "{$mins}m";
}

function formatDaysHours(int $seconds): string {
    if ($seconds <= 0) return 'baru saja';
    $days  = intdiv($seconds, 86400);
    $hours = intdiv($seconds % 86400, 3600);
    if ($days > 0 && $hours > 0) return "{$days} hari {$hours} jam";
    if ($days > 0) return "{$days} hari";
    return "{$hours} jam";
}

function sanitizeSpreadsheetText(string $value): string {
    if ($value !== '' && preg_match('/^[=+@\t\r]|^-.+/', $value)) {
        return "'" . $value;
    }
    return $value;
}

function buildQueryUrl(array $overrides = []): string {
    $params = array_merge($_GET, $overrides);
    foreach ($params as $k => $v) {
        if ($v === '' || $v === null) {
            unset($params[$k]);
        }
    }
    return '?' . http_build_query($params);
}

// =========================================================================
// GENERATOR FILE EXCEL (.XLSX) MURNI PHP (MENGGUNAKAN ZIPARCHIVE)
// =========================================================================
function xlsxColLetter(int $colIndex): string {
    $letter = '';
    while ($colIndex > 0) {
        $mod      = ($colIndex - 1) % 26;
        $letter   = chr(65 + $mod) . $letter;
        $colIndex = intdiv($colIndex - 1, 26);
    }
    return $letter;
}

function xlsxXmlEscape(string $str): string {
    $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $str);
    return htmlspecialchars($clean ?? '', ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function xlsxSanitizeSheetName(string $name, int $fallbackIndex): string {
    $clean = preg_replace('/[\\\\\/\?\*\[\]\:]/', ' ', $name);
    $clean = trim(preg_replace('/\s+/', ' ', $clean ?? ''));
    if ($clean === '') {
        $clean = 'Sheet' . $fallbackIndex;
    }
    return mb_substr($clean, 0, 31);
}

/**
 * Membangun dan mengirim file .xlsx multi-sheet langsung ke browser.
 */
function outputXlsxDownload(string $filename, array $sheets): void {
    if (!class_exists('ZipArchive')) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo "Ekstensi PHP ZipArchive belum aktif. Di Laragon, aktifkan lewat: Menu > PHP > Extensions > zip, lalu reload Apache.";
        exit;
    }

    $tmpFile = tempnam(sys_get_temp_dir(), 'pwr_xlsx_');
    $zip     = new ZipArchive();
    if ($zip->open($tmpFile, ZipArchive::OVERWRITE) !== true) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo "Gagal membuat file sementara untuk ekspor .xlsx.";
        exit;
    }

    $nsMain   = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $nsRelDoc = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $nsRelPkg = 'http://schemas.openxmlformats.org/package/2006/relationships';

    $sheetOverrides = '';
    $workbookSheets = '';
    $workbookRels   = '';

    foreach ($sheets as $idx => $sheet) {
        $sheetNum  = $idx + 1;
        $sheetName = xlsxSanitizeSheetName($sheet['name'] ?? "Sheet{$sheetNum}", $sheetNum);
        $headers   = $sheet['headers'] ?? [];
        $rows      = $sheet['rows'] ?? [];
        $colCount  = count($headers);

        $sheetOverrides .= '<Override PartName="/xl/worksheets/sheet' . $sheetNum . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $workbookSheets .= '<sheet name="' . xlsxXmlEscape($sheetName) . '" sheetId="' . $sheetNum . '" r:id="rId' . $sheetNum . '"/>';
        $workbookRels   .= '<Relationship Id="rId' . $sheetNum . '" Type="' . $nsRelDoc . '/worksheet" Target="worksheets/sheet' . $sheetNum . '.xml"/>';

        $colWidths = [];
        for ($c = 0; $c < $colCount; $c++) {
            $colWidths[$c] = max(12, mb_strlen((string)$headers[$c]) + 4);
        }

        $sheetRowsXml = '<row r="1" ht="22" customHeight="1">';
        foreach ($headers as $c => $hVal) {
            $ref = xlsxColLetter($c + 1) . '1';
            $sheetRowsXml .= '<c r="' . $ref . '" s="1" t="inlineStr"><is><t xml:space="preserve">'
                . xlsxXmlEscape((string)$hVal) . '</t></is></c>';
        }
        $sheetRowsXml .= '</row>';

        $rowNum = 2;
        foreach ($rows as $row) {
            $sheetRowsXml .= '<row r="' . $rowNum . '">';
            foreach ($row as $c => $val) {
                $ref = xlsxColLetter($c + 1) . $rowNum;
                if (is_int($val)) {
                    $len = strlen((string)$val) + 3;
                    if (!isset($colWidths[$c]) || $len > $colWidths[$c]) {
                        $colWidths[$c] = min(55, $len);
                    }
                    $sheetRowsXml .= '<c r="' . $ref . '" s="3"><v>' . $val . '</v></c>';
                } elseif (is_float($val)) {
                    $formatted = number_format($val, 2, '.', '');
                    $len       = strlen($formatted) + 3;
                    if (!isset($colWidths[$c]) || $len > $colWidths[$c]) {
                        $colWidths[$c] = min(55, $len);
                    }
                    $sheetRowsXml .= '<c r="' . $ref . '" s="2"><v>' . $formatted . '</v></c>';
                } else {
                    $text = sanitizeSpreadsheetText((string)$val);
                    $len  = min(55, mb_strlen($text) + 3);
                    if (!isset($colWidths[$c]) || $len > $colWidths[$c]) {
                        $colWidths[$c] = $len;
                    }
                    $sheetRowsXml .= '<c r="' . $ref . '" s="0" t="inlineStr"><is><t xml:space="preserve">'
                        . xlsxXmlEscape($text) . '</t></is></c>';
                }
            }
            $sheetRowsXml .= '</row>';
            $rowNum++;
        }

        $colsXml = '';
        if ($colCount > 0) {
            $colsXml = '<cols>';
            foreach ($colWidths as $c => $w) {
                $colIdx  = $c + 1;
                $colsXml .= '<col min="' . $colIdx . '" max="' . $colIdx . '" width="' . min(55, max(10, $w)) . '" customWidth="1"/>';
            }
            $colsXml .= '</cols>';
        }

        $lastRow    = max(1, $rowNum - 1);
        $autoFilter = $colCount > 0
            ? '<autoFilter ref="A1:' . xlsxColLetter($colCount) . $lastRow . '"/>'
            : '';

        $worksheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="' . $nsMain . '">'
            . '<sheetViews><sheetView workbookViewId="0">'
            . '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
            . '</sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="18"/>'
            . $colsXml
            . '<sheetData>' . $sheetRowsXml . '</sheetData>'
            . $autoFilter
            . '</worksheet>';

        $zip->addFromString("xl/worksheets/sheet{$sheetNum}.xml", $worksheetXml);
    }

    $styleRelId    = count($sheets) + 1;
    $workbookRels .= '<Relationship Id="rId' . $styleRelId . '" Type="' . $nsRelDoc . '/styles" Target="styles.xml"/>';

    $contentTypesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . $sheetOverrides
        . '</Types>';

    $rootRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="' . $nsRelPkg . '">'
        . '<Relationship Id="rId1" Type="' . $nsRelDoc . '/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';

    $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="' . $nsMain . '" xmlns:r="' . $nsRelDoc . '">'
        . '<sheets>' . $workbookSheets . '</sheets>'
        . '</workbook>';

    $workbookRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="' . $nsRelPkg . '">'
        . $workbookRels
        . '</Relationships>';

    $stylesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="' . $nsMain . '">'
        . '<fonts count="2">'
        . '<font><sz val="11"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
        . '</fonts>'
        . '<fills count="3">'
        . '<fill><patternFill patternType="none"/></fill>'
        . '<fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FF1E293B"/><bgColor indexed="64"/></patternFill></fill>'
        . '</fills>'
        . '<borders count="2">'
        . '<border><left/><right/><top/><bottom/><diagonal/></border>'
        . '<border>'
        . '<left style="thin"><color rgb="FFCBD5E1"/></left>'
        . '<right style="thin"><color rgb="FFCBD5E1"/></right>'
        . '<top style="thin"><color rgb="FFCBD5E1"/></top>'
        . '<bottom style="thin"><color rgb="FFCBD5E1"/></bottom>'
        . '<diagonal/>'
        . '</border>'
        . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="4">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="top"/></xf>'
        . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
        . '<xf numFmtId="2" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment vertical="top"/></xf>'
        . '<xf numFmtId="1" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment vertical="top"/></xf>'
        . '</cellXfs>'
        . '</styleSheet>';

    $zip->addFromString('[Content_Types].xml', $contentTypesXml);
    $zip->addFromString('_rels/.rels', $rootRelsXml);
    $zip->addFromString('xl/workbook.xml', $workbookXml);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRelsXml);
    $zip->addFromString('xl/styles.xml', $stylesXml);
    $zip->close();

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($tmpFile));
    header('Cache-Control: max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');

    readfile($tmpFile);
    @unlink($tmpFile);
    exit;
}

/**
 * Memindai N file log terakhir untuk mengetahui kapan terakhir setiap PC melapor.
 */
function scanRecentHostLastSeen(string $logDir, array $availableDates, int $limitFiles = 30): array {
    $knownHosts = [];
    $scanDates  = array_slice($availableDates, 0, $limitFiles);

    foreach ($scanDates as $d) {
        $file = $logDir . '/log_' . basename($d) . '.jsonl';
        if (!is_file($file)) continue;

        $fp = fopen($file, 'r');
        if (!$fp) continue;

        while (($line = fgets($fp)) !== false) {
            $line = trim($line);
            if ($line === '') continue;

            $row = json_decode($line, true);
            if (!$row || empty($row['hostname'])) continue;

            $host = $row['hostname'];
            $ip   = $row['client_ip'] ?? '-';
            $recv = $row['received_at'] ?? ($d . ' 00:00:00');
            $ts   = strtotime($recv);
            if ($ts === false) {
                $ts = strtotime($d . ' 23:59:59') ?: 0;
            }

            if (!isset($knownHosts[$host]) || $ts > $knownHosts[$host]['last_report_ts']) {
                $knownHosts[$host] = [
                    'hostname'       => $host,
                    'client_ip'      => $ip,
                    'last_report'    => $recv,
                    'last_report_ts' => $ts,
                    'last_log_date'  => $d,
                ];
            }
        }
        fclose($fp);
    }

    ksort($knownHosts);
    return $knownHosts;
}

/**
 * Memuat seluruh event dari daftar file .jsonl dengan opsi batas waktu & deduplikasi.
 */
function loadEventsFromFiles(array $files, ?int $startTs = null, ?int $endTs = null, bool $includeDuplicates = false): array {
    $events = [];
    $seen   = [];

    foreach ($files as $file) {
        if (!is_file($file)) continue;

        $fp = fopen($file, 'r');
        if (!$fp) continue;

        while (($line = fgets($fp)) !== false) {
            $line = trim($line);
            if ($line === '') continue;

            $row = json_decode($line, true);
            if (!$row || empty($row['hostname'])) continue;

            $host = $row['hostname'];
            $ip   = $row['client_ip'] ?? '-';

            foreach (($row['events'] ?? []) as $ev) {
                $time = $ev['time'] ?? '';
                if ($startTs !== null || $endTs !== null) {
                    $ts = strtotime($time);
                    if ($ts === false) continue;
                    if ($startTs !== null && $ts < $startTs) continue;
                    if ($endTs !== null && $ts > $endTs) continue;
                }

                $id = (int)($ev['event_id'] ?? 0);
                if (!$includeDuplicates) {
                    $key = $host . '|' . $time . '|' . $id;
                    if (isset($seen[$key])) continue;
                    $seen[$key] = true;
                }

                $events[] = [
                    'hostname' => $host,
                    'ip'       => $ip,
                    'time'     => $time,
                    'event_id' => $id,
                    'provider' => $ev['provider'] ?? '-',
                    'message'  => $ev['message'] ?? '',
                    'meta'     => mapEvent($id),
                ];
            }
        }
        fclose($fp);
    }

    return $events;
}

/**
 * Memproses satu file log harian dan menghitung durasi nyala/sleep/mati + segmen 24 jam per PC.
 */
function processSingleDay(string $date, string $logDir, bool $showAll24h = false): array {
    $targetFile = $logDir . '/log_' . basename($date) . '.jsonl';
    $dayStart   = strtotime($date . ' 00:00:00');
    $dayEnd     = $dayStart + 86400;
    $today      = date('Y-m-d');

    if ($date === $today) {
        $windowEnd = min($dayEnd, time());
    } elseif ($date > $today) {
        $windowEnd = $dayStart;
    } else {
        $windowEnd = $dayEnd;
    }

    $elapsedSec = max(0, $windowEnd - $dayStart);

    if (!is_file($targetFile)) {
        return [
            'has_file'    => false,
            'date'        => $date,
            'day_start'   => $dayStart,
            'window_end'  => $windowEnd,
            'elapsed_sec' => $elapsedSec,
            'pc_data'     => [],
            'events'      => [],
        ];
    }

    $uniqueEvents = [];
    $allEventsRaw = [];
    $pcData       = [];

    $lines = file($targetFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $row = json_decode($line, true);
        if (!$row || empty($row['hostname'])) continue;

        $host = $row['hostname'];
        $ip   = $row['client_ip'] ?? '-';
        $recv = $row['received_at'] ?? '-';

        if (!isset($pcData[$host])) {
            $pcData[$host] = [
                'hostname'    => $host,
                'client_ip'   => $ip,
                'last_report' => $recv,
                'first_time'  => null,
                'last_time'   => null,
                'last_status' => '-',
                'last_meta'   => null,
                'crash_count' => 0,
                'event_count' => 0,
                'on_sec'      => 0,
                'sleep_sec'   => 0,
                'off_sec'     => 0,
                'segments'    => [],
            ];
        } elseif ($recv > $pcData[$host]['last_report']) {
            $pcData[$host]['last_report'] = $recv;
            $pcData[$host]['client_ip']   = $ip;
        }

        foreach (($row['events'] ?? []) as $ev) {
            $time = $ev['time'] ?? '';
            $id   = (int)($ev['event_id'] ?? 0);
            $meta = mapEvent($id);
            $key  = $host . '|' . $time . '|' . $id;

            if (!isset($allEventsRaw[$key])) {
                $ts = strtotime($time);
                if ($ts !== false) {
                    $allEventsRaw[$key] = [
                        'hostname' => $host,
                        'ts'       => $ts,
                        'time'     => $time,
                        'event_id' => $id,
                        'cat'      => $meta['cat'],
                    ];
                }
            }

            if (!$showAll24h && strpos($time, $date) !== 0) {
                continue;
            }

            if (isset($uniqueEvents[$key])) continue;

            $uniqueEvents[$key] = [
                'hostname' => $host,
                'ip'       => $ip,
                'time'     => $time,
                'event_id' => $id,
                'provider' => $ev['provider'] ?? '-',
                'message'  => $ev['message'] ?? '',
                'meta'     => $meta,
            ];
        }
    }

    foreach ($uniqueEvents as $ev) {
        $h = $ev['hostname'];
        $pcData[$h]['event_count']++;
        if ($ev['meta']['cat'] === 'crash') {
            $pcData[$h]['crash_count']++;
        }
        if ($pcData[$h]['first_time'] === null || $ev['time'] < $pcData[$h]['first_time']) {
            $pcData[$h]['first_time'] = $ev['time'];
        }
        if ($pcData[$h]['last_time'] === null || $ev['time'] > $pcData[$h]['last_time']) {
            $pcData[$h]['last_time']   = $ev['time'];
            $pcData[$h]['last_status'] = $ev['meta']['label'];
            $pcData[$h]['last_meta']   = $ev['meta'];
        }
    }

    $eventsByHost = [];
    foreach ($allEventsRaw as $ev) {
        $eventsByHost[$ev['hostname']][] = $ev;
    }
    foreach ($eventsByHost as &$list) {
        usort($list, fn($a, $b) => $a['ts'] <=> $b['ts']);
    }
    unset($list);

    foreach ($pcData as $host => &$pc) {
        $hostEvents  = $eventsByHost[$host] ?? [];
        $priorState  = null;
        $inDayEvents = [];

        foreach ($hostEvents as $ev) {
            $state = mapCategoryToState($ev['cat']);
            if ($state === null) continue;

            if ($ev['ts'] < $dayStart) {
                $priorState = $state;
            } elseif ($ev['ts'] <= $windowEnd) {
                $inDayEvents[] = [
                    'ts'    => $ev['ts'],
                    'state' => $state,
                    'cat'   => $ev['cat'],
                ];
            }
        }

        if ($priorState !== null) {
            $currentState = $priorState;
        } elseif (!empty($inDayEvents)) {
            $firstCat = $inDayEvents[0]['cat'];
            if ($firstCat === 'startup') {
                $currentState = 'off';
            } elseif ($firstCat === 'wake') {
                $currentState = 'sleep';
            } else {
                $currentState = 'on';
            }
        } else {
            $currentState = (strpos($pc['last_report'], $date) === 0) ? 'on' : 'off';
        }

        $totals   = ['on' => 0, 'sleep' => 0, 'off' => 0];
        $segments = [];
        $cursor   = $dayStart;

        $pushSegment = function (string $state, int $start, int $end) use (&$totals, &$segments, $dayStart) {
            if ($end <= $start) return;
            $dur = $end - $start;
            $totals[$state] += $dur;

            $lastIdx = count($segments) - 1;
            if ($lastIdx >= 0 && $segments[$lastIdx]['state'] === $state && $segments[$lastIdx]['end'] === $start) {
                $segments[$lastIdx]['end'] = $end;
                $segments[$lastIdx]['dur'] += $dur;
                $segments[$lastIdx]['width_pct'] = ($segments[$lastIdx]['dur'] / 86400) * 100;
            } else {
                $segments[] = [
                    'state'     => $state,
                    'start'     => $start,
                    'end'       => $end,
                    'dur'       => $dur,
                    'left_pct'  => (($start - $dayStart) / 86400) * 100,
                    'width_pct' => ($dur / 86400) * 100,
                ];
            }
        };

        foreach ($inDayEvents as $ev) {
            $pushSegment($currentState, $cursor, $ev['ts']);
            $cursor       = $ev['ts'];
            $currentState = $ev['state'];
        }
        $pushSegment($currentState, $cursor, $windowEnd);

        $pc['on_sec']    = $totals['on'];
        $pc['sleep_sec'] = $totals['sleep'];
        $pc['off_sec']   = $totals['off'];
        $pc['segments']  = $segments;
    }
    unset($pc);

    return [
        'has_file'    => true,
        'date'        => $date,
        'day_start'   => $dayStart,
        'window_end'  => $windowEnd,
        'elapsed_sec' => $elapsedSec,
        'pc_data'     => $pcData,
        'events'      => $uniqueEvents,
    ];
}

// =========================================================================
// TENTUKAN RENTANG TANGGAL BERDASARKAN MODE
// =========================================================================
$rangeDates = [];
$todayDate  = date('Y-m-d');

if ($mode === 'daily') {
    $rangeDates  = [$selectedDate];
    $periodLabel = "Harian ({$selectedDate})";
    $exportSlug  = "harian_{$selectedDate}";
} elseif ($mode === 'weekly') {
    $endDt   = new DateTimeImmutable($selectedDate);
    $startDt = $endDt->modify('-6 days');
    for ($cur = $startDt; $cur <= $endDt; $cur = $cur->modify('+1 day')) {
        $rangeDates[] = $cur->format('Y-m-d');
    }
    $periodLabel = 'Mingguan (' . $startDt->format('Y-m-d') . ' s/d ' . $endDt->format('Y-m-d') . ')';
    $exportSlug  = 'mingguan_' . $startDt->format('Ymd') . '_' . $endDt->format('Ymd');
} else {
    $startDt = new DateTimeImmutable($selectedMonth . '-01');
    $endDt   = $startDt->modify('last day of this month');
    if ($endDt->format('Y-m-d') > $todayDate && $startDt->format('Y-m-d') <= $todayDate) {
        $endDt = new DateTimeImmutable($todayDate);
    }
    for ($cur = $startDt; $cur <= $endDt; $cur = $cur->modify('+1 day')) {
        $rangeDates[] = $cur->format('Y-m-d');
    }
    $periodLabel = "Bulanan ({$selectedMonth})";
    $exportSlug  = "bulanan_{$selectedMonth}";
}

// Pindai status lapor terakhir seluruh PC dari N file log terakhir
$knownHostsLastSeen = scanRecentHostLastSeen($logDir, $availableDates, $alertDefaults['lookback_log_files']);

// =========================================================================
// AGREGASI DATA SELURUH RENTANG TANGGAL
// =========================================================================
$dailyResults    = [];
$allUniqueEvents = [];
$hostsInPeriod   = [];
$hostsList       = [];
$daysWithFiles   = 0;
$totalWindowSec  = 0;

foreach (array_keys($knownHostsLastSeen) as $kh) {
    $hostsList[$kh] = true;
}

foreach ($rangeDates as $d) {
    $res = processSingleDay($d, $logDir, $showAll24h);
    $dailyResults[$d] = $res;

    if ($res['has_file']) {
        $daysWithFiles++;
        $totalWindowSec += $res['elapsed_sec'];
        foreach ($res['pc_data'] as $h => $_) {
            $hostsInPeriod[$h] = true;
            $hostsList[$h]     = true;
        }
        foreach ($res['events'] as $key => $ev) {
            if (!isset($allUniqueEvents[$key])) {
                $allUniqueEvents[$key] = $ev;
            }
        }
    }
}

ksort($hostsInPeriod);
ksort($hostsList);

// Ringkasan akumulasi per PC untuk periode terpilih + pelacakan durasi nyala berturut-turut
$pcSummary       = [];
$activeOnStreaks = [];

foreach (array_keys($hostsInPeriod) as $host) {
    $pcSummary[$host] = [
        'hostname'           => $host,
        'client_ip'          => '-',
        'last_report'        => '',
        'first_time'         => null,
        'last_time'          => null,
        'last_status'        => '-',
        'last_meta'          => null,
        'crash_count'        => 0,
        'event_count'        => 0,
        'days_reported'      => 0,
        'on_sec'             => 0,
        'sleep_sec'          => 0,
        'off_sec'            => 0,
        'max_on_streak_sec'  => 0,
        'max_on_streak_from' => null,
        'max_on_streak_to'   => null,
        'segments'           => [],
        'alerts'             => [],
    ];
    $activeOnStreaks[$host] = null;
}

foreach ($dailyResults as $d => $res) {
    if (!$res['has_file']) {
        foreach ($activeOnStreaks as $h => $_) {
            $activeOnStreaks[$h] = null;
        }
        continue;
    }

    foreach ($pcSummary as $host => &$pc) {
        if (isset($res['pc_data'][$host])) {
            $dayPc = $res['pc_data'][$host];
            $pc['days_reported']++;
            $pc['on_sec']      += $dayPc['on_sec'];
            $pc['sleep_sec']   += $dayPc['sleep_sec'];
            $pc['off_sec']     += $dayPc['off_sec'];
            $pc['crash_count'] += $dayPc['crash_count'];
            $pc['event_count'] += $dayPc['event_count'];

            if ($dayPc['last_report'] > $pc['last_report']) {
                $pc['last_report'] = $dayPc['last_report'];
                $pc['client_ip']   = $dayPc['client_ip'];
            }
            if ($dayPc['first_time'] !== null && ($pc['first_time'] === null || $dayPc['first_time'] < $pc['first_time'])) {
                $pc['first_time'] = $dayPc['first_time'];
            }
            if ($dayPc['last_time'] !== null && ($pc['last_time'] === null || $dayPc['last_time'] > $pc['last_time'])) {
                $pc['last_time']   = $dayPc['last_time'];
                $pc['last_status'] = $dayPc['last_status'];
                $pc['last_meta']   = $dayPc['last_meta'];
            }
            if ($mode === 'daily') {
                $pc['segments'] = $dayPc['segments'];
            }

            foreach ($dayPc['segments'] as $seg) {
                if ($seg['state'] === 'on') {
                    if ($activeOnStreaks[$host] !== null && $activeOnStreaks[$host]['end'] === $seg['start']) {
                        $activeOnStreaks[$host]['end'] = $seg['end'];
                        $activeOnStreaks[$host]['dur'] += $seg['dur'];
                    } else {
                        $activeOnStreaks[$host] = [
                            'start' => $seg['start'],
                            'end'   => $seg['end'],
                            'dur'   => $seg['dur'],
                        ];
                    }

                    if ($activeOnStreaks[$host]['dur'] > $pc['max_on_streak_sec']) {
                        $pc['max_on_streak_sec']  = $activeOnStreaks[$host]['dur'];
                        $pc['max_on_streak_from'] = $activeOnStreaks[$host]['start'];
                        $pc['max_on_streak_to']   = $activeOnStreaks[$host]['end'];
                    }
                } else {
                    $activeOnStreaks[$host] = null;
                }
            }
        } else {
            $pc['off_sec'] += $res['elapsed_sec'];
            $activeOnStreaks[$host] = null;
        }
    }
    unset($pc);
}

// =========================================================================
// EVALUASI INDIKATOR PERINGATAN (ALERTS)
// =========================================================================
$nowTs             = time();
$maxOnThresholdSec = $maxOnHours * 3600;
$staleThresholdSec = $staleReportDays * 86400;
$alertsList        = [];

foreach ($pcSummary as $host => &$pc) {
    if ($pc['max_on_streak_sec'] >= $maxOnThresholdSec) {
        $isCritical = $pc['max_on_streak_sec'] >= (int)round($maxOnThresholdSec * 1.5);
        $rangeText  = ($pc['max_on_streak_from'] && $pc['max_on_streak_to'])
            ? date('d/m H:i', $pc['max_on_streak_from']) . ' – ' . date('d/m H:i', $pc['max_on_streak_to'])
            : '';

        $alertItem = [
            'hostname'   => $host,
            'client_ip'  => $pc['client_ip'],
            'type'       => 'long_uptime',
            'type_label' => 'Nyala Terlalu Lama',
            'severity'   => $isCritical ? 'danger' : 'warning',
            'short'      => 'Nyala ' . formatDuration($pc['max_on_streak_sec']),
            'detail'     => 'Menyala berturut-turut selama ' . formatDuration($pc['max_on_streak_sec'])
                . ($rangeText !== '' ? " ({$rangeText})" : '')
                . " — melebihi batas {$maxOnHours} jam.",
        ];
        $pc['alerts'][] = $alertItem;
        if ($selectedHost === '' || $selectedHost === $host) {
            $alertsList[] = $alertItem;
        }
    }

    if ($pc['crash_count'] >= $minCrashCount) {
        $alertItem = [
            'hostname'   => $host,
            'client_ip'  => $pc['client_ip'],
            'type'       => 'frequent_crash',
            'type_label' => 'Sering Crash',
            'severity'   => 'danger',
            'short'      => $pc['crash_count'] . 'x Crash',
            'detail'     => "Mengalami {$pc['crash_count']}x mati mendadak / Kernel-Power crash pada periode {$periodLabel} (batas: {$minCrashCount}x).",
        ];
        $pc['alerts'][] = $alertItem;
        if ($selectedHost === '' || $selectedHost === $host) {
            $alertsList[] = $alertItem;
        }
    }
}
unset($pc);

foreach ($knownHostsLastSeen as $host => $info) {
    $elapsedSinceReport = max(0, $nowTs - $info['last_report_ts']);
    if ($elapsedSinceReport >= $staleThresholdSec) {
        $isCritical = $elapsedSinceReport >= ($staleThresholdSec * 2);
        $alertItem  = [
            'hostname'   => $host,
            'client_ip'  => $info['client_ip'],
            'type'       => 'stale_report',
            'type_label' => 'Belum Melapor',
            'severity'   => $isCritical ? 'danger' : 'stale',
            'short'      => 'Pasif ' . formatDaysHours($elapsedSinceReport),
            'detail'     => 'Terakhir mengirim log ' . formatDaysHours($elapsedSinceReport)
                . " lalu ({$info['last_report']}) — melebihi batas {$staleReportDays} hari.",
        ];

        if (isset($pcSummary[$host])) {
            $pcSummary[$host]['alerts'][] = $alertItem;
        }
        if ($selectedHost === '' || $selectedHost === $host) {
            $alertsList[] = $alertItem;
        }
    }
}

$severityRank = ['danger' => 1, 'warning' => 2, 'stale' => 3];
usort($alertsList, function ($a, $b) use ($severityRank) {
    $ra = $severityRank[$a['severity']] ?? 9;
    $rb = $severityRank[$b['severity']] ?? 9;
    if ($ra !== $rb) return $ra <=> $rb;
    return strcmp($a['hostname'], $b['hostname']);
});

$alertCountsByType = [
    'long_uptime'    => 0,
    'frequent_crash' => 0,
    'stale_report'   => 0,
];
foreach ($alertsList as $al) {
    if (isset($alertCountsByType[$al['type']])) {
        $alertCountsByType[$al['type']]++;
    }
}

$filteredPcSummary = array_filter($pcSummary, function ($pc) use ($selectedHost) {
    return $selectedHost === '' || $pc['hostname'] === $selectedHost;
});

// =========================================================================
// SUMBER DATA DETAIL LOG EVENT (DEFAULT: SEMUA LOG DARI SELURUH FILE)
// =========================================================================
$evRangeLabels = [
    'all'    => 'Semua Log (Seluruh File)',
    'period' => 'Sesuai Periode Rekap',
    '12h'    => '12 Jam Terakhir',
    '1d'     => '1 Hari (24 Jam)',
    '1w'     => '1 Minggu (7 Hari)',
    '1m'     => '1 Bulan (30 Hari)',
];

if ($evRange === 'all') {
    $detailSourceEvents = loadEventsFromFiles($allLogFiles, null, null, $showRawDup);
    $evRangeWindowNote  = 'Seluruh file log (' . count($allLogFiles) . ' file'
        . ($showRawDup ? ', termasuk duplikat mentah' : ', deduplikasi otomatis') . ')';
    $eventExportSlug    = 'semua_log';
} elseif ($evRange === 'period') {
    if (!$showRawDup) {
        $detailSourceEvents = array_values($allUniqueEvents);
    } else {
        $periodFiles = array_map(fn($d) => $logDir . '/log_' . basename($d) . '.jsonl', $rangeDates);
        if ($mode === 'daily' && !$showAll24h) {
            $pStart = strtotime($selectedDate . ' 00:00:00');
            $pEnd   = strtotime($selectedDate . ' 23:59:59');
        } else {
            $pStart = strtotime($rangeDates[0] . ' 00:00:00');
            $pEnd   = strtotime($rangeDates[count($rangeDates) - 1] . ' 23:59:59');
        }
        $detailSourceEvents = loadEventsFromFiles($periodFiles, $pStart, $pEnd, true);
    }
    $evRangeWindowNote = $periodLabel . ($showRawDup ? ' (termasuk duplikat mentah)' : '');
    $eventExportSlug   = $exportSlug;
} else {
    if ($mode === 'monthly') {
        $refIsToday = ($selectedMonth === date('Y-m'));
        $lastDayStr = (new DateTimeImmutable($selectedMonth . '-01'))
            ->modify('last day of this month')
            ->format('Y-m-d');
        $evEndTs = $refIsToday ? $nowTs : strtotime($lastDayStr . ' 23:59:59');
    } else {
        $refIsToday = ($selectedDate === $todayDate);
        $evEndTs    = $refIsToday ? $nowTs : strtotime($selectedDate . ' 23:59:59');
    }

    if ($evRange === '12h') {
        $evStartTs = $evEndTs - (12 * 3600) + ($refIsToday ? 0 : 1);
    } elseif ($evRange === '1d') {
        $evStartTs = $refIsToday
            ? ($evEndTs - 86400)
            : strtotime(date('Y-m-d', $evEndTs) . ' 00:00:00');
    } elseif ($evRange === '1w') {
        $evStartTs = $refIsToday
            ? ($evEndTs - (7 * 86400))
            : strtotime(date('Y-m-d', $evEndTs) . ' -6 days 00:00:00');
    } else { // 1m
        $evStartTs = $refIsToday
            ? ($evEndTs - (30 * 86400))
            : strtotime(date('Y-m-d', $evEndTs) . ' -29 days 00:00:00');
    }

    $windowFiles = [];
    $wStartDt    = new DateTimeImmutable(date('Y-m-d', $evStartTs));
    $wEndDt      = new DateTimeImmutable(date('Y-m-d', min($nowTs, $evEndTs + 86400)));
    for ($cur = $wStartDt; $cur <= $wEndDt; $cur = $cur->modify('+1 day')) {
        $windowFiles[] = $logDir . '/log_' . $cur->format('Y-m-d') . '.jsonl';
    }

    $detailSourceEvents = loadEventsFromFiles($windowFiles, $evStartTs, $evEndTs, $showRawDup);
    $evRangeWindowNote  = $evRangeLabels[$evRange]
        . ' (' . date('Y-m-d H:i', $evStartTs) . ' s/d ' . date('Y-m-d H:i', $evEndTs) . ')'
        . ($showRawDup ? ' — termasuk duplikat mentah' : '');
    $eventExportSlug    = $evRange . '_' . date('Ymd', $evStartTs) . '_' . date('Ymd', $evEndTs);
}

$filteredEvents = array_values(array_filter($detailSourceEvents, function ($ev) use ($selectedHost, $selectedCat) {
    if ($selectedHost !== '' && $ev['hostname'] !== $selectedHost) return false;
    if ($selectedCat !== '' && $ev['meta']['cat'] !== $selectedCat) return false;
    return true;
}));

usort($filteredEvents, fn($a, $b) => strcmp($b['time'], $a['time']));

// =========================================================================
// EKSPOR EXCEL (.XLSX) SEBELUM OUTPUT HTML
// =========================================================================
if ($exportType === 'summary' || $exportType === 'events') {
    $hostSuffix = $selectedHost !== '' ? '_' . preg_replace('/[^a-zA-Z0-9_-]/', '', $selectedHost) : '';
    $slugToUse  = $exportType === 'events' ? $eventExportSlug : $exportSlug;
    $filename   = "powerlog_{$exportType}_{$slugToUse}{$hostSuffix}.xlsx";

    if ($exportType === 'summary') {
        $summaryRows = [];
        foreach ($filteredPcSummary as $pc) {
            $pcTotal    = $pc['on_sec'] + $pc['sleep_sec'] + $pc['off_sec'];
            $onPct      = $pcTotal > 0 ? round(($pc['on_sec'] / $pcTotal) * 100, 1) : 0.0;
            $avgOnHr    = $daysWithFiles > 0 ? round(($pc['on_sec'] / $daysWithFiles) / 3600, 2) : 0.0;
            $alertTexts = !empty($pc['alerts'])
                ? implode('; ', array_map(fn($a) => $a['type_label'] . ' (' . $a['short'] . ')', $pc['alerts']))
                : 'Normal';

            $summaryRows[] = [
                $periodLabel,
                $pc['hostname'],
                $pc['client_ip'],
                (int)$pc['days_reported'],
                (int)$daysWithFiles,
                (float)round($pc['on_sec'] / 3600, 2),
                formatDuration($pc['on_sec']),
                (float)round($pc['max_on_streak_sec'] / 3600, 2),
                (float)$avgOnHr,
                (float)round($pc['sleep_sec'] / 3600, 2),
                formatDuration($pc['sleep_sec']),
                (float)round($pc['off_sec'] / 3600, 2),
                formatDuration($pc['off_sec']),
                (float)$onPct,
                (int)$pc['event_count'],
                (int)$pc['crash_count'],
                $pc['last_report'] ?: '-',
                $pc['last_time'] ?? '-',
                $pc['last_status'],
                $alertTexts,
            ];
        }

        $alertRows = [];
        $sevLabel  = ['danger' => 'Kritis', 'warning' => 'Peringatan', 'stale' => 'Pasif'];
        foreach ($alertsList as $al) {
            $alertRows[] = [
                $periodLabel,
                $al['hostname'],
                $al['client_ip'],
                $al['type_label'],
                $sevLabel[$al['severity']] ?? $al['severity'],
                $al['short'],
                $al['detail'],
            ];
        }

        $sheets = [
            [
                'name'    => 'Rekap Per PC',
                'headers' => [
                    'Periode',
                    'Hostname',
                    'IP Klien',
                    'Hari Melapor',
                    'Total Hari Log',
                    'Durasi Nyala (Jam)',
                    'Durasi Nyala',
                    'Nyala Terlama Berturut-turut (Jam)',
                    'Rata-rata Nyala/Hari (Jam)',
                    'Durasi Sleep (Jam)',
                    'Durasi Sleep',
                    'Durasi Mati (Jam)',
                    'Durasi Mati',
                    'Persentase Nyala (%)',
                    'Total Event',
                    'Jumlah Crash',
                    'Terakhir Push Log',
                    'Aktivitas Terakhir',
                    'Status Terakhir',
                    'Status Peringatan',
                ],
                'rows'    => $summaryRows,
            ],
            [
                'name'    => 'Daftar Peringatan',
                'headers' => [
                    'Periode',
                    'Hostname',
                    'IP Klien',
                    'Jenis Peringatan',
                    'Tingkat',
                    'Ringkasan',
                    'Detail',
                ],
                'rows'    => $alertRows,
            ],
        ];

        outputXlsxDownload($filename, $sheets);
    } else {
        $eventRows = [];
        foreach ($filteredEvents as $ev) {
            $eventRows[] = [
                $ev['time'],
                $ev['hostname'],
                $ev['ip'],
                (int)$ev['event_id'],
                $ev['meta']['cat'],
                $ev['meta']['label'],
                $ev['provider'],
                $ev['message'],
            ];
        }

        outputXlsxDownload($filename, [
            [
                'name'    => 'Detail Log Event',
                'headers' => [
                    'Waktu Event',
                    'Hostname',
                    'IP Klien',
                    'Event ID',
                    'Kategori',
                    'Status',
                    'Provider',
                    'Keterangan',
                ],
                'rows'    => $eventRows,
            ],
        ]);
    }
}

// =========================================================================
// SIAPKAN DATA DIAGRAM & KPI
// =========================================================================
$totalWindowHours = round($totalWindowSec / 3600, 2);

$powerDurations = [];
foreach ($filteredPcSummary as $host => $pc) {
    $powerDurations[$host] = [
        'hostname'  => $host,
        'on_sec'    => $pc['on_sec'],
        'sleep_sec' => $pc['sleep_sec'],
        'off_sec'   => $pc['off_sec'],
        'on_hrs'    => round($pc['on_sec'] / 3600, 2),
        'sleep_hrs' => round($pc['sleep_sec'] / 3600, 2),
        'off_hrs'   => round($pc['off_sec'] / 3600, 2),
        'segments'  => $pc['segments'],
    ];
}

$dailyTrendPayload = [];
if ($mode !== 'daily' && !empty($filteredPcSummary)) {
    $hostCountForTrend = count($filteredPcSummary);
    foreach ($dailyResults as $d => $res) {
        if (!$res['has_file']) {
            $dailyTrendPayload[] = [
                'date'      => date('d/m', strtotime($d)),
                'full_date' => $d,
                'on_hrs'    => 0,
                'sleep_hrs' => 0,
                'off_hrs'   => 0,
                'on_sec'    => 0,
                'sleep_sec' => 0,
                'off_sec'   => 0,
                'no_data'   => true,
            ];
            continue;
        }

        $sumOn = 0;
        $sumSleep = 0;
        $sumOff = 0;

        foreach (array_keys($filteredPcSummary) as $h) {
            if (isset($res['pc_data'][$h])) {
                $sumOn    += $res['pc_data'][$h]['on_sec'];
                $sumSleep += $res['pc_data'][$h]['sleep_sec'];
                $sumOff   += $res['pc_data'][$h]['off_sec'];
            } else {
                $sumOff += $res['elapsed_sec'];
            }
        }

        $avgOnSec    = (int)round($sumOn / $hostCountForTrend);
        $avgSleepSec = (int)round($sumSleep / $hostCountForTrend);
        $avgOffSec   = (int)round($sumOff / $hostCountForTrend);

        $dailyTrendPayload[] = [
            'date'      => date('d/m', strtotime($d)),
            'full_date' => $d,
            'on_hrs'    => round($avgOnSec / 3600, 2),
            'sleep_hrs' => round($avgSleepSec / 3600, 2),
            'off_hrs'   => round($avgOffSec / 3600, 2),
            'on_sec'    => $avgOnSec,
            'sleep_sec' => $avgSleepSec,
            'off_sec'   => $avgOffSec,
            'no_data'   => false,
        ];
    }
}

$chartPayload = array_values(array_map(fn($d) => [
    'hostname'  => $d['hostname'],
    'on_hrs'    => $d['on_hrs'],
    'sleep_hrs' => $d['sleep_hrs'],
    'off_hrs'   => $d['off_hrs'],
    'on_sec'    => $d['on_sec'],
    'sleep_sec' => $d['sleep_sec'],
    'off_sec'   => $d['off_sec'],
], $powerDurations));

$totalPC       = count($filteredPcSummary);
$totalOnAllSec = array_sum(array_column($filteredPcSummary, 'on_sec'));
$avgOnPerPcSec = $totalPC > 0 ? (int)round($totalOnAllSec / $totalPC) : 0;
$totalEvents   = count($filteredEvents);
$totalCrash    = array_sum(array_column($filteredPcSummary, 'crash_count'));
$totalAlerts   = count($alertsList);

$stateLabels = [
    'on'    => 'Nyala',
    'sleep' => 'Sleep / Standby',
    'off'   => 'Mati',
];

// Tampilkan SEMUA baris event tanpa batasan
$displayEvents  = $filteredEvents;
$dailyWindowEnd = ($mode === 'daily' && isset($dailyResults[$selectedDate]))
    ? $dailyResults[$selectedDate]['window_end']
    : time();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard Power Log Monitoring</title>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #f1f5f9; color: #0f172a; margin: 0; padding: 24px; }
        .container { max-width: 1280px; margin: 0 auto; }
        .top-bar { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 12px; margin-bottom: 18px; }
        h1 { margin: 0 0 6px; font-size: 24px; }
        .subtitle { color: #475569; margin: 0; font-size: 14px; }
        .export-actions { display: flex; flex-wrap: wrap; gap: 8px; }
        .btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border-radius: 6px; font-size: 13px; font-weight: 600; text-decoration: none; cursor: pointer; border: none; transition: background 0.15s; }
        .btn-primary { background: #2563eb; color: #fff; }
        .btn-primary:hover { background: #1d4ed8; }
        .btn-green { background: #16a34a; color: #fff; }
        .btn-green:hover { background: #15803d; }
        .btn-outline { background: #fff; color: #334155; border: 1px solid #cbd5e1; }
        .btn-outline:hover { background: #f8fafc; }
        .card { background: #fff; border-radius: 10px; padding: 18px; box-shadow: 0 1px 3px rgba(0,0,0,0.08); margin-bottom: 20px; }
        .card-header { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; }
        .card-header h2 { margin: 0; font-size: 17px; }
        .card-note { font-size: 12px; color: #64748b; }
        .detail-controls { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
        .inline-range-form { display: inline-flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 0; }
        .inline-range-form select { padding: 7px 10px; font-size: 13px; }
        .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(195px, 1fr)); gap: 14px; margin-bottom: 20px; }
        .kpi { background: #fff; border-radius: 10px; padding: 16px 18px; box-shadow: 0 1px 3px rgba(0,0,0,0.08); border-left: 4px solid #3b82f6; }
        .kpi.green { border-left-color: #16a34a; }
        .kpi.red { border-left-color: #dc2626; }
        .kpi.amber { border-left-color: #f59e0b; }
        .kpi.slate { border-left-color: #64748b; }
        .kpi-label { font-size: 12px; text-transform: uppercase; color: #64748b; font-weight: 600; }
        .kpi-val { font-size: 26px; font-weight: 700; margin-top: 4px; }
        .kpi-sub { font-size: 12px; color: #64748b; margin-top: 4px; }
        .filters { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; }
        .filter-group { display: flex; flex-direction: column; gap: 4px; }
        label { font-size: 12px; font-weight: 600; color: #475569; }
        select, input[type="date"], input[type="month"], input[type="number"] { padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px; background: #fff; }
        input[type="number"] { width: 84px; }
        details.threshold-box { margin-top: 12px; padding-top: 12px; border-top: 1px dashed #e2e8f0; }
        details.threshold-box summary { cursor: pointer; font-size: 13px; font-weight: 600; color: #475569; user-select: none; }
        .threshold-grid { display: flex; flex-wrap: wrap; gap: 16px; margin-top: 10px; align-items: end; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        th, td { text-align: left; padding: 10px 12px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
        th { background: #f8fafc; color: #334155; font-weight: 600; position: sticky; top: 0; white-space: nowrap; }
        tr:hover { background: #f8fafc; }
        tr.row-alert-danger { background: #fff5f5; }
        tr.row-alert-danger:hover { background: #fee2e2; }
        tr.row-alert-warning { background: #fffbeb; }
        tr.row-alert-warning:hover { background: #fef3c7; }
        .badge { display: inline-block; padding: 3px 8px; border-radius: 999px; font-size: 12px; font-weight: 600; white-space: nowrap; }
        .badge-danger { color: #b91c1c; background: #fee2e2; }
        .badge-warning { color: #b45309; background: #fef3c7; }
        .badge-stale { color: #6d28d9; background: #ede9fe; }
        .badge-ok { color: #15803d; background: #dcfce7; }
        .badge-stack { display: flex; flex-wrap: wrap; gap: 4px; }
        .msg { max-width: 420px; color: #475569; font-size: 12px; word-break: break-word; }
        .table-wrap { overflow-x: auto; max-height: 520px; }
        .empty { text-align: center; padding: 32px; color: #64748b; }
        .hidden { display: none !important; }
        .sub-meta { display: block; font-size: 11px; color: #64748b; margin-top: 3px; }

        /* Alert Center */
        .alert-card { border-left: 4px solid #f59e0b; }
        .alert-card.has-danger { border-left-color: #dc2626; }
        .alert-card.all-ok { border-left-color: #16a34a; }
        .alert-pills { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 12px; }
        .alert-list { display: flex; flex-direction: column; gap: 8px; max-height: 300px; overflow-y: auto; }
        .alert-item { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 10px 14px; border-radius: 8px; border: 1px solid #e2e8f0; background: #f8fafc; flex-wrap: wrap; }
        .alert-item.sev-danger { background: #fef2f2; border-color: #fecaca; }
        .alert-item.sev-warning { background: #fffbeb; border-color: #fde68a; }
        .alert-item.sev-stale { background: #f5f3ff; border-color: #ddd6fe; }
        .alert-main { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; font-size: 13px; }
        .alert-host { font-weight: 700; color: #0f172a; text-decoration: none; }
        .alert-host:hover { text-decoration: underline; color: #2563eb; }
        .alert-desc { color: #334155; }
        .alert-ok-banner { display: flex; align-items: center; gap: 10px; padding: 12px 14px; border-radius: 8px; background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; font-size: 13px; font-weight: 500; }

        /* Chart & Timeline Styles */
        .chart-container { position: relative; width: 100%; }
        .timeline-list { display: flex; flex-direction: column; gap: 12px; margin-top: 12px; }
        .timeline-row { display: grid; grid-template-columns: 160px 1fr 165px; gap: 12px; align-items: center; }
        @media (max-width: 768px) {
            .timeline-row, .timeline-axis { grid-template-columns: 1fr; gap: 6px; }
        }
        .timeline-host { font-weight: 600; font-size: 13px; color: #1e293b; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .timeline-track { position: relative; height: 24px; background: #e2e8f0; border-radius: 6px; overflow: hidden; border: 1px solid #cbd5e1; }
        .timeline-seg { position: absolute; top: 0; bottom: 0; transition: opacity 0.15s; cursor: pointer; }
        .timeline-seg:hover { opacity: 0.82; }
        .seg-on { background: #22c55e; }
        .seg-sleep { background: #f59e0b; }
        .seg-off { background: #475569; }
        .timeline-stats { font-size: 12px; color: #475569; text-align: right; white-space: nowrap; }
        .timeline-axis { display: grid; grid-template-columns: 160px 1fr 165px; gap: 12px; margin-bottom: 6px; }
        .timeline-ticks { display: flex; justify-content: space-between; font-size: 11px; color: #64748b; }
        .legend { display: flex; flex-wrap: wrap; gap: 16px; font-size: 12px; color: #475569; }
        .legend-item { display: inline-flex; align-items: center; gap: 6px; }
        .legend-dot { width: 12px; height: 12px; border-radius: 3px; display: inline-block; }
    </style>
</head>
<body>
<div class="container">
    <div class="top-bar">
        <div>
            <h1>Dashboard Monitoring Power Log PC</h1>
            <p class="subtitle">
                Periode aktif: <strong><?= e($periodLabel) ?></strong>
                · <?= $daysWithFiles ?> dari <?= count($rangeDates) ?> hari memiliki file log
                (total <?= $totalWindowHours ?> jam terukur)
            </p>
        </div>
        <div class="export-actions">
            <a class="btn btn-green" href="<?= e(buildQueryUrl(['export' => 'summary'])) ?>">
                &#11015; Ekspor Rekap (.xlsx)
            </a>
            <a class="btn btn-outline" href="<?= e(buildQueryUrl(['export' => 'events'])) ?>">
                &#11015; Ekspor Detail Event (.xlsx)
            </a>
        </div>
    </div>

    <!-- FILTER & PENGATURAN AMBANG BATAS -->
    <div class="card">
        <form method="GET">
            <?php if ($evRange !== 'all'): ?>
                <input type="hidden" name="ev_range" value="<?= e($evRange) ?>">
            <?php endif; ?>
            <?php if ($showRawDup): ?>
                <input type="hidden" name="raw_dup" value="1">
            <?php endif; ?>
            <div class="filters">
                <div class="filter-group">
                    <label for="mode">Rentang Rekap</label>
                    <select name="mode" id="mode">
                        <option value="daily"   <?= $mode === 'daily'   ? 'selected' : '' ?>>Harian (1 Hari)</option>
                        <option value="weekly"  <?= $mode === 'weekly'  ? 'selected' : '' ?>>Mingguan (7 Hari)</option>
                        <option value="monthly" <?= $mode === 'monthly' ? 'selected' : '' ?>>Bulanan</option>
                    </select>
                </div>

                <div class="filter-group <?= $mode === 'monthly' ? 'hidden' : '' ?>" id="group-date">
                    <label for="date" id="label-date">
                        <?= $mode === 'weekly' ? 'Tanggal Akhir (7 Hari s/d)' : 'Tanggal File Log' ?>
                    </label>
                    <?php if (!empty($availableDates)): ?>
                        <select name="date" id="date">
                            <?php foreach ($availableDates as $d): ?>
                                <option value="<?= e($d) ?>" <?= $d === $selectedDate ? 'selected' : '' ?>><?= e($d) ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php else: ?>
                        <input type="date" name="date" id="date" value="<?= e($selectedDate) ?>">
                    <?php endif; ?>
                </div>

                <div class="filter-group <?= $mode !== 'monthly' ? 'hidden' : '' ?>" id="group-month">
                    <label for="month">Bulan Rekap</label>
                    <?php if (!empty($availableMonths)): ?>
                        <select name="month" id="month">
                            <?php foreach ($availableMonths as $m): ?>
                                <option value="<?= e($m) ?>" <?= $m === $selectedMonth ? 'selected' : '' ?>><?= e($m) ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php else: ?>
                        <input type="month" name="month" id="month" value="<?= e($selectedMonth) ?>">
                    <?php endif; ?>
                </div>

                <div class="filter-group">
                    <label for="host">Hostname PC</label>
                    <select name="host" id="host">
                        <option value="">Semua PC</option>
                        <?php foreach (array_keys($hostsList) as $h): ?>
                            <option value="<?= e($h) ?>" <?= $h === $selectedHost ? 'selected' : '' ?>><?= e($h) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="filter-group">
                    <label for="cat">Kategori Event</label>
                    <select name="cat" id="cat">
                        <option value="">Semua Kategori</option>
                        <option value="startup"  <?= $selectedCat === 'startup'  ? 'selected' : '' ?>>Startup (12, 6005)</option>
                        <option value="shutdown" <?= $selectedCat === 'shutdown' ? 'selected' : '' ?>>Shutdown (13, 6006, 1074)</option>
                        <option value="sleep"    <?= $selectedCat === 'sleep'    ? 'selected' : '' ?>>Sleep / Standby (42, 506)</option>
                        <option value="wake"     <?= $selectedCat === 'wake'     ? 'selected' : '' ?>>Wake / Bangun (107, 507)</option>
                        <option value="crash"    <?= $selectedCat === 'crash'    ? 'selected' : '' ?>>Crash / Mati Mendadak (41, 6008)</option>
                    </select>
                </div>

                <div class="filter-group <?= $mode !== 'daily' ? 'hidden' : '' ?>" id="group-all24h">
                    <label>
                        <input type="checkbox" name="all24h" value="1" <?= $showAll24h ? 'checked' : '' ?>>
                        Sertakan log kemarin (24 jam)
                    </label>
                </div>

                <button type="submit" class="btn btn-primary">Terapkan Filter</button>
            </div>

            <details class="threshold-box">
                <summary>Pengaturan Ambang Batas Peringatan (Aktif: Nyala &ge; <?= $maxOnHours ?>j · Crash &ge; <?= $minCrashCount ?>x · Pasif &ge; <?= $staleReportDays ?> hari)</summary>
                <div class="threshold-grid">
                    <div class="filter-group">
                        <label for="alert_on">Batas Nyala Berturut-turut (Jam)</label>
                        <input type="number" name="alert_on" id="alert_on" min="1" max="720" value="<?= $maxOnHours ?>">
                    </div>
                    <div class="filter-group">
                        <label for="alert_crash">Batas Minimal Crash (Kali)</label>
                        <input type="number" name="alert_crash" id="alert_crash" min="1" max="100" value="<?= $minCrashCount ?>">
                    </div>
                    <div class="filter-group">
                        <label for="alert_stale">Batas Belum Melapor (Hari)</label>
                        <input type="number" name="alert_stale" id="alert_stale" min="1" max="90" value="<?= $staleReportDays ?>">
                    </div>
                    <button type="submit" class="btn btn-outline">Simpan Batas</button>
                </div>
            </details>
        </form>
    </div>

    <!-- KPI CARDS -->
    <div class="kpi-grid">
        <div class="kpi">
            <div class="kpi-label">PC Tercatat</div>
            <div class="kpi-val"><?= $totalPC ?></div>
            <div class="kpi-sub"><?= e($periodLabel) ?></div>
        </div>
        <div class="kpi green">
            <div class="kpi-label"><?= $selectedHost !== '' ? 'Total Durasi Nyala' : 'Rata-rata Nyala / PC' ?></div>
            <div class="kpi-val"><?= formatDuration($avgOnPerPcSec) ?></div>
            <div class="kpi-sub">
                <?php if ($daysWithFiles > 0): ?>
                    ~<?= formatDuration((int)round($avgOnPerPcSec / $daysWithFiles)) ?> per hari log
                <?php else: ?>
                    Belum ada data log
                <?php endif; ?>
            </div>
        </div>
        <div class="kpi <?= $totalAlerts > 0 ? 'amber' : 'green' ?>">
            <div class="kpi-label">Peringatan Aktif</div>
            <div class="kpi-val"><?= $totalAlerts ?></div>
            <div class="kpi-sub">
                <?= $totalAlerts > 0 ? 'Perlu perhatian admin' : 'Semua laptop normal' ?>
            </div>
        </div>
        <div class="kpi slate">
            <div class="kpi-label">Total Event Ditampilkan</div>
            <div class="kpi-val"><?= number_format($totalEvents) ?></div>
            <div class="kpi-sub"><?= e($evRangeLabels[$evRange]) ?></div>
        </div>
        <div class="kpi red">
            <div class="kpi-label">Mati Mendadak (Crash)</div>
            <div class="kpi-val"><?= $totalCrash ?></div>
            <div class="kpi-sub">Event ID 41 &amp; 6008</div>
        </div>
    </div>

    <!-- PANEL PERINGATAN (ALERT CENTER) -->
    <?php
        $hasDangerAlert = !empty(array_filter($alertsList, fn($a) => $a['severity'] === 'danger'));
        $alertCardClass = $totalAlerts === 0 ? 'all-ok' : ($hasDangerAlert ? 'has-danger' : '');
    ?>
    <div class="card alert-card <?= $alertCardClass ?>">
        <div class="card-header">
            <h2>Indikator Peringatan (Alert)</h2>
            <span class="card-note">
                Aturan: Nyala &ge; <?= $maxOnHours ?>j berturut-turut · Crash &ge; <?= $minCrashCount ?>x · Tidak melapor &ge; <?= $staleReportDays ?> hari
            </span>
        </div>

        <?php if ($totalAlerts === 0): ?>
            <div class="alert-ok-banner">
                <span>&#10004;</span>
                <span>Semua laptop dalam kondisi normal. Tidak ada pelanggaran batas nyala, crash berulang, maupun PC pasif.</span>
            </div>
        <?php else: ?>
            <div class="alert-pills">
                <?php if ($alertCountsByType['frequent_crash'] > 0): ?>
                    <span class="badge badge-danger">Sering Crash: <?= $alertCountsByType['frequent_crash'] ?></span>
                <?php endif; ?>
                <?php if ($alertCountsByType['long_uptime'] > 0): ?>
                    <span class="badge badge-warning">Nyala Terlalu Lama: <?= $alertCountsByType['long_uptime'] ?></span>
                <?php endif; ?>
                <?php if ($alertCountsByType['stale_report'] > 0): ?>
                    <span class="badge badge-stale">Belum Melapor: <?= $alertCountsByType['stale_report'] ?></span>
                <?php endif; ?>
            </div>

            <div class="alert-list">
                <?php foreach ($alertsList as $al): ?>
                    <?php
                        $badgeClass = $al['severity'] === 'danger'
                            ? 'badge-danger'
                            : ($al['severity'] === 'stale' ? 'badge-stale' : 'badge-warning');
                    ?>
                    <div class="alert-item sev-<?= e($al['severity']) ?>">
                        <div class="alert-main">
                            <span class="badge <?= $badgeClass ?>"><?= e($al['type_label']) ?></span>
                            <a class="alert-host"
                               href="<?= e(buildQueryUrl(['host' => $al['hostname'], 'export' => null])) ?>"
                               title="Klik untuk memfilter dashboard ke PC ini">
                                <?= e($al['hostname']) ?>
                            </a>
                            <span class="alert-desc"><?= e($al['detail']) ?></span>
                        </div>
                        <span class="card-note">IP: <?= e($al['client_ip']) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <!-- DIAGRAM DURASI NYALA & MATI -->
    <div class="card">
        <div class="card-header">
            <h2>
                Diagram Total Durasi Nyala, Sleep &amp; Mati per Laptop
                (<?= $mode === 'daily' ? 'Harian' : ($mode === 'weekly' ? 'Mingguan' : 'Bulanan') ?>)
            </h2>
            <span class="card-note">
                <?php if ($mode === 'daily'): ?>
                    Rentang hitung: 00:00 – <?= e(date('H:i', $dailyWindowEnd)) ?> (<?= $totalWindowHours ?> jam)
                <?php else: ?>
                    Akumulasi <?= $daysWithFiles ?> hari berlog (maks. <?= $totalWindowHours ?> jam)
                <?php endif; ?>
            </span>
        </div>

        <?php if (empty($powerDurations)): ?>
            <div class="empty">Belum ada data log untuk ditampilkan pada periode <?= e($periodLabel) ?>.</div>
        <?php else: ?>
            <?php $chartHeight = max(200, count($powerDurations) * 46 + 70); ?>
            <div class="chart-container" style="height: <?= $chartHeight ?>px;">
                <canvas id="powerDurationChart"></canvas>
            </div>

            <hr style="border:none; border-top:1px solid #e2e8f0; margin: 22px 0 16px;">

            <?php if ($mode === 'daily'): ?>
                <div class="card-header" style="margin-bottom: 10px;">
                    <h2 style="font-size: 15px;">Timeline 24 Jam (Arahkan kursor untuk detail jam)</h2>
                    <div class="legend">
                        <span class="legend-item"><span class="legend-dot seg-on"></span>Nyala</span>
                        <span class="legend-item"><span class="legend-dot seg-sleep"></span>Sleep</span>
                        <span class="legend-item"><span class="legend-dot seg-off"></span>Mati</span>
                        <?php if ($selectedDate === $todayDate): ?>
                            <span class="legend-item"><span class="legend-dot" style="background:#e2e8f0; border:1px solid #cbd5e1;"></span>Belum terjadi</span>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="timeline-axis">
                    <div></div>
                    <div class="timeline-ticks">
                        <span>00:00</span>
                        <span>04:00</span>
                        <span>08:00</span>
                        <span>12:00</span>
                        <span>16:00</span>
                        <span>20:00</span>
                        <span>24:00</span>
                    </div>
                    <div></div>
                </div>

                <div class="timeline-list">
                    <?php foreach ($powerDurations as $d): ?>
                        <div class="timeline-row">
                            <div class="timeline-host" title="<?= e($d['hostname']) ?>">
                                <?= e($d['hostname']) ?>
                            </div>
                            <div class="timeline-track">
                                <?php foreach ($d['segments'] as $seg): ?>
                                    <?php
                                        $label = $stateLabels[$seg['state']] ?? $seg['state'];
                                        $tip = sprintf(
                                            '%s | %s – %s (%s)',
                                            $label,
                                            date('H:i', $seg['start']),
                                            date('H:i', $seg['end']),
                                            formatDuration($seg['dur'])
                                        );
                                    ?>
                                    <div class="timeline-seg seg-<?= e($seg['state']) ?>"
                                         style="left: <?= number_format($seg['left_pct'], 4, '.', '') ?>%; width: <?= number_format($seg['width_pct'], 4, '.', '') ?>%;"
                                         title="<?= e($tip) ?>">
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <div class="timeline-stats">
                                <span style="color:#15803d; font-weight:600;"><?= formatDuration($d['on_sec']) ?></span> nyala
                                · <span style="color:#475569;"><?= formatDuration($d['off_sec']) ?></span> mati
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="card-header" style="margin-bottom: 10px;">
                    <h2 style="font-size: 15px;">
                        <?= $selectedHost !== ''
                            ? 'Tren Harian Durasi Nyala & Mati: ' . e($selectedHost)
                            : 'Tren Harian (Rata-rata Jam per Laptop per Hari)' ?>
                    </h2>
                    <span class="card-note">Tanggal tanpa file log ditampilkan bernilai 0</span>
                </div>
                <div class="chart-container" style="height: 280px;">
                    <canvas id="dailyTrendChart"></canvas>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <!-- RINGKASAN PER PC -->
    <div class="card">
        <div class="card-header">
            <h2>Rekap Aktivitas per PC</h2>
            <a class="btn btn-outline" href="<?= e(buildQueryUrl(['export' => 'summary'])) ?>">
                &#11015; Unduh Tabel Rekap (.xlsx)
            </a>
        </div>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Hostname</th>
                        <th>IP Klien</th>
                        <th>Peringatan</th>
                        <?php if ($mode !== 'daily'): ?>
                            <th>Hari Melapor</th>
                        <?php endif; ?>
                        <th>Total Nyala</th>
                        <th>Nyala Terlama</th>
                        <th>Total Sleep</th>
                        <th>Total Mati</th>
                        <th>% Nyala</th>
                        <th>Status Terakhir</th>
                        <th>Crash</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($filteredPcSummary)): ?>
                    <tr><td colspan="<?= $mode !== 'daily' ? 11 : 10 ?>" class="empty">Belum ada data log pada periode <?= e($periodLabel) ?>.</td></tr>
                <?php else: ?>
                    <?php foreach ($filteredPcSummary as $pc): ?>
                    <?php
                        $pcTotalSec = $pc['on_sec'] + $pc['sleep_sec'] + $pc['off_sec'];
                        $onPct      = $pcTotalSec > 0 ? round(($pc['on_sec'] / $pcTotalSec) * 100, 1) : 0;
                        $avgDaySec  = $daysWithFiles > 0 ? (int)round($pc['on_sec'] / $daysWithFiles) : 0;

                        $rowClass = '';
                        foreach ($pc['alerts'] as $a) {
                            if ($a['severity'] === 'danger') {
                                $rowClass = 'row-alert-danger';
                                break;
                            }
                            $rowClass = 'row-alert-warning';
                        }
                    ?>
                    <tr class="<?= $rowClass ?>">
                        <td>
                            <strong><?= e($pc['hostname']) ?></strong>
                            <span class="sub-meta">Push: <?= e($pc['last_report'] ?: '-') ?></span>
                        </td>
                        <td><?= e($pc['client_ip']) ?></td>
                        <td>
                            <?php if (empty($pc['alerts'])): ?>
                                <span class="badge badge-ok">Normal</span>
                            <?php else: ?>
                                <div class="badge-stack">
                                    <?php foreach ($pc['alerts'] as $a): ?>
                                        <?php
                                            $cls = $a['severity'] === 'danger'
                                                ? 'badge-danger'
                                                : ($a['severity'] === 'stale' ? 'badge-stale' : 'badge-warning');
                                        ?>
                                        <span class="badge <?= $cls ?>" title="<?= e($a['detail']) ?>">
                                            <?= e($a['short']) ?>
                                        </span>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <?php if ($mode !== 'daily'): ?>
                            <td><?= $pc['days_reported'] ?> / <?= $daysWithFiles ?> hari</td>
                        <?php endif; ?>
                        <td>
                            <span class="badge" style="color:#15803d; background:#dcfce7;"><?= formatDuration($pc['on_sec']) ?></span>
                            <?php if ($mode !== 'daily'): ?>
                                <span class="sub-meta">~<?= formatDuration($avgDaySec) ?>/hari</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php $overLimit = $pc['max_on_streak_sec'] >= $maxOnThresholdSec; ?>
                            <span class="badge <?= $overLimit ? 'badge-warning' : '' ?>" style="<?= $overLimit ? '' : 'color:#334155; background:#f1f5f9;' ?>">
                                <?= formatDuration($pc['max_on_streak_sec']) ?>
                            </span>
                        </td>
                        <td><span class="badge" style="color:#b45309; background:#fef3c7;"><?= formatDuration($pc['sleep_sec']) ?></span></td>
                        <td><span class="badge" style="color:#334155; background:#e2e8f0;"><?= formatDuration($pc['off_sec']) ?></span></td>
                        <td><strong><?= $onPct ?>%</strong></td>
                        <td>
                            <?php if ($pc['last_meta']): ?>
                                <span class="badge" style="color:<?= e($pc['last_meta']['color']) ?>; background:<?= e($pc['last_meta']['bg']) ?>;">
                                    <?= e($pc['last_status']) ?>
                                </span>
                                <span class="sub-meta"><?= e($pc['last_time'] ?? '-') ?></span>
                            <?php else: ?>-<?php endif; ?>
                        </td>
                        <td>
                            <?php if ($pc['crash_count'] > 0): ?>
                                <span class="badge badge-danger"><?= $pc['crash_count'] ?></span>
                            <?php else: ?>0<?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- DETAIL LOG EVENT -->
    <div class="card" id="detail-log-event">
        <div class="card-header">
            <div>
                <h2>Detail Log Event (<?= number_format(count($displayEvents)) ?> baris)</h2>
                <span class="card-note">Rentang tampil: <?= e($evRangeWindowNote) ?></span>
            </div>
            <div class="detail-controls">
                <form method="GET" action="#detail-log-event" class="inline-range-form">
                    <?php foreach ($_GET as $k => $v): ?>
                        <?php if ($k === 'ev_range' || $k === 'raw_dup' || $k === 'export' || is_array($v)) continue; ?>
                        <input type="hidden" name="<?= e((string)$k) ?>" value="<?= e((string)$v) ?>">
                    <?php endforeach; ?>
                    <label for="ev_range" style="margin:0;">Rentang Baris:</label>
                    <select name="ev_range" id="ev_range" onchange="this.form.submit()">
                        <option value="all"    <?= $evRange === 'all'    ? 'selected' : '' ?>>Semua Log (Seluruh File)</option>
                        <option value="period" <?= $evRange === 'period' ? 'selected' : '' ?>>Sesuai Periode Rekap</option>
                        <option value="12h"    <?= $evRange === '12h'    ? 'selected' : '' ?>>12 Jam</option>
                        <option value="1d"     <?= $evRange === '1d'     ? 'selected' : '' ?>>1 Hari</option>
                        <option value="1w"     <?= $evRange === '1w'     ? 'selected' : '' ?>>1 Minggu</option>
                        <option value="1m"     <?= $evRange === '1m'     ? 'selected' : '' ?>>1 Bulan</option>
                    </select>
                    <label style="display:inline-flex; align-items:center; gap:5px; margin:0; cursor:pointer; font-weight:500;">
                        <input type="checkbox" name="raw_dup" value="1" <?= $showRawDup ? 'checked' : '' ?> onchange="this.form.submit()">
                        Tampilkan duplikat mentah
                    </label>
                </form>
                <a class="btn btn-outline" href="<?= e(buildQueryUrl(['export' => 'events'])) ?>">
                    &#11015; Unduh Detail Event (.xlsx)
                </a>
            </div>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Waktu Event</th>
                        <th>Hostname</th>
                        <th>IP</th>
                        <th>Event ID</th>
                        <th>Status</th>
                        <th>Keterangan</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($displayEvents)): ?>
                    <tr><td colspan="6" class="empty">Tidak ada event yang cocok dengan filter dan rentang waktu.</td></tr>
                <?php else: ?>
                    <?php foreach ($displayEvents as $ev): ?>
                    <tr>
                        <td style="white-space:nowrap;"><?= e($ev['time']) ?></td>
                        <td><strong><?= e($ev['hostname']) ?></strong></td>
                        <td><?= e($ev['ip']) ?></td>
                        <td><code><?= $ev['event_id'] ?></code></td>
                        <td>
                            <span class="badge" style="color:<?= e($ev['meta']['color']) ?>; background:<?= e($ev['meta']['bg']) ?>;">
                                <?= e($ev['meta']['label']) ?>
                            </span>
                        </td>
                        <td class="msg"><?= e(mb_strimwidth($ev['message'], 0, 180, '...')) ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
(function () {
    const modeEl      = document.getElementById('mode');
    const groupDate   = document.getElementById('group-date');
    const groupMonth  = document.getElementById('group-month');
    const groupAll24h = document.getElementById('group-all24h');
    const labelDate   = document.getElementById('label-date');

    function syncFilterControls() {
        const m = modeEl.value;
        groupDate.classList.toggle('hidden', m === 'monthly');
        groupMonth.classList.toggle('hidden', m !== 'monthly');
        groupAll24h.classList.toggle('hidden', m !== 'daily');
        if (labelDate) {
            labelDate.textContent = m === 'weekly' ? 'Tanggal Akhir (7 Hari s/d)' : 'Tanggal File Log';
        }
    }

    if (modeEl) {
        modeEl.addEventListener('change', syncFilterControls);
    }
})();
</script>

<?php if (!empty($chartPayload)): ?>
<script>
(function () {
    const rawData  = <?= json_encode($chartPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const maxHours = <?= json_encode($totalWindowHours > 0 ? $totalWindowHours : 24) ?>;

    function fmtSeconds(sec) {
        if (!sec || sec <= 0) return '0m';
        const h = Math.floor(sec / 3600);
        const m = Math.floor((sec % 3600) / 60);
        if (h > 0 && m > 0) return `${h}j ${m}m`;
        if (h > 0) return `${h}j`;
        return `${m}m`;
    }

    const ctx = document.getElementById('powerDurationChart');
    if (ctx) {
        new Chart(ctx, {
            type: 'bar',
            data: {
                labels: rawData.map(d => d.hostname),
                datasets: [
                    {
                        label: 'Nyala',
                        data: rawData.map(d => d.on_hrs),
                        rawSec: rawData.map(d => d.on_sec),
                        backgroundColor: '#22c55e',
                        borderRadius: 4
                    },
                    {
                        label: 'Sleep / Standby',
                        data: rawData.map(d => d.sleep_hrs),
                        rawSec: rawData.map(d => d.sleep_sec),
                        backgroundColor: '#f59e0b',
                        borderRadius: 4
                    },
                    {
                        label: 'Mati',
                        data: rawData.map(d => d.off_hrs),
                        rawSec: rawData.map(d => d.off_sec),
                        backgroundColor: '#475569',
                        borderRadius: 4
                    }
                ]
            },
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    x: {
                        stacked: true,
                        max: maxHours,
                        title: { display: true, text: 'Total Durasi (Jam)' },
                        ticks: { callback: val => val + 'j' }
                    },
                    y: { stacked: true }
                },
                plugins: {
                    legend: { position: 'top' },
                    tooltip: {
                        callbacks: {
                            label: function (context) {
                                const sec = context.dataset.rawSec[context.dataIndex] || 0;
                                const pct = maxHours > 0 ? ((context.parsed.x / maxHours) * 100).toFixed(1) : 0;
                                return ` ${context.dataset.label}: ${fmtSeconds(sec)} (${pct}%)`;
                            }
                        }
                    }
                }
            }
        });
    }

    const trendData = <?= json_encode($dailyTrendPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const trendCtx  = document.getElementById('dailyTrendChart');
    if (trendCtx && trendData.length > 0) {
        new Chart(trendCtx, {
            type: 'bar',
            data: {
                labels: trendData.map(d => d.date),
                datasets: [
                    {
                        label: 'Nyala',
                        data: trendData.map(d => d.on_hrs),
                        rawSec: trendData.map(d => d.on_sec),
                        backgroundColor: '#22c55e'
                    },
                    {
                        label: 'Sleep / Standby',
                        data: trendData.map(d => d.sleep_hrs),
                        rawSec: trendData.map(d => d.sleep_sec),
                        backgroundColor: '#f59e0b'
                    },
                    {
                        label: 'Mati',
                        data: trendData.map(d => d.off_hrs),
                        rawSec: trendData.map(d => d.off_sec),
                        backgroundColor: '#475569'
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    x: { stacked: true },
                    y: {
                        stacked: true,
                        max: 24,
                        title: { display: true, text: 'Durasi (Jam / Hari)' },
                        ticks: { callback: val => val + 'j' }
                    }
                },
                plugins: {
                    legend: { position: 'top' },
                    tooltip: {
                        callbacks: {
                            title: function (items) {
                                const idx = items[0].dataIndex;
                                return trendData[idx].full_date + (trendData[idx].no_data ? ' (Tidak ada file log)' : '');
                            },
                            label: function (context) {
                                const sec = context.dataset.rawSec[context.dataIndex] || 0;
                                return ` ${context.dataset.label}: ${fmtSeconds(sec)}`;
                            }
                        }
                    }
                }
            }
        });
    }
})();
</script>
<?php endif; ?>
</body>
</html>