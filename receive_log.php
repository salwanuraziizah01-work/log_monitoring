<?php
date_default_timezone_set('Asia/Jakarta');
header('Content-Type: application/json');

// Token sederhana agar hanya skrip kantor yang bisa mengirim data
$valid_token = "INKA_MONITOR_2026";

$headers = getallheaders();
$token = $headers['X-API-KEY'] ?? '';

if ($token !== $valid_token) {
    http_response_code(403);
    echo json_encode(["status" => "error", "message" => "Unauthorized"]);
    exit;
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);

if (!$data || !isset($data['hostname'])) {
    http_response_code(400);
    echo json_encode(["status" => "error", "message" => "Invalid JSON payload"]);
    exit;
}

// Simpan ke file log JSON per hari (bisa juga diganti query INSERT MySQL)
$logDir = __DIR__ . '/logs';
if (!is_dir($logDir)) {
    mkdir($logDir, 0777, true);
}

$file = $logDir . '/log_' . date('Y-m-d') . '.jsonl';
$entry = [
    'received_at' => date('Y-m-d H:i:s'),
    'client_ip'   => $_SERVER['REMOTE_ADDR'],
    'hostname'    => $data['hostname'],
    'events'      => $data['events'] ?? []
];

file_put_contents($file, json_encode($entry) . PHP_EOL, FILE_APPEND);

echo json_encode(["status" => "ok", "saved" => count($entry['events'])]);