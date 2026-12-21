<?php
date_default_timezone_set('Asia/Jakarta');

$logDir = __DIR__ . '/logs';
$availableDates = [];

if (is_dir($logDir)) {
    foreach (glob($logDir . '/log_*.jsonl') as $file) {
        if (preg_match('/log_(\d{4}-\d{2}-\d{2})\.jsonl$/', basename($file), $m)) {
            $availableDates[] = $m[1];
        }
    }
    rsort($availableDates);
}

$selectedDate = $_GET['date'] ?? ($availableDates[0] ?? date('Y-m-d'));
$selectedHost = trim($_GET['host'] ?? '');
$selectedCat  = $_GET['cat'] ?? '';
$showAll24h   = isset($_GET['all24h']) && $_GET['all24h'] === '1';

// Pemetaan Event ID Windows ke Kategori & Warna
function mapEvent(int $id): array {
    $map = [
        12   => ['label' => 'OS Startup',       'cat' => 'startup',  'color' => '#16a34a', 'bg' => '#dcfce7'],
        6005 => ['label' => 'EventLog Start',   'cat' => 'startup',  'color' => '#15803d', 'bg' => '#dcfce7'],
        13   => ['label' => 'OS Shutdown',      'cat' => 'shutdown', 'color' => '#475569', 'bg' => '#e2e8f0'],
        6006 => ['label' => 'EventLog Stop',    'cat' => 'shutdown', 'color' => '#475569', 'bg' => '#e2e8f0'],
        1074 => ['label' => 'Shutdown/Restart', 'cat' => 'shutdown', 'color' => '#334155', 'bg' => '#e2e8f0'],
        42   => ['label' => 'Sleep',            'cat' => 'sleep',    'color' => '#b45309', 'bg' => '#fef3c7'],
        506  => ['label' => 'Modern Standby',   'cat' => 'sleep',    'color' => '#b45309', 'bg' => '#fef3c7'],
        107  => ['label' => 'Wake from Sleep',  'cat' => 'wake',     'color' => '#0369a1', 'bg' => '#e0f2fe'],
        507  => ['label' => 'Exit Standby',     'cat' => 'wake',     'color' => '#0369a1', 'bg' => '#e0f2fe'],
        41   => ['label' => 'Kernel-Power Crash','cat' => 'crash',   'color' => '#b91c1c', 'bg' => '#fee2e2'],
        6008 => ['label' => 'Unexpected Shutdown','cat' => 'crash',  'color' => '#b91c1c', 'bg' => '#fee2e2'],
    ];
    return $map[$id] ?? ['label' => "Event $id", 'cat' => 'other', 'color' => '#6b7280', 'bg' => '#f3f4f6'];
}

$targetFile = $logDir . '/log_' . basename($selectedDate) . '.jsonl';
$uniqueEvents = [];
$pcSummary = [];
$hostsList = [];

