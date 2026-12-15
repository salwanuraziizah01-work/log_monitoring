<?php
// --- HANDLER AJAX UNTUK LOG EVENT VIEWER & SCAN SUBNET ---
if (isset($_GET['ajax']) && $_GET['ajax'] === 'log') {
    require __DIR__ . '/get_event_log.php';
    exit;
}

// --- KONFIGURASI GLPI API V1 ---
$apiUrl = 'http://10.10.0.95/apirest.php';
$appToken = 'NUCwFT2GL03bACPL9fJcL8ZqS5k1vxc12fRs9iLl';
$userToken = '28ckFBBet3veBP44Oq4KG9PdAx5tHrJB4a6npfVO';

// --- KONFIGURASI PAGINATION & FILTER ---
$perPage = 50;
$page = max(1, (int) ($_GET['page'] ?? 1));
$start = ($page - 1) * $perPage;
$end = $start + $perPage - 1;

$location = trim($_GET['location'] ?? '');
$user = trim($_GET['user'] ?? '');
$dateField = $_GET['date_field'] ?? '19'; // 19 = Last Update, 121 = Creation Date
$dateFrom = trim($_GET['date_from'] ?? '');
$dateTo = trim($_GET['date_to'] ?? '');

// Validasi field tanggal agar hanya menerima ID yang valid
if (!in_array($dateField, ['19', '121'], true)) {
    $dateField = '19';
}

// 1. Inisialisasi Session
function initGlpiSession($apiUrl, $appToken, $userToken)
{
    $ch = curl_init($apiUrl . '/initSession');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'App-Token: ' . $appToken,
            'Authorization: user_token ' . $userToken
        ]
    ]);
    $response = curl_exec($ch);
    curl_close($ch);
    $data = json_decode($response, true);
    return $data['session_token'] ?? null;
}

// 2. Ambil data dengan Search API + Filter + Pagination
function searchComputers($apiUrl, $appToken, $sessionToken, $start, $end, $location, $user, $dateField, $dateFrom, $dateTo)
{
    $params = [
        'range' => "{$start}-{$end}",
        'forcedisplay' => [1, 70, 40, 3, 71, 126, 121, 19, 31],
        'criteria' => []
    ];

    $addCriteria = function ($field, $searchtype, $value) use (&$params) {
        $item = [
            'field' => $field,
            'searchtype' => $searchtype,
            'value' => $value
        ];
        if (!empty($params['criteria'])) {
            $item['link'] = 'AND';
        }
        $params['criteria'][] = $item;
    };

    // Filter Lokasi (Field ID 3 = Location)
    if ($location !== '') {
        $addCriteria(3, 'contains', $location);
    }

    // Filter User (Field ID 70 = User)
    if ($user !== '') {
        $addCriteria(70, 'contains', $user);
    }

    // Filter Dari Datetime (format GLPI: YYYY-MM-DD HH:MM:SS)
    if ($dateFrom !== '') {
        $formattedFrom = str_replace('T', ' ', $dateFrom) . ':00';
        $addCriteria((int) $dateField, 'morethan', $formattedFrom);
    }

    // Filter Sampai Datetime
    if ($dateTo !== '') {
        $formattedTo = str_replace('T', ' ', $dateTo) . ':59';
        $addCriteria((int) $dateField, 'lessthan', $formattedTo);
    }

    $query = http_build_query($params);
    $ch = curl_init($apiUrl . '/search/Computer?' . $query);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'App-Token: ' . $appToken,
            'Session-Token: ' . $sessionToken
        ]
    ]);
    $response = curl_exec($ch);
    curl_close($ch);
    return json_decode($response, true);
}

// 3. Tutup Session
function killGlpiSession($apiUrl, $appToken, $sessionToken)
{
    $ch = curl_init($apiUrl . '/killSession');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'App-Token: ' . $appToken,
            'Session-Token: ' . $sessionToken
        ]
    ]);
    curl_exec($ch);
    curl_close($ch);
}

function formatVal($val)
{
    if (is_null($val) || $val === '')
        return '-';
    if (is_array($val))
        return implode('<br>', array_map('htmlspecialchars', $val));
    return htmlspecialchars((string) $val);
}

