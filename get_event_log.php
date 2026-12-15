<?php
ini_set('display_errors', '0');
set_time_limit(180); // Beri waktu hingga 3 menit untuk pemindaian banyak subnet

$mode      = ($_GET['mode'] ?? 'single') === 'scan' ? 'scan' : 'single';
$ip        = trim($_GET['ip'] ?? '');
$startDate = trim($_GET['start_date'] ?? '');
$endDate   = trim($_GET['end_date'] ?? '');
$format    = trim($_GET['format'] ?? 'json');

$scriptPath = __DIR__ . DIRECTORY_SEPARATOR . 'get_logs.ps1';
if (!file_exists($scriptPath)) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => 'error', 'message' => 'File get_logs.ps1 tidak ditemukan di: ' . __DIR__]);
    exit;
}

$args = [
    '-NoProfile',
    '-ExecutionPolicy Bypass',
    '-File ' . escapeshellarg($scriptPath),
    '-Mode ' . escapeshellarg($mode)
];

if ($mode === 'single') {
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['status' => 'error', 'message' => 'Format IPv4 tidak valid.']);
        exit;
    }
    $args[] = '-TargetIP ' . escapeshellarg($ip);
} else {
    if ($startDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
        $args[] = '-StartDate ' . escapeshellarg($startDate);
    }
    if ($endDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
        $args[] = '-EndDate ' . escapeshellarg($endDate);
    }
}

$cmd    = 'powershell ' . implode(' ', $args) . ' 2>&1';
$output = shell_exec($cmd);

if ($output === null || trim($output) === '') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => 'error', 'message' => 'PowerShell tidak mengembalikan output atau shell_exec dinonaktifkan.']);
    exit;
}

$decoded = json_decode(trim($output), true);
if (json_last_error() !== JSON_ERROR_NONE) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'status'  => 'error',
        'message' => 'Output PowerShell bukan JSON: ' . trim($output)
    ]);
    exit;
}

// Jika user meminta download CSV langsung dari mode scan
if ($format === 'csv' && ($decoded['status'] ?? '') === 'ok') {
    $filename = 'rekap_event_log_' . ($startDate ?: 'all') . '_sd_' . ($endDate ?: 'all') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF)); // UTF-8 BOM agar rapi di Excel
    fputcsv($out, ['IP_Target', 'Nama_Komputer', 'Waktu_Event', 'Event_ID', 'Kategori', 'Detail'], ';');

    foreach ($decoded['data'] ?? [] as $row) {
        fputcsv($out, [
            $row['ip'] ?? '-',
            $row['nama_komputer'] ?? '-',
            $row['waktu'] ?? '-',
            $row['event_id'] ?? '-',
            $row['kategori'] ?? '-',
            $row['pesan'] ?? '-'
        ], ';');
    }
    fclose($out);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode($decoded);