if (is_file($targetFile)) {
    $lines = file($targetFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $row = json_decode($line, true);
        if (!$row || empty($row['hostname'])) continue;

        $host = $row['hostname'];
        $ip   = $row['client_ip'] ?? '-';
        $recv = $row['received_at'] ?? '-';
        $hostsList[$host] = true;

        if (!isset($pcSummary[$host])) {
            $pcSummary[$host] = [
                'hostname'    => $host,
                'client_ip'   => $ip,
                'last_report' => $recv,
                'first_time'  => null,
                'last_time'   => null,
                'last_status' => '-',
                'last_meta'   => null,
                'crash_count' => 0,
                'event_count' => 0,
            ];
        } else {
            if ($recv > $pcSummary[$host]['last_report']) {
                $pcSummary[$host]['last_report'] = $recv;
                $pcSummary[$host]['client_ip'] = $ip;
            }
        }

        foreach (($row['events'] ?? []) as $ev) {
            $time = $ev['time'] ?? '';
            $id   = (int)($ev['event_id'] ?? 0);

            // Default: hanya tampilkan event yang benar-benar terjadi di tanggal terpilih
            if (!$showAll24h && strpos($time, $selectedDate) !== 0) {
                continue;
            }

            // Kunci unik untuk mencegah duplikasi antar kiriman per jam
            $key = $host . '|' . $time . '|' . $id;
            if (isset($uniqueEvents[$key])) continue;

            $meta = mapEvent($id);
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
}

// Hitung ringkasan per PC dari event yang sudah bersih (bebas duplikat)
foreach ($uniqueEvents as $ev) {
    $h = $ev['hostname'];
    $pcSummary[$h]['event_count']++;
    if ($ev['meta']['cat'] === 'crash') {
        $pcSummary[$h]['crash_count']++;
    }
    if ($pcSummary[$h]['first_time'] === null || $ev['time'] < $pcSummary[$h]['first_time']) {
        $pcSummary[$h]['first_time'] = $ev['time'];
    }
    if ($pcSummary[$h]['last_time'] === null || $ev['time'] > $pcSummary[$h]['last_time']) {
        $pcSummary[$h]['last_time'] = $ev['time'];
        $pcSummary[$h]['last_status'] = $ev['meta']['label'];
        $pcSummary[$h]['last_meta'] = $ev['meta'];
    }
}

ksort($pcSummary);
ksort($hostsList);

// Filter tabel detail
$filteredEvents = array_values(array_filter($uniqueEvents, function ($ev) use ($selectedHost, $selectedCat) {
    if ($selectedHost !== '' && $ev['hostname'] !== $selectedHost) return false;
    if ($selectedCat !== '' && $ev['meta']['cat'] !== $selectedCat) return false;
    return true;
}));

// Urutkan log dari terbaru ke terlama
usort($filteredEvents, function ($a, $b) {
    return strcmp($b['time'], $a['time']);
});

// Statistik KPI
$totalPC      = count($pcSummary);
$totalEvents  = count($uniqueEvents);
$totalStartup = count(array_filter($uniqueEvents, fn($e) => $e['meta']['cat'] === 'startup'));
$totalCrash   = count(array_filter($uniqueEvents, fn($e) => $e['meta']['cat'] === 'crash'));
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard Power Log Monitoring</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #f1f5f9; color: #0f172a; margin: 0; padding: 24px; }
        .container { max-width: 1280px; margin: 0 auto; }
        h1 { margin: 0 0 6px; font-size: 24px; }
        .subtitle { color: #475569; margin: 0 0 20px; font-size: 14px; }
        .card { background: #fff; border-radius: 10px; padding: 18px; box-shadow: 0 1px 3px rgba(0,0,0,0.08); margin-bottom: 20px; }
        .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px; margin-bottom: 20px; }
        .kpi { background: #fff; border-radius: 10px; padding: 16px 20px; box-shadow: 0 1px 3px rgba(0,0,0,0.08); border-left: 4px solid #3b82f6; }
        .kpi.green { border-left-color: #16a34a; }
        .kpi.red { border-left-color: #dc2626; }
        .kpi.slate { border-left-color: #64748b; }
        .kpi-label { font-size: 12px; text-transform: uppercase; color: #64748b; font-weight: 600; }
        .kpi-val { font-size: 28px; font-weight: 700; margin-top: 4px; }
        .filters { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; }
        .filter-group { display: flex; flex-direction: column; gap: 4px; }
        label { font-size: 12px; font-weight: 600; color: #475569; }
        select, input[type="date"], button { padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px; background: #fff; }
        button { background: #2563eb; color: #fff; border: none; cursor: pointer; font-weight: 600; }
        button:hover { background: #1d4ed8; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        th, td { text-align: left; padding: 10px 12px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
        th { background: #f8fafc; color: #334155; font-weight: 600; position: sticky; top: 0; }
        tr:hover { background: #f8fafc; }
        .badge { display: inline-block; padding: 3px 8px; border-radius: 999px; font-size: 12px; font-weight: 600; white-space: nowrap; }
        .msg { max-width: 420px; color: #475569; font-size: 12px; word-break: break-word; }
        .table-wrap { overflow-x: auto; max-height: 520px; }
        .empty { text-align: center; padding: 32px; color: #64748b; }
    </style>
</head>
<body>
<div class="container">
    <h1>Dashboard Monitoring Power Log PC</h1>
    <p class="subtitle">Sumber data: <code>logs/log_<?= htmlspecialchars($selectedDate) ?>.jsonl</code> (deduplikasi otomatis)</p>

    <div class="card">
        <form method="GET" class="filters">
            <div class="filter-group">
                <label for="date">Tanggal File Log</label>
                <?php if (!empty($availableDates)): ?>
                    <select name="date" id="date">
                        <?php foreach ($availableDates as $d): ?>
                            <option value="<?= htmlspecialchars($d) ?>" <?= $d === $selectedDate ? 'selected' : '' ?>><?= htmlspecialchars($d) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php else: ?>
                    <input type="date" name="date" id="date" value="<?= htmlspecialchars($selectedDate) ?>">
                <?php endif; ?>
            </div>
            <div class="filter-group">
                <label for="host">Hostname PC</label>
                <select name="host" id="host">
                    <option value="">Semua PC</option>
                    <?php foreach (array_keys($hostsList) as $h): ?>
                        <option value="<?= htmlspecialchars($h) ?>" <?= $h === $selectedHost ? 'selected' : '' ?>><?= htmlspecialchars($h) ?></option>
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
            <div class="filter-group">
                <label>
                    <input type="checkbox" name="all24h" value="1" <?= $showAll24h ? 'checked' : '' ?>>
                    Tampilkan semua (termasuk log kemarin dalam 24 jam)
                </label>
            </div>
            <button type="submit">Terapkan Filter</button>
        </form>
    </div>

    <div class="kpi-grid">
        <div class="kpi">
            <div class="kpi-label">PC Melapor</div>
            <div class="kpi-val"><?= $totalPC ?></div>
        </div>
        <div class="kpi slate">
            <div class="kpi-label">Total Event Unik</div>
            <div class="kpi-val"><?= $totalEvents ?></div>
        </div>
        <div class="kpi green">
            <div class="kpi-label">Event Startup</div>
            <div class="kpi-val"><?= $totalStartup ?></div>
        </div>
        <div class="kpi red">
            <div class="kpi-label">Mati Mendadak (Crash)</div>
            <div class="kpi-val"><?= $totalCrash ?></div>
        </div>
    </div>

    <div class="card">
        <h2 style="margin-top:0; font-size:17px;">Ringkasan Aktivitas per PC</h2>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Hostname</th>
                        <th>IP Klien</th>
                        <th>Terakhir Push Log</th>
                        <th>Aktivitas Pertama</th>
                        <th>Aktivitas Terakhir</th>
                        <th>Status Terakhir</th>
                        <th>Crash</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($pcSummary)): ?>
                    <tr><td colspan="7" class="empty">Belum ada data log pada tanggal <?= htmlspecialchars($selectedDate) ?>.</td></tr>
                <?php else: ?>
                    <?php foreach ($pcSummary as $pc): ?>
                    <tr>
                        <td><strong><?= htmlspecialchars($pc['hostname']) ?></strong></td>
                        <td><?= htmlspecialchars($pc['client_ip']) ?></td>
                        <td><?= htmlspecialchars($pc['last_report']) ?></td>
                        <td><?= htmlspecialchars($pc['first_time'] ?? '-') ?></td>
                        <td><?= htmlspecialchars($pc['last_time'] ?? '-') ?></td>
                        <td>
                            <?php if ($pc['last_meta']): ?>
                                <span class="badge" style="color:<?= $pc['last_meta']['color'] ?>; background:<?= $pc['last_meta']['bg'] ?>;">
                                    <?= htmlspecialchars($pc['last_status']) ?>
                                </span>
                            <?php else: ?>-<?php endif; ?>
                        </td>
                        <td>
                            <?php if ($pc['crash_count'] > 0): ?>
                                <span class="badge" style="color:#b91c1c; background:#fee2e2;"><?= $pc['crash_count'] ?></span>
                            <?php else: ?>0<?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <h2 style="margin-top:0; font-size:17px;">Detail Log Event (<?= count($filteredEvents) ?> baris)</h2>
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
                <?php if (empty($filteredEvents)): ?>
                    <tr><td colspan="6" class="empty">Tidak ada event yang cocok dengan filter.</td></tr>
                <?php else: ?>
                    <?php foreach ($filteredEvents as $ev): ?>
                    <tr>
                        <td style="white-space:nowrap;"><?= htmlspecialchars($ev['time']) ?></td>
                        <td><strong><?= htmlspecialchars($ev['hostname']) ?></strong></td>
                        <td><?= htmlspecialchars($ev['ip']) ?></td>
                        <td><code><?= $ev['event_id'] ?></code></td>
                        <td>
                            <span class="badge" style="color:<?= $ev['meta']['color'] ?>; background:<?= $ev['meta']['bg'] ?>;">
                                <?= htmlspecialchars($ev['meta']['label']) ?>
                            </span>
                        </td>
                        <td class="msg"><?= htmlspecialchars(mb_strimwidth($ev['message'], 0, 180, '...')) ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
</body>
</html>