// Helper untuk membuat URL pagination tanpa menghilangkan filter aktif
function buildPageUrl($targetPage)
{
    $query = $_GET;
    $query['page'] = $targetPage;
    return '?' . http_build_query($query);
}

// Eksekusi API
$sessionToken = initGlpiSession($apiUrl, $appToken, $userToken);
if (!$sessionToken) {
    die("Gagal login API v1. Periksa App-Token dan User-Token Anda.");
}

$result = searchComputers($apiUrl, $appToken, $sessionToken, $start, $end, $location, $user, $dateField, $dateFrom, $dateTo);
$rows = $result['data'] ?? [];
$totalCount = (int) ($result['totalcount'] ?? 0);
$totalPages = max(1, (int) ceil($totalCount / $perPage));

killGlpiSession($apiUrl, $appToken, $sessionToken);

// Mengambil 1 alamat IPv4 utama dari field Networking - IP (mengabaikan IPv6 & localhost)
function extractIpv4($val)
{
    $list = is_array($val) ? $val : [$val];
    foreach ($list as $item) {
        if (preg_match('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', (string) $item, $m)) {
            if ($m[0] !== '127.0.0.1') {
                return $m[0];
            }
        }
    }
    return '';
}

$currentScript = htmlspecialchars(basename($_SERVER['PHP_SELF']));
?>

<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Data Aset & IP Address GLPI</title>
    <style>
        * {
            box-sizing: border-box;
        }

        body {
            font-family: 'Segoe UI', Arial, sans-serif;
            margin: 20px;
            background: #f4f6f9;
            color: #333;
        }

        h2 {
            margin-top: 0;
            color: #2c3e50;
        }

        /* Form Filter */
        .filter-card {
            background: #fff;
            padding: 16px 20px;
            border-radius: 8px;
            box-shadow: 0 1px 4px rgba(0, 0, 0, 0.08);
            margin-bottom: 16px;
        }

        .filter-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
            gap: 12px;
            align-items: end;
        }

        .form-group label {
            display: block;
            font-size: 12px;
            font-weight: 600;
            margin-bottom: 5px;
            color: #555;
        }

        .form-group input,
        .form-group select {
            width: 100%;
            padding: 8px 10px;
            border: 1px solid #ccc;
            border-radius: 5px;
            font-size: 13px;
        }

        .btn-group {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }

        .btn {
            padding: 8px 14px;
            border: none;
            border-radius: 5px;
            font-size: 13px;
            cursor: pointer;
            text-decoration: none;
            display: inline-block;
            text-align: center;
        }

        .btn-primary {
            background: #2c3e50;
            color: #fff;
        }

        .btn-primary:hover {
            background: #1a252f;
        }

        .btn-secondary {
            background: #e0e4e8;
            color: #333;
        }

        .btn-secondary:hover {
            background: #cfd5db;
        }

        /* Info Bar */
        .info-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 10px;
            font-size: 13px;
            color: #555;
        }

        /* Tabel */
        .table-wrap {
            overflow-x: auto;
            background: #fff;
            border-radius: 8px;
            box-shadow: 0 1px 4px rgba(0, 0, 0, 0.08);
        }

        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
            white-space: nowrap;
        }

        th,
        td {
            padding: 10px 12px;
            border-bottom: 1px solid #e6e9ed;
            text-align: left;
            vertical-align: top;
        }

        th {
            background: #2c3e50;
            color: #fff;
            font-weight: 600;
            position: sticky;
            top: 0;
        }

        tr:nth-child(even) {
            background: #f9fbfc;
        }

        tr:hover {
            background: #eef4fa;
        }

        .col-no {
            width: 50px;
            text-align: center;
            font-weight: 600;
            color: #666;
        }

        /* Pagination */
        .pagination {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 6px;
            margin-top: 18px;
            flex-wrap: wrap;
        }

        .page-link {
            padding: 7px 12px;
            border: 1px solid #d1d7de;
            background: #fff;
            color: #2c3e50;
            text-decoration: none;
            border-radius: 5px;
            font-size: 13px;
        }

        .page-link:hover {
            background: #eef4fa;
        }

        .page-link.active {
            background: #2c3e50;
            color: #fff;
            border-color: #2c3e50;
            font-weight: bold;
        }

        .page-link.disabled {
            color: #aaa;
            pointer-events: none;
            background: #f5f5f5;
        }
    </style>
