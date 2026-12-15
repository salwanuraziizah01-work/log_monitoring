<?php
// --- KONFIGURASI API GLPI ---
$tokenUrl     = 'http://10.10.0.95/api.php/token';
$apiBaseUrl   = 'http://10.10.0.95/api.php/v2.2';
$clientId     = '7ac1bbd49ca6b0b8177adcbb7f17842b7f2987fcf0561d934bfcd989b7f333cf';
$clientSecret = '1fc43830adbe6b1ab7f21d815e6bd5475185d4f65d2cfbf75512eac51abe782c';
$username     = 'salwa-maganghub';
$password     = 'salwa';

function getGlpiToken($url, $clientId, $clientSecret, $username, $password) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode([
            'grant_type'    => 'password',
            'client_id'     => $clientId,
            'client_secret' => $clientSecret,
            'username'      => $username,
            'password'      => $password,
            'scope'         => 'api'
        ])
    ]);
    $response = curl_exec($ch);
    curl_close($ch);
    $data = json_decode($response, true);
    return $data['access_token'] ?? null;
}

function getGlpiData($endpointUrl, $token) {
    $ch = curl_init($endpointUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $token,
            'Accept: application/json'
        ]
    ]);
    $response = curl_exec($ch);
    curl_close($ch);
    return json_decode($response, true);
}

// Fungsi bantu untuk merapikan data array / nested object dari GLPI v2.2
function formatGlpiValue($value) {
    if (is_null($value) || $value === '') {
        return '-';
    }
    if (is_bool($value)) {
        return $value ? 'Yes' : 'No';
    }
    if (is_array($value)) {
        // Jika berbentuk objek relasi (misal: user, model, location, status)
        if (isset($value['completename'])) {
            return htmlspecialchars($value['completename']);
        }
        if (isset($value['name'])) {
            return htmlspecialchars($value['name']);
        }
        // Jika berbentuk daftar (misal: banyak group atau IP)
        $items = [];
        foreach ($value as $sub) {
            $items[] = is_array($sub) ? formatGlpiValue($sub) : htmlspecialchars((string)$sub);
        }
        return !empty($items) ? implode(', ', $items) : '-';
    }
    return htmlspecialchars((string)$value);
}
// Fungsi untuk mengambil daftar IP Address berdasarkan ID Komputer
function getComputerIps($apiBaseUrl, $computerId, $token) {
    // Endpoint sub-resource untuk NetworkPort pada komputer tersebut
    $ports = getGlpiData($apiBaseUrl . "/Assets/Computer/{$computerId}/NetworkPort", $token);
    $ips = [];

    if (!empty($ports) && is_array($ports)) {
        foreach ($ports as $port) {
            // Cek jika IP langsung tersedia di dalam objek port / ipaddresses
            if (!empty($port['ipaddresses']) && is_array($port['ipaddresses'])) {
                foreach ($port['ipaddresses'] as $ip) {
                    $addr = is_array($ip) ? ($ip['name'] ?? '') : $ip;
                    if ($addr && $addr !== '127.0.0.1' && $addr !== '::1') {
                        $ips[] = $addr;
                    }
                }
            } elseif (!empty($port['ip'])) {
                $ips[] = $port['ip'];
            }
        }
    }

    return !empty($ips) ? implode('<br>', array_unique($ips)) : '-';
}
$token = getGlpiToken($tokenUrl, $clientId, $clientSecret, $username, $password);
if (!$token) {
    die("Autentikasi gagal. Periksa kembali kredensial OAuth Anda.");
}

// Ambil data komputer (ubah limit sesuai kebutuhan, misal limit=100)
$computers = getGlpiData($apiBaseUrl . '/Assets/Computer?limit=50', $token);

// Ambil semua nama kolom secara dinamis dari item pertama
$columns = (!empty($computers) && is_array($computers) && isset($computers[0]))
    ? array_keys($computers[0])
    : [];

// 1. Cari semua endpoint yang mengandung kata 'IP' atau 'Network' dari dokumentasi API server
$doc = getGlpiData($apiBaseUrl . '/doc.json', $token);
$networkEndpoints = [];

if (!empty($doc['paths'])) {
    foreach (array_keys($doc['paths']) as $path) {
        if (stripos($path, 'network') !== false || stripos($path, 'ip') !== false) {
            $networkEndpoints[] = $path;
        }
    }
}

// 2. Cek juga isi detail lengkap dari 1 komputer (kadang IP sudah ada di detail item)
$firstId = $computers[0]['id'];
$detailComputer = getGlpiData($apiBaseUrl . "/Dropdowns/NetworkPortFiberchannelType/{$firstId}", $token);

echo "<pre>";
echo "=== ENDPOINT NETWORK / IP YANG TERSEDIA ===\n";
print_r($networkEndpoints);

echo "\n=== FIELD PADA DETAIL 1 KOMPUTER (ID: {$firstId}) ===\n";
print_r(array_keys($detailComputer));
echo "</pre>";
exit;
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Semua Data Aset Komputer GLPI</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 20px; background: #f4f6f9; }
        .table-container { overflow-x: auto; background: #fff; box-shadow: 0 1px 3px rgba(0,0,0,0.1); border-radius: 6px; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; white-space: nowrap; }
        th, td { padding: 10px 14px; border: 1px solid #e0e0e0; text-align: left; }
        th { background-color: #2c3e50; color: white; text-transform: uppercase; font-size: 12px; }
        tr:nth-child(even) { background-color: #f9f9f9; }
        tr:hover { background-color: #eef4fa; }
    </style>
</head>
<body>

    <h2>Semua Data Aset Komputer (GLPI API v2.2)</h2>

    <div class="table-container">
        <table>
           <thead>
    <tr>
        <th>IP ADDRESS</th>
        <?php foreach ($columns as $col): ?>
            <th><?= htmlspecialchars(str_replace('_', ' ', $col)) ?></th>
        <?php endforeach; ?>
    </tr>
</thead>
<tbody>
    <?php if (!empty($computers) && !empty($columns)): ?>
        <?php foreach ($computers as $item): ?>
            <tr>
                <td><?= getComputerIps($apiBaseUrl, $item['id'], $token) ?></td>
                <?php foreach ($columns as $col): ?>
                    <td><?= formatGlpiValue($item[$col] ?? null) ?></td>
                <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
    <?php else: ?>
        <tr>
            <td>Data aset tidak ditemukan.</td>
        </tr>
    <?php endif; ?>
</tbody>
        </table>
    </div>

</body>
</html>