</head>

<body>

    <h2>Daftar Aset Komputer & IP Address (GLPI)</h2>

    <!-- Form Filter -->
    <form method="GET" class="filter-card">
        <div class="filter-grid">
            <div class="form-group">
                <label for="location">Lokasi Aset</label>
                <input type="text" id="location" name="location" placeholder="Contoh: Madiun / Graha It 1"
                    value="<?= htmlspecialchars($location) ?>">
            </div>

            <div class="form-group">
                <label for="user">User / Pengguna</label>
                <input type="text" id="user" name="user" placeholder="Nama user..."
                    value="<?= htmlspecialchars($user) ?>">
            </div>

            <div class="form-group">
                <label for="date_field">Filter Berdasarkan</label>
                <select id="date_field" name="date_field">
                    <option value="19" <?= $dateField === '19' ? 'selected' : '' ?>>Last Update</option>
                    <option value="121" <?= $dateField === '121' ? 'selected' : '' ?>>Creation Date</option>
                </select>
            </div>

            <div class="form-group">
                <label for="date_from">Dari Tanggal & Jam</label>
                <input type="datetime-local" id="date_from" name="date_from" value="<?= htmlspecialchars($dateFrom) ?>">
            </div>

            <div class="form-group">
                <label for="date_to">Sampai Tanggal & Jam</label>
                <input type="datetime-local" id="date_to" name="date_to" value="<?= htmlspecialchars($dateTo) ?>">
            </div>

            <div class="btn-group">
                <button type="submit" class="btn btn-primary">Terapkan Filter</button>
                <a href="<?= $currentScript ?>" class="btn btn-secondary">Reset</a>
                <button type="button" class="btn btn-primary" style="background:#16a085;" onclick="scanSemuaSubnet()">
                    Scan Semua Subnet
                </button>
            </div>
        </div>
    </form>

    <!-- Info Jumlah Data -->
    <div class="info-bar">
        <div>
            <?php if ($totalCount > 0): ?>
                Menampilkan <strong><?= $start + 1 ?> - <?= min($start + count($rows), $totalCount) ?></strong>
                dari <strong><?= number_format($totalCount) ?></strong> aset
            <?php else: ?>
                Tidak ada aset yang sesuai dengan filter.
            <?php endif; ?>
        </div>
        <div>Halaman <strong><?= $page ?></strong> dari <strong><?= $totalPages ?></strong></div>
    </div>

    <!-- Tabel Data -->
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th class="col-no">No</th>
                    <th>Name</th>
                    <th>User</th>
                    <th>Model</th>
                    <th>Location</th>
                    <th>Group</th>
                    <th>Networking - IP</th>
                    <th>Creation Date</th>
                    <th>Last Update</th>
                    <th>Status</th>
                    <th>Log Power</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($rows)): ?>
                    <?php $no = $start + 1; ?>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <td class="col-no"><?= $no++ ?></td>
                            <td><?= formatVal($row['1'] ?? null) ?></td>
                            <td><?= formatVal($row['70'] ?? null) ?></td>
                            <td><?= formatVal($row['40'] ?? null) ?></td>
                            <td><?= formatVal($row['3'] ?? null) ?></td>
                            <td><?= formatVal($row['71'] ?? null) ?></td>
                            <td><?= formatVal($row['126'] ?? null) ?></td>
                            <td><?= formatVal($row['121'] ?? null) ?></td>
                            <td><?= formatVal($row['19'] ?? null) ?></td>
                            <td><?= formatVal($row['31'] ?? null) ?></td>
                            <td>
                                <?php $ipv4 = extractIpv4($row['126'] ?? null); ?>
                                <?php if ($ipv4 !== ''): ?>
                                    <button type="button" class="btn btn-primary" style="padding:5px 10px; font-size:12px;"
                                        onclick="cekLog('<?= $ipv4 ?>', '<?= htmlspecialchars((string) ($row['1'] ?? ''), ENT_QUOTES) ?>')">
                                        Cek Log
                                    </button>
                                <?php else: ?>
                                    <span style="color:#999;">-</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="11" style="text-align:center; padding:24px; color:#777;">
                            Data tidak ditemukan.
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- Pagination -->
    <?php if ($totalPages > 1): ?>
        <div class="pagination">
            <a class="page-link <?= $page <= 1 ? 'disabled' : '' ?>"
                href="<?= $page > 1 ? buildPageUrl($page - 1) : '#' ?>">&laquo; Prev</a>

            <?php
            $window = 2;
            $startPage = max(1, $page - $window);
            $endPage = min($totalPages, $page + $window);

            if ($startPage > 1) {
                echo '<a class="page-link" href="' . buildPageUrl(1) . '">1</a>';
                if ($startPage > 2)
                    echo '<span class="page-link disabled">...</span>';
            }

            for ($i = $startPage; $i <= $endPage; $i++) {
                $active = ($i === $page) ? 'active' : '';
                echo '<a class="page-link ' . $active . '" href="' . buildPageUrl($i) . '">' . $i . '</a>';
            }

            if ($endPage < $totalPages) {
                if ($endPage < $totalPages - 1)
                    echo '<span class="page-link disabled">...</span>';
                echo '<a class="page-link" href="' . buildPageUrl($totalPages) . '">' . $totalPages . '</a>';
            }
            ?>

            <a class="page-link <?= $page >= $totalPages ? 'disabled' : '' ?>"
                href="<?= $page < $totalPages ? buildPageUrl($page + 1) : '#' ?>">Next &raquo;</a>
        </div>
    <?php endif; ?>

    <!-- Modal Log Event Viewer -->
    <div id="logModal"
        style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.5); z-index:999; align-items:center; justify-content:center;">
        <div
            style="background:#fff; width:90%; max-width:850px; max-height:80vh; border-radius:8px; display:flex; flex-direction:column; overflow:hidden;">
            <div
                style="padding:14px 18px; background:#2c3e50; color:#fff; display:flex; justify-content:space-between; align-items:center;">
                <strong id="modalTitle">Log Event Viewer</strong>
                <button onclick="document.getElementById('logModal').style.display='none'"
                    style="background:none; border:none; color:#fff; font-size:18px; cursor:pointer;">&times;</button>
            </div>
            <div id="modalBody" style="padding:16px; overflow-y:auto; font-size:13px;"></div>
        </div>
    </div>

    <script>
        const ENDPOINT_URL = <?= json_encode(basename($_SERVER['PHP_SELF'])) ?> + '?ajax=log';

        async function cekLog(ip, namaAset) {
            const modal = document.getElementById('logModal');
            const title = document.getElementById('modalTitle');
            const body = document.getElementById('modalBody');

            title.textContent = `Log Daya: ${namaAset} (${ip})`;
            body.innerHTML = '<p>Sedang mengambil log Event Viewer dari ' + ip + '...</p>';
            modal.style.display = 'flex';

            try {
                const res = await fetch(ENDPOINT_URL + '&ip=' + encodeURIComponent(ip));
                const rawText = await res.text();
                let json;
                try {
                    json = JSON.parse(rawText);
                } catch (e) {
                    body.innerHTML = `<p style="color:#c0392b;"><strong>Respons Server Bukan JSON (HTTP ${res.status}):</strong></p><pre style="white-space:pre-wrap; background:#f8f9fa; padding:10px; border:1px solid #ddd;">${rawText.replace(/</g, '&lt;')}</pre>`;
                    return;
                }

                if (json.status !== 'ok') {
                    body.innerHTML = `<p style="color:#c0392b;"><strong>Gagal:</strong> ${json.message}</p>`;
                    return;
                }

                if (!json.data || json.data.length === 0) {
                    body.innerHTML = '<p>Tidak ada log nyala/mati/restart/sleep ditemukan.</p>';
                    return;
                }

                let html = '<table style="width:100%; border-collapse:collapse;">';
                html += '<thead><tr><th>Waktu</th><th>Event ID</th><th>Status</th><th>Detail</th></tr></thead><tbody>';
                json.data.forEach(item => {
                    html += `<tr>
                        <td style="padding:8px; border-bottom:1px solid #eee;">${item.waktu}</td>
                        <td style="padding:8px; border-bottom:1px solid #eee;">${item.event_id}</td>
                        <td style="padding:8px; border-bottom:1px solid #eee;"><strong>${item.kategori}</strong></td>
                        <td style="padding:8px; border-bottom:1px solid #eee; white-space:normal;">${item.pesan}</td>
                    </tr>`;
                });
                html += '</tbody></table>';
                body.innerHTML = html;
            } catch (err) {
                body.innerHTML = `<p style="color:#c0392b;">Error koneksi ke server lokal: ${err.message}</p>`;
            }
        }

        async function scanSemuaSubnet() {
            const modal = document.getElementById('logModal');
            const title = document.getElementById('modalTitle');
            const body = document.getElementById('modalBody');

            const rawFrom = document.getElementById('date_from').value.split('T')[0];
            const rawTo = document.getElementById('date_to').value.split('T')[0];

            const params = new URLSearchParams({ mode: 'scan' });
            if (rawFrom) params.append('start_date', rawFrom);
            if (rawTo) params.append('end_date', rawTo);

            title.textContent = 'Pemindaian Event Log Seluruh Subnet Aktif';
            body.innerHTML = '<p>Sedang memindai seluruh subnet jaringan lokal pada port 135 dan menarik log... Mohon tunggu.</p>';
            modal.style.display = 'flex';

            try {
                const res = await fetch(ENDPOINT_URL + '&' + params.toString());
                const rawText = await res.text();
                let json;
                try {
                    json = JSON.parse(rawText);
                } catch (e) {
                    body.innerHTML = `<p style="color:#c0392b;"><strong>Respons Server Bukan JSON (HTTP ${res.status}):</strong></p><pre style="white-space:pre-wrap; background:#f8f9fa; padding:10px; border:1px solid #ddd;">${rawText.replace(/</g, '&lt;')}</pre>`;
                    return;
                }

                if (json.status !== 'ok') {
                    body.innerHTML = `<p style="color:#c0392b;"><strong>Gagal:</strong> ${json.message}</p>`;
                    return;
                }

                const csvUrl = ENDPOINT_URL + '&' + params.toString() + '&format=csv';
                let infoHtml = `
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px; background:#f4f6f9; padding:10px; border-radius:6px;">
                        <div>
                            <strong>Subnet Terdeteksi:</strong> ${(json.subnets || []).map(s => s + '.0/24').join(', ')}<br>
                            <strong>Perangkat Aktif (${(json.active_ips || []).length}):</strong> ${(json.active_ips || []).join(', ') || '-'}
                        </div>
                        <a href="${csvUrl}" class="btn btn-primary" style="background:#27ae60;">Download CSV</a>
                    </div>
                `;

                if (!json.data || json.data.length === 0) {
                    body.innerHTML = infoHtml + '<p>Tidak ditemukan perangkat aktif atau tidak ada event log yang cocok.</p>';
                    return;
                }

                let tableHtml = '<table style="width:100%; border-collapse:collapse;">';
                tableHtml += '<thead><tr><th>IP Target</th><th>Komputer</th><th>Waktu</th><th>Event ID</th><th>Kategori</th><th>Detail</th></tr></thead><tbody>';
                json.data.forEach(item => {
                    tableHtml += `<tr>
                        <td style="padding:8px; border-bottom:1px solid #eee;"><strong>${item.ip}</strong></td>
                        <td style="padding:8px; border-bottom:1px solid #eee;">${item.nama_komputer}</td>
                        <td style="padding:8px; border-bottom:1px solid #eee;">${item.waktu}</td>
                        <td style="padding:8px; border-bottom:1px solid #eee;">${item.event_id}</td>
                        <td style="padding:8px; border-bottom:1px solid #eee;">${item.kategori}</td>
                        <td style="padding:8px; border-bottom:1px solid #eee; white-space:normal;">${item.pesan}</td>
                    </tr>`;
                });
                tableHtml += '</tbody></table>';
                body.innerHTML = infoHtml + tableHtml;
            } catch (err) {
                body.innerHTML = `<p style="color:#c0392b;">Error koneksi ke server lokal: ${err.message}</p>`;
            }
        }
    </script>
</body>

</html>