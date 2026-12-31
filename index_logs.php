<?php
date_default_timezone_set('Asia/Jakarta');

// =========================================================================
// KONFIGURASI INTEGRASI GLPI API v2.2 (OAUTH 2.0)
// =========================================================================
// Disarankan: simpan kredensial di file luar folder www (mis. C:/laragon/glpi_config.php)
// lalu aktifkan baris di bawah ini:
// require_once 'C:/laragon/glpi_config.php';

$glpiConfig = [
    'token_url'     => $tokenUrl     ?? 'http://10.10.0.95/api.php/token',
    'api_base_url'  => $apiBaseUrl   ?? 'http://10.10.0.95/api.php/v2.2',
    'client_id'     => $clientId     ?? '7ac1bbd49ca6b0b8177adcbb7f17842b7f2987fcf0561d934bfcd989b7f333cf',
    'client_secret' => $clientSecret ?? '1fc43830adbe6b1ab7f21d815e6bd5475185d4f65d2cfbf75512eac51abe782c',
    'username'      => $username     ?? 'salwa-maganghub',
    'password'      => $password     ?? 'salwa',
    'cache_file'    => __DIR__ . '/cache/glpi_computers.json',
    'cache_ttl'     => 900,   // Cache 15 menit (detik) agar dashboard cepat
    'match_by_ip'   => false, // Ubah ke true jika hostname PC ada yang beda dengan nama di GLPI
    'limit'         => 100,   // Jumlah aset per halaman saat memanggil /Assets/Computer
];

// =========================================================================
// KONFIGURASI DEFAULT AMBANG BATAS PERINGATAN (ALERT) & TAMPILAN
// =========================================================================
$alertDefaults = [
    'max_on_hours'       => 16, // Peringatan jika menyala terus-menerus >= 16 jam tanpa shutdown/sleep
    'min_crash_count'    => 2,  // Peringatan jika crash (Event 41/6008) >= 2 kali pada periode aktif
    'stale_report_days'  => 2,  // Peringatan jika tidak melapor >= 2 hari dari waktu sekarang
    'lookback_log_files' => 30, // Jumlah file log terakhir yang dipindai untuk melacak PC pasif/offline
];

$timelineLimit = 25; // Batas aset agar Timeline 24 jam tetap tampil di mode Harian
$glpiNoneToken = '__NONE__';

$monthNamesId = [
    1  => 'Januari',
    2  => 'Februari',
    3  => 'Maret',
    4  => 'April',
    5  => 'Mei',
    6  => 'Juni',
    7  => 'Juli',
    8  => 'Agustus',
    9  => 'September',
    10 => 'Oktober',
    11 => 'November',
    12 => 'Desember',
];

$logDir          = __DIR__ . '/logs';
$availableDates  = [];
$availableMonths = [];
$availableYears  = [];
$allLogFiles     = [];

if (is_dir($logDir)) {
    $allLogFiles = glob($logDir . '/log_*.jsonl') ?: [];
    rsort($allLogFiles);
    foreach ($allLogFiles as $file) {
        if (preg_match('/log_(\d{4}-\d{2}-\d{2})\.jsonl$/', basename($file), $m)) {
            $availableDates[] = $m[1];
            $availableMonths[substr($m[1], 0, 7)] = true;
            $availableYears[(int)substr($m[1], 0, 4)] = true;
        }
    }
    rsort($availableDates);
    $availableMonths = array_keys($availableMonths);
    rsort($availableMonths);
}

// =========================================================================
// PARAMETER FILTER, TAB, SORTING & PAGINASI
// =========================================================================
$validTabs = ['overview', 'alerts', 'summary', 'events'];
$activeTab = $_GET['tab'] ?? 'overview';
if (!in_array($activeTab, $validTabs, true)) {
    $activeTab = 'overview';
}

$mode = $_GET['mode'] ?? 'daily';
if (!in_array($mode, ['daily', 'weekly', 'monthly'], true)) {
    $mode = 'daily';
}

$todayDate     = date('Y-m-d');
$todayYear     = (int)date('Y');
$todayMonthNum = (int)date('n');

$rawDate      = trim($_GET['date'] ?? '');
$rawMonth     = trim($_GET['month'] ?? '');
$rawMonthNum  = trim($_GET['month_num'] ?? '');
$rawMonthYear = trim($_GET['month_year'] ?? '');

$selectedDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate) ? $rawDate : $todayDate;

// Resolusi Bulan (Januari - Desember) & Tahun untuk mode Bulanan
$selectedYear     = $todayYear;
$selectedMonthNum = $todayMonthNum;

if (
    preg_match('/^\d{1,2}$/', $rawMonthNum)
    && (int)$rawMonthNum >= 1
    && (int)$rawMonthNum <= 12
) {
    $selectedMonthNum = (int)$rawMonthNum;
    if (preg_match('/^\d{4}$/', $rawMonthYear)) {
        $selectedYear = (int)$rawMonthYear;
    }
} elseif (preg_match('/^(\d{4})-(\d{2})$/', $rawMonth, $mm) && (int)$mm[2] >= 1 && (int)$mm[2] <= 12) {
    $selectedYear     = (int)$mm[1];
    $selectedMonthNum = (int)$mm[2];
}
$selectedMonth = sprintf('%04d-%02d', $selectedYear, $selectedMonthNum);

$dateOptions = $availableDates;
foreach ([$selectedDate, $todayDate] as $dOpt) {
    if (!in_array($dOpt, $dateOptions, true)) {
        $dateOptions[] = $dOpt;
    }
}
rsort($dateOptions);

$availableYears[$todayYear]    = true;
$availableYears[$selectedYear] = true;
$yearOptions = array_keys($availableYears);
rsort($yearOptions);

$selectedHost        = trim($_GET['host'] ?? ''); // Hanya untuk drill-down saat klik nama PC di tabel/alert/top 10
$selectedLocation    = trim($_GET['location'] ?? '');
$selectedGroup       = trim($_GET['group'] ?? '');
$selectedUser        = trim($_GET['user'] ?? '');
$selectedCat         = $_GET['cat'] ?? '';
$selectedAlertFilter = $_GET['alert_filter'] ?? '';
$validAlertFilters   = ['', 'any', 'danger', 'long_uptime', 'frequent_crash', 'stale_report', 'normal'];
if (!in_array($selectedAlertFilter, $validAlertFilters, true)) {
    $selectedAlertFilter = '';
}

$selectedLastState = $_GET['last_state'] ?? '';
if (!in_array($selectedLastState, ['', 'on', 'sleep', 'off', 'crash', 'other'], true)) {
    $selectedLastState = '';
}

$selectedOnBucket = $_GET['on_bucket'] ?? '';
if (!in_array($selectedOnBucket, ['', 'b0', 'b1', 'b2', 'b3', 'b4'], true)) {
    $selectedOnBucket = '';
}

$selectedAlertType = $_GET['alert_type'] ?? '';
if (!in_array($selectedAlertType, ['', 'frequent_crash', 'long_uptime', 'stale_report'], true)) {
    $selectedAlertType = '';
}

$showAll24h       = ($mode === 'daily') && isset($_GET['all24h']) && $_GET['all24h'] === '1';
$exportType       = $_GET['export'] ?? '';
$forceRefreshGlpi = isset($_GET['refresh_glpi']) && $_GET['refresh_glpi'] === '1';

// Default Detail Log Event: 1 Hari (24 Jam) agar aman untuk ribuan aset
$evRange = $_GET['ev_range'] ?? '1d';
if (!in_array($evRange, ['12h', '1d', '1w', '1m', 'period', 'all'], true)) {
    $evRange = '1d';
}
$showRawDup = isset($_GET['raw_dup']) && $_GET['raw_dup'] === '1';

// Pencarian cepat, sorting & paginasi Rekap Aset
$perPageOptions = [25, 50, 100, 200];

$pcQuery = trim($_GET['pc_q'] ?? '');
$pcSort  = $_GET['pc_sort'] ?? 'alerts';
$validPcSorts = [
    'hostname', 'ip', 'user', 'location', 'group', 'alerts',
    'days', 'on_sec', 'max_on', 'sleep_sec', 'off_sec', 'on_pct',
    'last_time', 'crash', 'last_report',
];
if (!in_array($pcSort, $validPcSorts, true)) {
    $pcSort = 'alerts';
}
$pcDir  = strtolower($_GET['pc_dir'] ?? ($pcSort === 'hostname' ? 'asc' : 'desc')) === 'asc' ? 'asc' : 'desc';
$pcPer  = isset($_GET['pc_per']) && in_array((int)$_GET['pc_per'], $perPageOptions, true) ? (int)$_GET['pc_per'] : 50;
$pcPage = max(1, (int)($_GET['pc_page'] ?? 1));

// Pencarian cepat, sorting & paginasi Detail Log Event
$evQuery = trim($_GET['ev_q'] ?? '');
$evSort  = $_GET['ev_sort'] ?? 'time';
$validEvSorts = ['time', 'hostname', 'ip', 'user', 'location', 'group', 'event_id', 'status', 'message'];
if (!in_array($evSort, $validEvSorts, true)) {
    $evSort = 'time';
}
$evDir  = strtolower($_GET['ev_dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
$evPer  = isset($_GET['ev_per']) && in_array((int)$_GET['ev_per'], $perPageOptions, true) ? (int)$_GET['ev_per'] : 50;
$evPage = max(1, (int)($_GET['ev_page'] ?? 1));

// Paginasi Alert Center
$alPer  = isset($_GET['al_per']) && in_array((int)$_GET['al_per'], $perPageOptions, true) ? (int)$_GET['al_per'] : 25;
$alPage = max(1, (int)($_GET['al_page'] ?? 1));

// Ambang batas peringatan
$maxOnHours      = isset($_GET['alert_on']) && is_numeric($_GET['alert_on'])
    ? max(1, min(720, (int)$_GET['alert_on']))
    : $alertDefaults['max_on_hours'];
$minCrashCount   = isset($_GET['alert_crash']) && is_numeric($_GET['alert_crash'])
    ? max(1, min(100, (int)$_GET['alert_crash']))
    : $alertDefaults['min_crash_count'];
$staleReportDays = isset($_GET['alert_stale']) && is_numeric($_GET['alert_stale'])
    ? max(1, min(90, (int)$_GET['alert_stale']))
    : $alertDefaults['stale_report_days'];

// Hitung jumlah filter lanjutan yang aktif untuk badge toggle
$advActiveCount = 0;
if ($selectedGroup !== '') $advActiveCount++;
if ($selectedAlertFilter !== '') $advActiveCount++;
if ($selectedCat !== '') $advActiveCount++;
if ($showAll24h) $advActiveCount++;
if (
    $maxOnHours !== $alertDefaults['max_on_hours']
    || $minCrashCount !== $alertDefaults['min_crash_count']
    || $staleReportDays !== $alertDefaults['stale_report_days']
) {
    $advActiveCount++;
}

// =========================================================================
// HELPER FUNCTIONS
// =========================================================================
function e(string $val): string {
    return htmlspecialchars($val, ENT_QUOTES, 'UTF-8');
}

function compareIp(string $a, string $b): int {
    $la = ip2long($a);
    $lb = ip2long($b);
    if ($la !== false && $lb !== false) {
        return $la <=> $lb;
    }
    if ($la !== false) return 1;
    if ($lb !== false) return -1;
    return strnatcasecmp($a, $b);
}

function splitMultiValue(string $raw): array {
    $raw = trim($raw);
    if ($raw === '' || $raw === '-') {
        return [];
    }
    $parts = array_map('trim', explode(',', $raw));
    $parts = array_filter($parts, fn($p) => $p !== '' && $p !== '-');
    return array_values(array_unique($parts));
}

function matchesGlpiFilter(string $actual, string $filter, bool $isMulti = false, string $noneToken = '__NONE__'): bool {
    if ($filter === '') return true;
    $actualTrim = trim($actual);
    if ($filter === $noneToken) {
        return $actualTrim === '' || $actualTrim === '-';
    }
    if ($actualTrim === '' || $actualTrim === '-') return false;
    if (!$isMulti) {
        return strcasecmp($actualTrim, $filter) === 0;
    }
    foreach (splitMultiValue($actualTrim) as $item) {
        if (strcasecmp($item, $filter) === 0) {
            return true;
        }
    }
    return false;
}

/**
 * Filter User mendukung ketik sebagian nama (case-insensitive) dan "(Tanpa User)".
 */
function matchesUserFilter(string $actual, string $filter, string $noneToken = '__NONE__'): bool {
    $filterTrim = trim($filter);
    if ($filterTrim === '') return true;

    $actualTrim = trim($actual);
    if (
        $filterTrim === $noneToken
        || strcasecmp($filterTrim, '(Tanpa User)') === 0
        || $filterTrim === '-'
    ) {
        return $actualTrim === '' || $actualTrim === '-';
    }

    if ($actualTrim === '' || $actualTrim === '-') return false;
    return stripos($actualTrim, $filterTrim) !== false;
}

function matchesGlpiAndHost(string $hostname, array $glpiInfo, array $criteria): bool {
    if ($criteria['host'] !== '' && strcasecmp($hostname, $criteria['host']) !== 0) return false;
    if (!matchesGlpiFilter($glpiInfo['location'] ?? '-', $criteria['location'], false, $criteria['none_token'])) return false;
    if (!matchesGlpiFilter($glpiInfo['group'] ?? '-', $criteria['group'], true, $criteria['none_token'])) return false;
    if (!matchesUserFilter($glpiInfo['user'] ?? '-', $criteria['user'], $criteria['none_token'])) return false;
    return true;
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

function renderSortHeader(
    string $label,
    string $colKey,
    string $currentSort,
    string $currentDir,
    string $sortParam,
    string $dirParam,
    string $pageParam,
    string $tabName,
    string $extraClass = ''
): string {
    $isActive = ($currentSort === $colKey);
    $nextDir  = ($isActive && $currentDir === 'asc') ? 'desc' : 'asc';
    $arrow    = $isActive ? ($currentDir === 'asc' ? '&#9650;' : '&#9660;') : '&#8693;';
    $url      = buildQueryUrl([
        'tab'          => $tabName,
        $sortParam     => $colKey,
        $dirParam      => $nextDir,
        $pageParam     => 1,
        'export'       => null,
        'refresh_glpi' => null,
    ]);
    $cls   = trim('sort-link ' . ($isActive ? 'sort-active' : ''));
    $thCls = $extraClass !== '' ? ' class="' . e($extraClass) . '"' : '';
    return '<th' . $thCls . '><a class="' . e($cls) . '" href="' . e($url) . '">'
        . e($label) . ' <span class="sort-arrow">' . $arrow . '</span></a></th>';
}

function renderPagination(
    int $currentPage,
    int $totalPages,
    int $totalItems,
    int $perPage,
    string $pageParam,
    string $tabName
): string {
    if ($totalItems === 0) return '';
    $startItem = (($currentPage - 1) * $perPage) + 1;
    $endItem   = min($totalItems, $currentPage * $perPage);

    $html  = '<div class="pagination-bar">';
    $html .= '<div class="pagination-info">Menampilkan <strong>' . number_format($startItem, 0, ',', '.')
        . '–' . number_format($endItem, 0, ',', '.') . '</strong> dari <strong>'
        . number_format($totalItems, 0, ',', '.') . '</strong> data</div>';

    if ($totalPages > 1) {
        $html .= '<div class="pagination-links">';
        if ($currentPage > 1) {
            $prevUrl = buildQueryUrl(['tab' => $tabName, $pageParam => $currentPage - 1, 'export' => null, 'refresh_glpi' => null]);
            $html .= '<a class="page-btn" href="' . e($prevUrl) . '">&laquo; Prev</a>';
        } else {
            $html .= '<span class="page-btn disabled">&laquo; Prev</span>';
        }

        $pages = [1];
        for ($p = max(2, $currentPage - 2); $p <= min($totalPages - 1, $currentPage + 2); $p++) {
            $pages[] = $p;
        }
        if ($totalPages > 1) {
            $pages[] = $totalPages;
        }
        $pages = array_values(array_unique($pages));
        sort($pages);

        $last = 0;
        foreach ($pages as $p) {
            if ($last > 0 && $p - $last > 1) {
                $html .= '<span class="page-ellipsis">&hellip;</span>';
            }
            if ($p === $currentPage) {
                $html .= '<span class="page-btn active">' . $p . '</span>';
            } else {
                $url   = buildQueryUrl(['tab' => $tabName, $pageParam => $p, 'export' => null, 'refresh_glpi' => null]);
                $html .= '<a class="page-btn" href="' . e($url) . '">' . $p . '</a>';
            }
            $last = $p;
        }

        if ($currentPage < $totalPages) {
            $nextUrl = buildQueryUrl(['tab' => $tabName, $pageParam => $currentPage + 1, 'export' => null, 'refresh_glpi' => null]);
            $html .= '<a class="page-btn" href="' . e($nextUrl) . '">Next &raquo;</a>';
        } else {
            $html .= '<span class="page-btn disabled">Next &raquo;</span>';
        }
        $html .= '</div>';
    }

    $html .= '</div>';
    return $html;
}

// =========================================================================
// HELPER INTEGRASI GLPI API v2.2
// =========================================================================
function getGlpiToken(string $url, string $clientId, string $clientSecret, string $username, string $password, ?string &$error = null): ?string {
    $error = null;
    if (!function_exists('curl_init')) {
        $error = 'Ekstensi PHP cURL belum aktif.';
        return null;
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode([
            'grant_type'    => 'password',
            'client_id'     => $clientId,
            'client_secret' => $clientSecret,
            'username'      => $username,
            'password'      => $password,
            'scope'         => 'api',
        ]),
    ]);

    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($response === false) {
        $error = 'Gagal menghubungi token URL GLPI: ' . $curlErr;
        return null;
    }

    $data = json_decode($response, true);
    if ($httpCode < 200 || $httpCode >= 300 || empty($data['access_token'])) {
        $detail = is_array($data) ? ($data['error_description'] ?? $data['error'] ?? $data['detail'] ?? '') : '';
        $error  = "Autentikasi OAuth GLPI gagal (HTTP {$httpCode})" . ($detail !== '' ? ": {$detail}" : '.');
        return null;
    }

    return $data['access_token'];
}

function getGlpiData(string $endpointUrl, string $token, int &$httpCode = 0, ?string &$error = null): ?array {
    $httpCode = 0;
    $error    = null;

    $ch = curl_init($endpointUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $token,
            'Accept: application/json',
        ],
    ]);

    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($response === false) {
        $error = 'Gagal menghubungi endpoint GLPI: ' . $curlErr;
        return null;
    }

    $data = json_decode($response, true);
    if (!is_array($data)) {
        $error = "Respons GLPI bukan JSON valid (HTTP {$httpCode}).";
        return null;
    }

    if ($httpCode < 200 || $httpCode >= 300) {
        $detail = $data['detail'] ?? $data['title'] ?? $data['message'] ?? '';
        $error  = "Request GLPI gagal (HTTP {$httpCode})" . ($detail !== '' ? ": {$detail}" : '.');
        return null;
    }

    return $data;
}

function formatGlpiValue($value): string {
    if (is_null($value) || $value === '' || $value === 0 || $value === '0') {
        return '-';
    }
    if (is_bool($value)) {
        return $value ? 'Yes' : 'No';
    }
    if (is_array($value)) {
        if (isset($value['completename']) && trim((string)$value['completename']) !== '') {
            return trim((string)$value['completename']);
        }
        $fullName = trim((string)($value['firstname'] ?? '') . ' ' . (string)($value['realname'] ?? ''));
        if ($fullName !== '') {
            return $fullName;
        }
        if (isset($value['name']) && trim((string)$value['name']) !== '') {
            return trim((string)$value['name']);
        }
        if (isset($value['address']) && trim((string)$value['address']) !== '') {
            return trim((string)$value['address']);
        }
        if (array_values($value) === $value) {
            $items = [];
            foreach ($value as $sub) {
                $formatted = is_array($sub) ? formatGlpiValue($sub) : trim((string)$sub);
                if ($formatted !== '' && $formatted !== '-') {
                    $items[] = $formatted;
                }
            }
            $items = array_values(array_unique($items));
            return !empty($items) ? implode(', ', $items) : '-';
        }
        return '-';
    }

    $text = trim((string)$value);
    return $text !== '' ? $text : '-';
}

function pickGlpiField(array $computer, array $candidateKeys): string {
    foreach ($candidateKeys as $key) {
        if (!array_key_exists($key, $computer)) continue;
        $formatted = formatGlpiValue($computer[$key]);
        if ($formatted !== '-') return $formatted;
    }
    return '-';
}

function extractDirectIpsFromComputer(array $computer): array {
    $ips = [];
    foreach (['ip', 'ipaddress', 'ipaddresses'] as $key) {
        if (empty($computer[$key])) continue;
        $val = $computer[$key];
        if (is_string($val)) {
            $addr = trim($val);
            if ($addr !== '' && $addr !== '127.0.0.1' && $addr !== '::1') {
                $ips[] = $addr;
            }
        } elseif (is_array($val)) {
            foreach ($val as $item) {
                $addr = is_array($item) ? trim((string)($item['name'] ?? $item['address'] ?? '')) : trim((string)$item);
                if ($addr !== '' && $addr !== '127.0.0.1' && $addr !== '::1') {
                    $ips[] = $addr;
                }
            }
        }
    }
    return array_values(array_unique($ips));
}

function getComputerIps(string $apiBaseUrl, $computerId, string $token): array {
    $ports = getGlpiData(rtrim($apiBaseUrl, '/') . "/Assets/Computer/{$computerId}/NetworkPort", $token);
    $ips   = [];

    if (!empty($ports) && is_array($ports)) {
        foreach ($ports as $port) {
            if (!is_array($port)) continue;
            if (!empty($port['ipaddresses']) && is_array($port['ipaddresses'])) {
                foreach ($port['ipaddresses'] as $ip) {
                    $addr = is_array($ip) ? trim((string)($ip['name'] ?? $ip['address'] ?? '')) : trim((string)$ip);
                    if ($addr !== '' && $addr !== '127.0.0.1' && $addr !== '::1') {
                        $ips[] = $addr;
                    }
                }
            } elseif (!empty($port['ip'])) {
                $addr = trim((string)$port['ip']);
                if ($addr !== '' && $addr !== '127.0.0.1' && $addr !== '::1') {
                    $ips[] = $addr;
                }
            }
        }
    }

    return array_values(array_unique($ips));
}

function loadGlpiComputerMap(array $config, bool $forceRefresh = false): array {
    $emptyMap  = ['by_host' => [], 'by_short' => [], 'by_ip' => [], 'ip_to_host' => []];
    $cacheFile = (string)($config['cache_file'] ?? (__DIR__ . '/cache/glpi_computers.json'));
    $cacheTtl  = max(60, (int)($config['cache_ttl'] ?? 900));

    $cacheDir = dirname($cacheFile);
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0755, true);
    }
    $normCacheDir = rtrim(str_replace('\\', '/', $cacheDir), '/') . '/';
    $normAppDir   = rtrim(str_replace('\\', '/', __DIR__), '/') . '/';
    if (stripos($normCacheDir, $normAppDir) === 0) {
        $htaccessFile = $cacheDir . '/.htaccess';
        if (!is_file($htaccessFile)) {
            $htaccessContent = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n";
            @file_put_contents($htaccessFile, $htaccessContent);
        }
    }

    $cachedData = null;
    if (is_file($cacheFile)) {
        $rawCache = @file_get_contents($cacheFile);
        $decoded  = $rawCache !== false ? json_decode($rawCache, true) : null;
        if (is_array($decoded) && isset($decoded['map']) && is_array($decoded['map'])) {
            $cachedData = $decoded;
        }
    }

    if (!$forceRefresh && $cachedData !== null) {
        $updatedTs = (int)($cachedData['updated_ts'] ?? 0);
        if ($updatedTs > 0 && (time() - $updatedTs) < $cacheTtl) {
            return [
                'ok'         => true,
                'source'     => 'cache',
                'message'    => 'Data dari cache (' . ($cachedData['updated_at'] ?? '-') . ')',
                'count'      => (int)($cachedData['count'] ?? 0),
                'updated_at' => $cachedData['updated_at'] ?? null,
                'map'        => array_merge($emptyMap, $cachedData['map']),
            ];
        }
    }

    $required = ['token_url', 'api_base_url', 'client_id', 'client_secret', 'username', 'password'];
    foreach ($required as $reqKey) {
        if (trim((string)($config[$reqKey] ?? '')) === '') {
            if ($cachedData !== null) {
                return [
                    'ok'         => true,
                    'source'     => 'stale_cache',
                    'message'    => 'Kredensial GLPI kosong; memakai cache lama (' . ($cachedData['updated_at'] ?? '-') . ')',
                    'count'      => (int)($cachedData['count'] ?? 0),
                    'updated_at' => $cachedData['updated_at'] ?? null,
                    'map'        => array_merge($emptyMap, $cachedData['map']),
                ];
            }
            return [
                'ok'         => false,
                'source'     => 'unconfigured',
                'message'    => 'Kredensial OAuth GLPI belum diisi di $glpiConfig.',
                'count'      => 0,
                'updated_at' => null,
                'map'        => $emptyMap,
            ];
        }
    }

    $tokenErr = null;
    $token    = getGlpiToken(
        (string)$config['token_url'],
        (string)$config['client_id'],
        (string)$config['client_secret'],
        (string)$config['username'],
        (string)$config['password'],
        $tokenErr
    );

    if (!$token) {
        if ($cachedData !== null) {
            return [
                'ok'         => true,
                'source'     => 'stale_cache',
                'message'    => ($tokenErr ?? 'Auth GLPI gagal') . ' — memakai cache lama (' . ($cachedData['updated_at'] ?? '-') . ')',
                'count'      => (int)($cachedData['count'] ?? 0),
                'updated_at' => $cachedData['updated_at'] ?? null,
                'map'        => array_merge($emptyMap, $cachedData['map']),
            ];
        }
        return [
            'ok'         => false,
            'source'     => 'error',
            'message'    => $tokenErr ?? 'Autentikasi GLPI gagal.',
            'count'      => 0,
            'updated_at' => null,
            'map'        => $emptyMap,
        ];
    }

    $apiBaseUrl   = rtrim((string)$config['api_base_url'], '/');
    $limit        = max(10, min(500, (int)($config['limit'] ?? 100)));
    $maxPages     = max(1, min(500, (int)($config['max_pages'] ?? 100)));
    $matchByIp    = !empty($config['match_by_ip']);
    $start        = 0;
    $seenIds      = [];
    $allComputers = [];

    for ($page = 0; $page < $maxPages; $page++) {
        $query    = $page === 0 ? "limit={$limit}" : "start={$start}&limit={$limit}";
        $httpCode = 0;
        $dataErr  = null;
        $resp     = getGlpiData($apiBaseUrl . "/Assets/Computer?{$query}", $token, $httpCode, $dataErr);

        if (!is_array($resp)) {
            if ($page === 0) {
                if ($cachedData !== null) {
                    return [
                        'ok'         => true,
                        'source'     => 'stale_cache',
                        'message'    => ($dataErr ?? 'Gagal mengambil komputer') . ' — memakai cache lama (' . ($cachedData['updated_at'] ?? '-') . ')',
                        'count'      => (int)($cachedData['count'] ?? 0),
                        'updated_at' => $cachedData['updated_at'] ?? null,
                        'map'        => array_merge($emptyMap, $cachedData['map']),
                    ];
                }
                return [
                    'ok'         => false,
                    'source'     => 'error',
                    'message'    => $dataErr ?? 'Gagal mengambil daftar komputer dari GLPI.',
                    'count'      => 0,
                    'updated_at' => null,
                    'map'        => $emptyMap,
                ];
            }
            break;
        }

        $batch = (isset($resp['data']) && is_array($resp['data'])) ? $resp['data'] : $resp;
        if (empty($batch) || !isset($batch[0]) || !is_array($batch[0])) {
            break;
        }

        $added = 0;
        foreach ($batch as $item) {
            if (!is_array($item)) continue;
            $id = $item['id'] ?? null;
            if ($id !== null) {
                if (isset($seenIds[$id])) continue;
                $seenIds[$id] = true;
            }
            $allComputers[] = $item;
            $added++;
        }

        if ($added === 0 || count($batch) < $limit) {
            break;
        }
        $start += $limit;
    }

    $map = $emptyMap;
    foreach ($allComputers as $comp) {
        $name    = trim((string)($comp['name'] ?? ''));
        $hostKey = $name !== '' ? strtoupper($name) : '';
        $info    = [
            'name'     => $name !== '' ? $name : '-',
            'user'     => pickGlpiField($comp, ['user', 'users_id', 'contact']),
            'location' => pickGlpiField($comp, ['location', 'locations_id']),
            'group'    => pickGlpiField($comp, ['groups', 'group', 'groups_id']),
        ];

        if ($hostKey !== '') {
            $map['by_host'][$hostKey] = $info;
            $shortKey = strtoupper(trim(explode('.', $name)[0]));
            if ($shortKey !== '' && !isset($map['by_short'][$shortKey])) {
                $map['by_short'][$shortKey] = $info;
            }
        }

        $ips = extractDirectIpsFromComputer($comp);
        if (empty($ips) && $matchByIp && isset($comp['id'])) {
            $ips = getComputerIps($apiBaseUrl, $comp['id'], $token);
        }
        foreach ($ips as $ip) {
            $ipKey = trim((string)$ip);
            if ($ipKey !== '' && !isset($map['by_ip'][$ipKey])) {
                $map['by_ip'][$ipKey] = $info;
                if ($hostKey !== '') {
                    $map['ip_to_host'][$ipKey] = $hostKey;
                }
            }
        }
    }

    $updatedAt = date('Y-m-d H:i:s');
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0755, true);
    }
    @file_put_contents($cacheFile, json_encode([
        'updated_ts' => time(),
        'updated_at' => $updatedAt,
        'count'      => count($allComputers),
        'map'        => $map,
    ], JSON_UNESCAPED_UNICODE));

    return [
        'ok'         => true,
        'source'     => 'live',
        'message'    => 'Tersinkron langsung dari GLPI (' . $updatedAt . ')',
        'count'      => count($allComputers),
        'updated_at' => $updatedAt,
        'map'        => $map,
    ];
}

function buildGlpiShortIndex(array $glpiMap): array {
    $shortToHost = [];
    foreach (array_keys($glpiMap['by_host'] ?? []) as $hostKey) {
        $shortKey = strtoupper(trim(explode('.', (string)$hostKey)[0]));
        if ($shortKey !== '' && !isset($shortToHost[$shortKey])) {
            $shortToHost[$shortKey] = (string)$hostKey;
        }
    }
    return $shortToHost;
}

function resolveGlpiComputer(string $hostname, string $ip, array $glpiMap, array $shortToHost): array {
    $default  = ['user' => '-', 'location' => '-', 'group' => '-'];
    $byHost   = $glpiMap['by_host'] ?? [];
    $byShort  = $glpiMap['by_short'] ?? [];
    $byIp     = $glpiMap['by_ip'] ?? [];
    $ipToHost = $glpiMap['ip_to_host'] ?? [];

    $hostKey = strtoupper(trim($hostname));
    if ($hostKey !== '' && isset($byHost[$hostKey])) {
        return ['key' => $hostKey, 'info' => $byHost[$hostKey]];
    }

    $shortKey = strtoupper(trim(explode('.', $hostname)[0]));
    if ($shortKey !== '' && isset($byShort[$shortKey])) {
        $canonKey = $shortToHost[$shortKey] ?? null;
        return ['key' => $canonKey, 'info' => $byShort[$shortKey]];
    }

    $ipKey = trim($ip);
    if ($ipKey !== '' && $ipKey !== '-' && isset($byIp[$ipKey])) {
        $canonKey = $ipToHost[$ipKey] ?? null;
        return ['key' => $canonKey, 'info' => $byIp[$ipKey]];
    }

    return ['key' => null, 'info' => $default];
}

function mapEvent(int $id, string $provider = ''): array {
    if ($id === 1 && stripos($provider, 'Power-Troubleshooter') !== false) {
        return ['label' => 'Wake (Power-Troubleshooter)', 'cat' => 'wake', 'color' => '#0284c7', 'bg' => '#e0f2fe'];
    }

    $map = [
        12   => ['label' => 'OS Startup',           'cat' => 'startup',   'color' => '#16a34a', 'bg' => '#dcfce7'],
        6005 => ['label' => 'EventLog Start',       'cat' => 'startup',   'color' => '#15803d', 'bg' => '#dcfce7'],
        13   => ['label' => 'OS Shutdown',          'cat' => 'shutdown',  'color' => '#475569', 'bg' => '#e2e8f0'],
        6006 => ['label' => 'EventLog Stop',        'cat' => 'shutdown',  'color' => '#475569', 'bg' => '#e2e8f0'],
        1074 => ['label' => 'Shutdown/Restart',     'cat' => 'shutdown',  'color' => '#334155', 'bg' => '#e2e8f0'],
        42   => ['label' => 'Sleep',                'cat' => 'sleep',     'color' => '#b45309', 'bg' => '#fef3c7'],
        506  => ['label' => 'Modern Standby',       'cat' => 'sleep',     'color' => '#b45309', 'bg' => '#fef3c7'],
        107  => ['label' => 'Wake from Sleep',      'cat' => 'wake',      'color' => '#0369a1', 'bg' => '#e0f2fe'],
        507  => ['label' => 'Exit Standby',         'cat' => 'wake',      'color' => '#0369a1', 'bg' => '#e0f2fe'],
        41   => ['label' => 'Kernel-Power Crash',   'cat' => 'crash',     'color' => '#b91c1c', 'bg' => '#fee2e2'],
        6008 => ['label' => 'Unexpected Shutdown',  'cat' => 'crash',     'color' => '#b91c1c', 'bg' => '#fee2e2'],
        6013 => ['label' => 'Uptime Harian',        'cat' => 'uptime',    'color' => '#0f766e', 'bg' => '#ccfbf1'],
        9000 => ['label' => 'PC Aktif (Heartbeat)', 'cat' => 'heartbeat', 'color' => '#4f46e5', 'bg' => '#e0e7ff'],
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

function classifyLastState(array $pc): string {
    $cat = $pc['last_meta']['cat'] ?? '';
    if ($cat === 'startup' || $cat === 'wake' || $cat === 'uptime' || $cat === 'heartbeat') return 'on';
    if ($cat === 'sleep') return 'sleep';
    if ($cat === 'shutdown') return 'off';
    if ($cat === 'crash') return 'crash';
    return 'other';
}

function classifyOnBucket(array $pc): string {
    $pcTotalSec = (float)$pc['on_sec'] + (float)$pc['sleep_sec'] + (float)$pc['off_sec'];
    $onPct      = $pcTotalSec > 0 ? (($pc['on_sec'] / $pcTotalSec) * 100.0) : 0.0;
    if ($pc['on_sec'] <= 0 || $onPct <= 0.0) return 'b0';
    if ($onPct <= 25.0) return 'b1';
    if ($onPct <= 50.0) return 'b2';
    if ($onPct <= 75.0) return 'b3';
    return 'b4';
}

function formatDuration(int $seconds): string {
    if ($seconds <= 0) return '0m';
    $hours = intdiv($seconds, 3600);
    $mins  = intdiv($seconds % 3600, 60);
    if ($hours > 0 && $mins > 0) return "{$hours}j {$mins}m";
    if ($hours > 0) return "{$hours}j";
    return "{$mins}m";
}

function formatDurationLarge(float $seconds): string {
    if ($seconds <= 0) return '0m';
    $totalMins = (int)floor($seconds / 60);
    $hours     = intdiv($totalMins, 60);
    $mins      = $totalMins % 60;
    $hoursFmt  = number_format($hours, 0, ',', '.');
    if ($hours > 0 && $mins > 0) return "{$hoursFmt}j {$mins}m";
    if ($hours > 0) return "{$hoursFmt}j";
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

function formatTop10Subtitle(string $location, string $user, string $ip = '-'): string {
    $parts = array_filter(
        [$location, $user],
        fn($v) => trim($v) !== '' && trim($v) !== '-'
    );
    if (!empty($parts)) {
        return implode(' · ', $parts);
    }
    return 'Belum ada data GLPI' . ($ip !== '' && $ip !== '-' ? " (IP: {$ip})" : '');
}

function sanitizeSpreadsheetText(string $value): string {
    if ($value !== '' && preg_match('/^[=+@\t\r]|^-.+/', $value)) {
        return "'" . $value;
    }
    return $value;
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

// =========================================================================
// PEMBACAAN LOG STREAMING + HEARTBEAT HARIAN (EVENT ID 9000)
// =========================================================================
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

function loadEventsFromFiles(
    array $files,
    ?int $startTs = null,
    ?int $endTs = null,
    bool $includeDuplicates = false,
    ?callable $enrichAndFilter = null
): array {
    $events     = [];
    $seen       = [];
    $heartbeats = [];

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
            $recv = trim((string)($row['received_at'] ?? ''));

            // Kumpulkan Heartbeat harian (1x per PC per tanggal received_at)
            if ($recv !== '') {
                $recvTs = strtotime($recv);
                if ($recvTs !== false) {
                    $inRange = true;
                    if ($startTs !== null && $recvTs < $startTs) $inRange = false;
                    if ($endTs !== null && $recvTs > $endTs) $inRange = false;

                    if ($inRange) {
                        $recvDate   = substr($recv, 0, 10);
                        $hbGroupKey = $host . '|' . $recvDate;
                        if (!isset($heartbeats[$hbGroupKey])) {
                            $heartbeats[$hbGroupKey] = [
                                'hostname'   => $host,
                                'ip'         => $ip,
                                'first_recv' => $recv,
                                'last_recv'  => $recv,
                                'push_count' => 1,
                            ];
                        } else {
                            $heartbeats[$hbGroupKey]['push_count']++;
                            if ($recv < $heartbeats[$hbGroupKey]['first_recv']) {
                                $heartbeats[$hbGroupKey]['first_recv'] = $recv;
                            }
                            if ($recv > $heartbeats[$hbGroupKey]['last_recv']) {
                                $heartbeats[$hbGroupKey]['last_recv'] = $recv;
                                $heartbeats[$hbGroupKey]['ip']        = $ip;
                            }
                        }
                    }
                }
            }

            foreach (($row['events'] ?? []) as $ev) {
                $time = $ev['time'] ?? '';
                if ($startTs !== null || $endTs !== null) {
                    $ts = strtotime($time);
                    if ($ts === false) continue;
                    if ($startTs !== null && $ts < $startTs) continue;
                    if ($endTs !== null && $ts > $endTs) continue;
                }

                $id       = (int)($ev['event_id'] ?? 0);
                $provider = (string)($ev['provider'] ?? '-');
                $item     = [
                    'hostname' => $host,
                    'ip'       => $ip,
                    'time'     => $time,
                    'event_id' => $id,
                    'provider' => $provider,
                    'message'  => $ev['message'] ?? '',
                    'meta'     => mapEvent($id, $provider),
                ];

                if ($enrichAndFilter !== null) {
                    $item = $enrichAndFilter($item);
                    if ($item === null) continue;
                }

                if (!$includeDuplicates) {
                    $key = $host . '|' . $time . '|' . $id;
                    if (isset($seen[$key])) continue;
                    $seen[$key] = true;
                }

                $events[] = $item;
            }
        }
        fclose($fp);
    }

    // Tambahkan 1 baris Heartbeat (Event ID 9000) per PC per hari
    foreach ($heartbeats as $hb) {
        $hbItem = [
            'hostname' => $hb['hostname'],
            'ip'       => $hb['ip'],
            'time'     => $hb['first_recv'],
            'event_id' => 9000,
            'provider' => 'Monitoring-Heartbeat',
            'message'  => sprintf(
                'PC terpantau aktif sejak %s (total %dx push hari ini, terakhir %s).',
                $hb['first_recv'],
                $hb['push_count'],
                $hb['last_recv']
            ),
            'meta'     => mapEvent(9000, 'Monitoring-Heartbeat'),
        ];

        if ($enrichAndFilter !== null) {
            $hbItem = $enrichAndFilter($hbItem);
            if ($hbItem === null) continue;
        }

        $events[] = $hbItem;
    }

    return $events;
}

function processSingleDay(string $date, string $logDir, bool $showAll24h = false, bool $keepEvents = false): array {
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

    $seenCountKeys = [];
    $uniqueEvents  = [];
    $allEventsRaw  = [];
    $pcData        = [];

    $fp = fopen($targetFile, 'r');
    if ($fp) {
        while (($line = fgets($fp)) !== false) {
            $line = trim($line);
            if ($line === '') continue;

            $row = json_decode($line, true);
            if (!$row || empty($row['hostname'])) continue;

            $host = $row['hostname'];
            $ip   = $row['client_ip'] ?? '-';
            $recv = trim((string)($row['received_at'] ?? '-'));

            if (!isset($pcData[$host])) {
                $pcData[$host] = [
                    'hostname'     => $host,
                    'client_ip'    => $ip,
                    'first_report' => (strpos($recv, $date) === 0) ? $recv : null,
                    'last_report'  => $recv,
                    'push_count'   => 1,
                    'first_time'   => null,
                    'last_time'    => null,
                    'last_status'  => '-',
                    'last_meta'    => null,
                    'crash_count'  => 0,
                    'event_count'  => 0,
                    'on_sec'       => 0,
                    'sleep_sec'    => 0,
                    'off_sec'      => 0,
                    'segments'     => [],
                ];
            } else {
                $pcData[$host]['push_count']++;
                if (strpos($recv, $date) === 0) {
                    if ($pcData[$host]['first_report'] === null || $recv < $pcData[$host]['first_report']) {
                        $pcData[$host]['first_report'] = $recv;
                    }
                }
                if ($recv > $pcData[$host]['last_report']) {
                    $pcData[$host]['last_report'] = $recv;
                    $pcData[$host]['client_ip']   = $ip;
                }
            }

            foreach (($row['events'] ?? []) as $ev) {
                $time     = $ev['time'] ?? '';
                $id       = (int)($ev['event_id'] ?? 0);
                $provider = (string)($ev['provider'] ?? '-');
                $meta     = mapEvent($id, $provider);
                $key      = $host . '|' . $time . '|' . $id;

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

                if (isset($seenCountKeys[$key])) continue;
                $seenCountKeys[$key] = true;

                $pcData[$host]['event_count']++;
                if ($meta['cat'] === 'crash') {
                    $pcData[$host]['crash_count']++;
                }
                if ($pcData[$host]['first_time'] === null || $time < $pcData[$host]['first_time']) {
                    $pcData[$host]['first_time'] = $time;
                }

                // Prioritaskan event daya asli untuk Status Terakhir
                $isHeartbeat    = ($meta['cat'] === 'heartbeat');
                $curIsHeartbeat = ($pcData[$host]['last_meta'] !== null && $pcData[$host]['last_meta']['cat'] === 'heartbeat');
                if (!$isHeartbeat) {
                    if ($pcData[$host]['last_time'] === null || $curIsHeartbeat || $time > $pcData[$host]['last_time']) {
                        $pcData[$host]['last_time']   = $time;
                        $pcData[$host]['last_status'] = $meta['label'];
                        $pcData[$host]['last_meta']   = $meta;
                    }
                } elseif ($pcData[$host]['last_meta'] === null) {
                    $pcData[$host]['last_time']   = $time;
                    $pcData[$host]['last_status'] = $meta['label'];
                    $pcData[$host]['last_meta']   = $meta;
                }

                if ($keepEvents) {
                    $uniqueEvents[$key] = [
                        'hostname' => $host,
                        'ip'       => $ip,
                        'time'     => $time,
                        'event_id' => $id,
                        'provider' => $provider,
                        'message'  => $ev['message'] ?? '',
                        'meta'     => $meta,
                    ];
                }
            }
        }
        fclose($fp);
    }

    // Sisipkan 1 baris Heartbeat (Event ID 9000) per PC yang melapor pada tanggal ini
    $hbMeta = mapEvent(9000, 'Monitoring-Heartbeat');
    foreach ($pcData as $host => &$pc) {
        $hbTime = $pc['first_report'];
        if ($hbTime === null && strpos($pc['last_report'], $date) === 0) {
            $hbTime = $pc['last_report'];
        }
        if ($hbTime !== null) {
            $hbKey = $host . '|' . $hbTime . '|9000';
            if (!isset($seenCountKeys[$hbKey])) {
                $seenCountKeys[$hbKey] = true;
                $pc['event_count']++;
                if ($pc['first_time'] === null || $hbTime < $pc['first_time']) {
                    $pc['first_time'] = $hbTime;
                }
                if ($pc['last_meta'] === null) {
                    $pc['last_time']   = $hbTime;
                    $pc['last_status'] = $hbMeta['label'];
                    $pc['last_meta']   = $hbMeta;
                }
                if ($keepEvents) {
                    $uniqueEvents[$hbKey] = [
                        'hostname' => $host,
                        'ip'       => $pc['client_ip'],
                        'time'     => $hbTime,
                        'event_id' => 9000,
                        'provider' => 'Monitoring-Heartbeat',
                        'message'  => sprintf(
                            'PC terpantau aktif sejak %s (total %dx push hari ini, terakhir %s).',
                            $hbTime,
                            $pc['push_count'],
                            $pc['last_report']
                        ),
                        'meta'     => $hbMeta,
                    ];
                }
            }
        }
    }
    unset($pc);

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
// MUAT DATA GLPI SEKALI DI AWAL (DIPAKAI REKAP, ALERT, COVERAGE & EVENTS)
// =========================================================================
$glpiStatus  = loadGlpiComputerMap($glpiConfig, $forceRefreshGlpi);
$glpiMap     = $glpiStatus['map'] ?? ['by_host' => [], 'by_short' => [], 'by_ip' => [], 'ip_to_host' => []];
$shortToHost = buildGlpiShortIndex($glpiMap);

// =========================================================================
// TENTUKAN RENTANG TANGGAL BERDASARKAN MODE
// =========================================================================
$rangeDates = [];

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
    $monthNameDisplay = $monthNamesId[$selectedMonthNum] ?? $selectedMonth;
    $periodLabel      = "Bulanan ({$monthNameDisplay} {$selectedYear})";
    $exportSlug       = "bulanan_{$selectedMonth}";
}

$knownHostsLastSeen = scanRecentHostLastSeen($logDir, $availableDates, $alertDefaults['lookback_log_files']);

// =========================================================================
// AGREGASI DATA PERIODE
// =========================================================================
$keepPeriodEvents = ($evRange === 'period' && !$showRawDup);
$dailyResults     = [];
$allUniqueEvents  = [];
$hostsInPeriod    = [];
$daysWithFiles    = 0;
$totalWindowSec   = 0;

foreach ($rangeDates as $d) {
    $res = processSingleDay($d, $logDir, $showAll24h, $keepPeriodEvents);
    $dailyResults[$d] = $res;

    if ($res['has_file']) {
        $daysWithFiles++;
        $totalWindowSec += $res['elapsed_sec'];
        foreach ($res['pc_data'] as $h => $_) {
            $hostsInPeriod[$h] = true;
        }
        if ($keepPeriodEvents) {
            foreach ($res['events'] as $key => $ev) {
                if (!isset($allUniqueEvents[$key])) {
                    $allUniqueEvents[$key] = $ev;
                }
            }
        }
    }
}

ksort($hostsInPeriod);

// Kumpulkan daftar Location, Group, dan User dari GLPI (tanpa autocomplete Hostname)
$locationsMap = [];
$groupsMap    = [];
$usersMap     = [];

foreach ($glpiMap['by_host'] ?? [] as $info) {
    $loc = trim((string)($info['location'] ?? ''));
    if ($loc !== '' && $loc !== '-') $locationsMap[$loc] = true;

    foreach (splitMultiValue((string)($info['group'] ?? '')) as $g) {
        $groupsMap[$g] = true;
    }

    $usr = trim((string)($info['user'] ?? ''));
    if ($usr !== '' && $usr !== '-') $usersMap[$usr] = true;
}

$locationsList = array_keys($locationsMap);
natcasesort($locationsList);
$groupsList = array_keys($groupsMap);
natcasesort($groupsList);
$usersList = array_keys($usersMap);
natcasesort($usersList);

$globalCriteria = [
    'host'       => $selectedHost,
    'location'   => $selectedLocation,
    'group'      => $selectedGroup,
    'user'       => $selectedUser,
    'none_token' => $glpiNoneToken,
];

// Enrich knownHostsLastSeen dengan GLPI
$knownGlpiKeysLookback = [];
foreach ($knownHostsLastSeen as $host => &$kh) {
    $resolved            = resolveGlpiComputer($host, $kh['client_ip'], $glpiMap, $shortToHost);
    $kh['glpi_key']      = $resolved['key'];
    $kh['glpi_user']     = $resolved['info']['user'];
    $kh['glpi_location'] = $resolved['info']['location'];
    $kh['glpi_group']    = $resolved['info']['group'];
    if ($resolved['key'] !== null) {
        $knownGlpiKeysLookback[$resolved['key']] = true;
    }
}
unset($kh);

// Bangun ringkasan akumulasi per PC untuk periode terpilih
$pcSummary       = [];
$activeOnStreaks = [];

foreach (array_keys($hostsInPeriod) as $host) {
    $pcSummary[$host] = [
        'hostname'           => $host,
        'client_ip'          => '-',
        'glpi_key'           => null,
        'glpi_user'          => '-',
        'glpi_location'      => '-',
        'glpi_group'         => '-',
        'last_report'        => '',
        'first_time'         => null,
        'last_time'          => null,
        'last_status'        => '-',
        'last_meta'          => null,
        'last_state_key'     => 'other',
        'on_bucket'          => 'b0',
        'on_pct'             => 0.0,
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
        'alert_rank'         => 0,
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

            // Prioritaskan event daya asli untuk Status Terakhir lintas hari; gunakan Heartbeat jika belum ada event daya
            if ($dayPc['last_time'] !== null && $dayPc['last_meta'] !== null) {
                $dayIsHb = ($dayPc['last_meta']['cat'] === 'heartbeat');
                $curIsHb = ($pc['last_meta'] !== null && $pc['last_meta']['cat'] === 'heartbeat');
                if (!$dayIsHb) {
                    if ($pc['last_time'] === null || $curIsHb || $dayPc['last_time'] > $pc['last_time']) {
                        $pc['last_time']   = $dayPc['last_time'];
                        $pc['last_status'] = $dayPc['last_status'];
                        $pc['last_meta']   = $dayPc['last_meta'];
                    }
                } elseif ($pc['last_meta'] === null || ($curIsHb && $dayPc['last_time'] > $pc['last_time'])) {
                    $pc['last_time']   = $dayPc['last_time'];
                    $pc['last_status'] = $dayPc['last_status'];
                    $pc['last_meta']   = $dayPc['last_meta'];
                }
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

// Enrich $pcSummary dengan data GLPI & hitung persentase/bucket
$reportedGlpiKeysPeriod = [];
foreach ($pcSummary as $host => &$pc) {
    $resolved             = resolveGlpiComputer($host, $pc['client_ip'], $glpiMap, $shortToHost);
    $pc['glpi_key']       = $resolved['key'];
    $pc['glpi_user']      = $resolved['info']['user'];
    $pc['glpi_location']  = $resolved['info']['location'];
    $pc['glpi_group']     = $resolved['info']['group'];
    $pc['last_state_key'] = classifyLastState($pc);
    $pcTotalSec           = (float)$pc['on_sec'] + (float)$pc['sleep_sec'] + (float)$pc['off_sec'];
    $pc['on_pct']         = $pcTotalSec > 0 ? round(($pc['on_sec'] / $pcTotalSec) * 100, 1) : 0.0;
    $pc['on_bucket']      = classifyOnBucket($pc);

    if ($resolved['key'] !== null) {
        $reportedGlpiKeysPeriod[$resolved['key']] = true;
    }
}
unset($pc);

// =========================================================================
// EVALUASI PERINGATAN (TERENKAYA DENGAN DATA GLPI)
// =========================================================================
$nowTs             = time();
$maxOnThresholdSec = $maxOnHours * 3600;
$staleThresholdSec = $staleReportDays * 86400;
$allAlerts         = [];

foreach ($pcSummary as $host => &$pc) {
    $gInfo = [
        'user'     => $pc['glpi_user'],
        'location' => $pc['glpi_location'],
        'group'    => $pc['glpi_group'],
    ];

    if ($pc['max_on_streak_sec'] >= $maxOnThresholdSec) {
        $isCritical = $pc['max_on_streak_sec'] >= (int)round($maxOnThresholdSec * 1.5);
        $rangeText  = ($pc['max_on_streak_from'] && $pc['max_on_streak_to'])
            ? date('d/m H:i', $pc['max_on_streak_from']) . ' – ' . date('d/m H:i', $pc['max_on_streak_to'])
            : '';

        $alertItem = [
            'hostname'      => $host,
            'client_ip'     => $pc['client_ip'],
            'glpi_user'     => $pc['glpi_user'],
            'glpi_location' => $pc['glpi_location'],
            'glpi_group'    => $pc['glpi_group'],
            'type'          => 'long_uptime',
            'type_label'    => 'Nyala Terlalu Lama',
            'severity'      => $isCritical ? 'danger' : 'warning',
            'short'         => 'Nyala ' . formatDuration($pc['max_on_streak_sec']),
            'detail'        => 'Menyala berturut-turut selama ' . formatDuration($pc['max_on_streak_sec'])
                . ($rangeText !== '' ? " ({$rangeText})" : '')
                . " — melebihi batas {$maxOnHours} jam.",
            'metric'        => $pc['max_on_streak_sec'],
        ];
        $pc['alerts'][] = $alertItem;
        if (matchesGlpiAndHost($host, $gInfo, $globalCriteria)) {
            $allAlerts[] = $alertItem;
        }
    }

    if ($pc['crash_count'] >= $minCrashCount) {
        $alertItem = [
            'hostname'      => $host,
            'client_ip'     => $pc['client_ip'],
            'glpi_user'     => $pc['glpi_user'],
            'glpi_location' => $pc['glpi_location'],
            'glpi_group'    => $pc['glpi_group'],
            'type'          => 'frequent_crash',
            'type_label'    => 'Sering Crash',
            'severity'      => 'danger',
            'short'         => $pc['crash_count'] . 'x Crash',
            'detail'        => "Mengalami {$pc['crash_count']}x mati mendadak / Kernel-Power crash pada periode {$periodLabel} (batas: {$minCrashCount}x).",
            'metric'        => $pc['crash_count'],
        ];
        $pc['alerts'][] = $alertItem;
        if (matchesGlpiAndHost($host, $gInfo, $globalCriteria)) {
            $allAlerts[] = $alertItem;
        }
    }
}
unset($pc);

foreach ($knownHostsLastSeen as $host => $info) {
    $elapsedSinceReport = max(0, $nowTs - $info['last_report_ts']);
    $gInfo = [
        'user'     => $info['glpi_user'],
        'location' => $info['glpi_location'],
        'group'    => $info['glpi_group'],
    ];

    if ($elapsedSinceReport >= $staleThresholdSec) {
        $isCritical = $elapsedSinceReport >= ($staleThresholdSec * 2);
        $alertItem  = [
            'hostname'      => $host,
            'client_ip'     => $info['client_ip'],
            'glpi_user'     => $info['glpi_user'],
            'glpi_location' => $info['glpi_location'],
            'glpi_group'    => $info['glpi_group'],
            'type'          => 'stale_report',
            'type_label'    => 'Belum Melapor',
            'severity'      => $isCritical ? 'danger' : 'stale',
            'short'         => 'Pasif ' . formatDaysHours($elapsedSinceReport),
            'detail'        => 'Terakhir mengirim log ' . formatDaysHours($elapsedSinceReport)
                . " lalu ({$info['last_report']}) — melebihi batas {$staleReportDays} hari.",
            'metric'        => $elapsedSinceReport,
        ];

        if (isset($pcSummary[$host])) {
            $pcSummary[$host]['alerts'][] = $alertItem;
        }
        if (matchesGlpiAndHost($host, $gInfo, $globalCriteria)) {
            $allAlerts[] = $alertItem;
        }
    }
}

$sevRankMap = ['danger' => 3, 'warning' => 2, 'stale' => 1];
foreach ($pcSummary as &$pc) {
    $maxRank = 0;
    foreach ($pc['alerts'] as $a) {
        $r = $sevRankMap[$a['severity']] ?? 0;
        if ($r > $maxRank) $maxRank = $r;
    }
    $pc['alert_rank'] = $maxRank;
}
unset($pc);

$severitySortRank = ['danger' => 1, 'warning' => 2, 'stale' => 3];
usort($allAlerts, function ($a, $b) use ($severitySortRank) {
    $ra = $severitySortRank[$a['severity']] ?? 9;
    $rb = $severitySortRank[$b['severity']] ?? 9;
    if ($ra !== $rb) return $ra <=> $rb;
    if ($a['metric'] !== $b['metric']) return $b['metric'] <=> $a['metric'];
    return strcmp($a['hostname'], $b['hostname']);
});

$alertCountsByType = [
    'long_uptime'    => 0,
    'frequent_crash' => 0,
    'stale_report'   => 0,
];
$alertsByLocation = [];
foreach ($allAlerts as $al) {
    if (isset($alertCountsByType[$al['type']])) {
        $alertCountsByType[$al['type']]++;
    }
    $locKey = ($al['glpi_location'] !== '' && $al['glpi_location'] !== '-') ? $al['glpi_location'] : 'Tanpa Lokasi';
    $alertsByLocation[$locKey] = ($alertsByLocation[$locKey] ?? 0) + 1;
}
arsort($alertsByLocation);

$displayedAlerts = array_values(array_filter(
    $allAlerts,
    fn($al) => $selectedAlertType === '' || $al['type'] === $selectedAlertType
));
$totalAlertsAll      = count($allAlerts);
$totalAlertsFiltered = count($displayedAlerts);
$alTotalPages        = max(1, (int)ceil($totalAlertsFiltered / $alPer));
$alPage              = min($alPage, $alTotalPages);
$pagedAlerts         = array_slice($displayedAlerts, ($alPage - 1) * $alPer, $alPer);

// =========================================================================
// FILTER GLOBAL PC SUMMARY (UNTUK OVERVIEW, PIE CHART, KPI & TOP 10)
// =========================================================================
$basePcSummary = array_filter($pcSummary, function ($pc) use ($globalCriteria) {
    return matchesGlpiAndHost($pc['hostname'], [
        'user'     => $pc['glpi_user'],
        'location' => $pc['glpi_location'],
        'group'    => $pc['glpi_group'],
    ], $globalCriteria);
});

// KPI Cakupan Aset GLPI vs Log Masuk
$glpiTotalMatched      = 0;
$glpiReportedInPeriod  = 0;
$glpiMissingInPeriod   = [];
$glpiNeverReportedList = [];

if ($glpiStatus['ok'] && !empty($glpiMap['by_host'])) {
    foreach ($glpiMap['by_host'] as $hostKey => $info) {
        $dispName = trim((string)($info['name'] ?? $hostKey));
        if (!matchesGlpiAndHost($dispName, $info, $globalCriteria)) {
            continue;
        }
        $glpiTotalMatched++;
        if (isset($reportedGlpiKeysPeriod[$hostKey])) {
            $glpiReportedInPeriod++;
        } else {
            $neverSeen = !isset($knownGlpiKeysLookback[$hostKey]);
            $rowItem   = [
                'hostname'   => $dispName,
                'user'       => $info['user'] ?? '-',
                'location'   => $info['location'] ?? '-',
                'group'      => $info['group'] ?? '-',
                'status_log' => $neverSeen
                    ? "Belum pernah melapor ({$alertDefaults['lookback_log_files']} file terakhir)"
                    : 'Tidak melapor di periode ini',
            ];
            $glpiMissingInPeriod[] = $rowItem;
            if ($neverSeen) {
                $glpiNeverReportedList[] = $rowItem;
            }
        }
    }
    usort($glpiMissingInPeriod, fn($a, $b) => strnatcasecmp($a['hostname'], $b['hostname']));
    usort($glpiNeverReportedList, fn($a, $b) => strnatcasecmp($a['hostname'], $b['hostname']));
}

$outsideGlpiCount = 0;
if ($glpiStatus['ok']) {
    foreach ($basePcSummary as $pc) {
        if ($pc['glpi_key'] === null) {
            $outsideGlpiCount++;
        }
    }
}
$coveragePct = $glpiTotalMatched > 0 ? round(($glpiReportedInPeriod / $glpiTotalMatched) * 100, 1) : 0.0;

// =========================================================================
// AGREGASI TOP 10 LOCATION & TOP 10 GROUP (UNTUK GRAFIK BATANG DI RINGKASAN)
// =========================================================================
$buildUnitStats = function (string $field, string $emptyLabel) use ($basePcSummary, $glpiMissingInPeriod, $glpiNoneToken): array {
    $agg = [];
    $ensure = function (string $key, string $filterVal) use (&$agg) {
        if (!isset($agg[$key])) {
            $agg[$key] = [
                'label'      => $key,
                'filter_val' => $filterVal,
                'normal'     => 0,
                'alert'      => 0,
                'missing'    => 0,
                'crashes'    => 0,
                'on_sec_sum' => 0.0,
            ];
        }
    };

    foreach ($basePcSummary as $pc) {
        $raw = $field === 'location' ? $pc['glpi_location'] : $pc['glpi_group'];
        if ($field === 'group') {
            $keys = splitMultiValue($raw);
            if (empty($keys)) $keys = [$emptyLabel];
        } else {
            $keys = ($raw !== '' && $raw !== '-') ? [$raw] : [$emptyLabel];
        }

        $hasAlert = !empty($pc['alerts']);
        foreach ($keys as $k) {
            $fVal = ($k === $emptyLabel) ? $glpiNoneToken : $k;
            $ensure($k, $fVal);
            if ($hasAlert) {
                $agg[$k]['alert']++;
            } else {
                $agg[$k]['normal']++;
            }
            $agg[$k]['crashes']    += (int)$pc['crash_count'];
            $agg[$k]['on_sec_sum'] += (float)$pc['on_sec'];
        }
    }

    foreach ($glpiMissingInPeriod as $mg) {
        $raw = $field === 'location' ? $mg['location'] : $mg['group'];
        if ($field === 'group') {
            $keys = splitMultiValue($raw);
            if (empty($keys)) $keys = [$emptyLabel];
        } else {
            $keys = ($raw !== '' && $raw !== '-') ? [$raw] : [$emptyLabel];
        }

        foreach ($keys as $k) {
            $fVal = ($k === $emptyLabel) ? $glpiNoneToken : $k;
            $ensure($k, $fVal);
            $agg[$k]['missing']++;
        }
    }

    $rows = array_values($agg);
    usort($rows, function ($a, $b) {
        $totA = $a['normal'] + $a['alert'] + $a['missing'];
        $totB = $b['normal'] + $b['alert'] + $b['missing'];
        if ($totA !== $totB) return $totB <=> $totA;
        if ($a['alert'] !== $b['alert']) return $b['alert'] <=> $a['alert'];
        return strnatcasecmp($a['label'], $b['label']);
    });

    $top = array_slice($rows, 0, 10);
    foreach ($top as &$r) {
        $reported     = $r['normal'] + $r['alert'];
        $r['total']   = $reported + $r['missing'];
        $r['avg_on']  = $reported > 0 ? (int)round($r['on_sec_sum'] / $reported) : 0;
        unset($r['on_sec_sum']);
    }
    unset($r);
    return $top;
};

$topUnitPayload = [
    'location' => $buildUnitStats('location', 'Tanpa Location'),
    'group'    => $buildUnitStats('group', 'Tanpa Group'),
];

// =========================================================================
// TOP 10 ASET EKSTREM (MENGIKUTI FILTER GLOBAL)
// =========================================================================
$topCrash = array_values(array_filter($basePcSummary, fn($p) => $p['crash_count'] > 0));
usort($topCrash, fn($a, $b) => $b['crash_count'] <=> $a['crash_count'] ?: strcmp($a['hostname'], $b['hostname']));
$topCrash = array_slice($topCrash, 0, 10);

$topUptime = array_values(array_filter($basePcSummary, fn($p) => $p['max_on_streak_sec'] > 0));
usort($topUptime, fn($a, $b) => $b['max_on_streak_sec'] <=> $a['max_on_streak_sec'] ?: strcmp($a['hostname'], $b['hostname']));
$topUptime = array_slice($topUptime, 0, 10);

$topStale = [];
foreach ($knownHostsLastSeen as $host => $info) {
    if (!matchesGlpiAndHost($host, [
        'user'     => $info['glpi_user'],
        'location' => $info['glpi_location'],
        'group'    => $info['glpi_group'],
    ], $globalCriteria)) {
        continue;
    }
    $elapsed    = max(0, $nowTs - $info['last_report_ts']);
    $topStale[] = [
        'hostname'      => $host,
        'client_ip'     => $info['client_ip'],
        'glpi_user'     => $info['glpi_user'],
        'glpi_location' => $info['glpi_location'],
        'last_report'   => $info['last_report'],
        'elapsed_sec'   => $elapsed,
    ];
}
usort($topStale, fn($a, $b) => $b['elapsed_sec'] <=> $a['elapsed_sec'] ?: strcmp($a['hostname'], $b['hostname']));
$topStale = array_slice($topStale, 0, 10);

// =========================================================================
// FILTER, SORTING & PAGINASI TABEL REKAP ASET
// =========================================================================
$rekapRows = array_values(array_filter($basePcSummary, function ($pc) use (
    $selectedAlertFilter,
    $selectedLastState,
    $selectedOnBucket,
    $pcQuery
) {
    if ($selectedAlertFilter === 'any' && empty($pc['alerts'])) return false;
    if ($selectedAlertFilter === 'normal' && !empty($pc['alerts'])) return false;
    if ($selectedAlertFilter === 'danger' && $pc['alert_rank'] < 3) return false;
    if (in_array($selectedAlertFilter, ['long_uptime', 'frequent_crash', 'stale_report'], true)) {
        $hasType = false;
        foreach ($pc['alerts'] as $a) {
            if ($a['type'] === $selectedAlertFilter) {
                $hasType = true;
                break;
            }
        }
        if (!$hasType) return false;
    }

    if ($selectedLastState !== '' && $pc['last_state_key'] !== $selectedLastState) return false;
    if ($selectedOnBucket !== '' && $pc['on_bucket'] !== $selectedOnBucket) return false;

    if ($pcQuery !== '') {
        $haystack = strtolower(implode(' ', [
            $pc['hostname'],
            $pc['client_ip'],
            $pc['glpi_user'],
            $pc['glpi_location'],
            $pc['glpi_group'],
            $pc['last_status'],
        ]));
        $terms = preg_split('/\s+/', strtolower($pcQuery)) ?: [];
        foreach ($terms as $term) {
            if ($term !== '' && strpos($haystack, $term) === false) return false;
        }
    }

    return true;
}));

usort($rekapRows, function ($a, $b) use ($pcSort, $pcDir) {
    $cmp = 0;
    switch ($pcSort) {
        case 'hostname':
            $cmp = strnatcasecmp($a['hostname'], $b['hostname']);
            break;
        case 'ip':
            $cmp = compareIp($a['client_ip'], $b['client_ip']);
            break;
        case 'user':
            $cmp = strnatcasecmp($a['glpi_user'], $b['glpi_user']);
            break;
        case 'location':
            $cmp = strnatcasecmp($a['glpi_location'], $b['glpi_location']);
            break;
        case 'group':
            $cmp = strnatcasecmp($a['glpi_group'], $b['glpi_group']);
            break;
        case 'alerts':
            $cmp = $a['alert_rank'] <=> $b['alert_rank'];
            if ($cmp === 0) $cmp = count($a['alerts']) <=> count($b['alerts']);
            if ($cmp === 0) $cmp = $a['crash_count'] <=> $b['crash_count'];
            if ($cmp === 0) $cmp = $a['max_on_streak_sec'] <=> $b['max_on_streak_sec'];
            break;
        case 'days':
            $cmp = $a['days_reported'] <=> $b['days_reported'];
            break;
        case 'on_sec':
            $cmp = $a['on_sec'] <=> $b['on_sec'];
            break;
        case 'max_on':
            $cmp = $a['max_on_streak_sec'] <=> $b['max_on_streak_sec'];
            break;
        case 'sleep_sec':
            $cmp = $a['sleep_sec'] <=> $b['sleep_sec'];
            break;
        case 'off_sec':
            $cmp = $a['off_sec'] <=> $b['off_sec'];
            break;
        case 'on_pct':
            $cmp = $a['on_pct'] <=> $b['on_pct'];
            break;
        case 'last_time':
            $cmp = strcmp((string)($a['last_time'] ?? ''), (string)($b['last_time'] ?? ''));
            break;
        case 'last_report':
            $cmp = strcmp((string)$a['last_report'], (string)$b['last_report']);
            break;
        case 'crash':
            $cmp = $a['crash_count'] <=> $b['crash_count'];
            break;
    }

    if ($cmp === 0) {
        return strnatcasecmp($a['hostname'], $b['hostname']);
    }
    return $pcDir === 'asc' ? $cmp : -$cmp;
});

$totalRekapRows = count($rekapRows);
$pcTotalPages   = max(1, (int)ceil($totalRekapRows / $pcPer));
$pcPage         = min($pcPage, $pcTotalPages);
$pagedRekapRows = array_slice($rekapRows, ($pcPage - 1) * $pcPer, $pcPer);

// =========================================================================
// SUMBER DATA, FILTER, SORTING & PAGINASI DETAIL LOG EVENT (DEFAULT: 1 HARI)
// =========================================================================
$evRangeLabels = [
    '12h'    => '12 Jam Terakhir',
    '1d'     => '1 Hari (24 Jam)',
    '1w'     => '1 Minggu (7 Hari)',
    '1m'     => '1 Bulan (30 Hari)',
    'period' => 'Sesuai Periode Rekap',
    'all'    => 'Semua Log (Seluruh File)',
];

$evQueryTerms = $evQuery !== '' ? array_values(array_filter(preg_split('/\s+/', strtolower($evQuery)) ?: [])) : [];

$eventEnrichAndFilter = function (array $ev) use (
    $glpiMap,
    $shortToHost,
    $globalCriteria,
    $selectedCat,
    $evQueryTerms
): ?array {
    if ($selectedCat !== '' && $ev['meta']['cat'] !== $selectedCat) {
        return null;
    }
    $resolved            = resolveGlpiComputer($ev['hostname'], $ev['ip'], $glpiMap, $shortToHost);
    $ev['glpi_user']     = $resolved['info']['user'];
    $ev['glpi_location'] = $resolved['info']['location'];
    $ev['glpi_group']    = $resolved['info']['group'];

    if (!matchesGlpiAndHost($ev['hostname'], $resolved['info'], $globalCriteria)) {
        return null;
    }

    if (!empty($evQueryTerms)) {
        $haystack = strtolower(implode(' ', [
            $ev['time'],
            $ev['hostname'],
            $ev['ip'],
            $ev['glpi_user'],
            $ev['glpi_location'],
            $ev['glpi_group'],
            (string)$ev['event_id'],
            $ev['meta']['label'],
            $ev['provider'],
            $ev['message'],
        ]));
        foreach ($evQueryTerms as $term) {
            if (strpos($haystack, $term) === false) {
                return null;
            }
        }
    }

    return $ev;
};

if ($exportType === 'summary') {
    $filteredEvents    = [];
    $evRangeWindowNote = $evRangeLabels[$evRange];
    $eventExportSlug   = $evRange;
} elseif ($evRange === 'period' && !$showRawDup) {
    $filteredEvents = [];
    foreach ($allUniqueEvents as $ev) {
        $resEv = $eventEnrichAndFilter($ev);
        if ($resEv !== null) {
            $filteredEvents[] = $resEv;
        }
    }
    $evRangeWindowNote = $periodLabel;
    $eventExportSlug   = $exportSlug;
} elseif ($evRange === 'all') {
    $filteredEvents    = loadEventsFromFiles($allLogFiles, null, null, $showRawDup, $eventEnrichAndFilter);
    $evRangeWindowNote = 'Seluruh file log (' . count($allLogFiles) . ' file'
        . ($showRawDup ? ', termasuk duplikat mentah' : ', deduplikasi otomatis') . ')';
    $eventExportSlug   = 'semua_log';
} elseif ($evRange === 'period') {
    $periodFiles = array_map(fn($d) => $logDir . '/log_' . basename($d) . '.jsonl', $rangeDates);
    if ($mode === 'daily' && !$showAll24h) {
        $pStart = strtotime($selectedDate . ' 00:00:00');
        $pEnd   = strtotime($selectedDate . ' 23:59:59');
    } else {
        $pStart = strtotime($rangeDates[0] . ' 00:00:00');
        $pEnd   = strtotime($rangeDates[count($rangeDates) - 1] . ' 23:59:59');
    }
    $filteredEvents    = loadEventsFromFiles($periodFiles, $pStart, $pEnd, true, $eventEnrichAndFilter);
    $evRangeWindowNote = $periodLabel . ' (termasuk duplikat mentah)';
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

    $filteredEvents    = loadEventsFromFiles($windowFiles, $evStartTs, $evEndTs, $showRawDup, $eventEnrichAndFilter);
    $evRangeWindowNote = $evRangeLabels[$evRange]
        . ' (' . date('Y-m-d H:i', $evStartTs) . ' s/d ' . date('Y-m-d H:i', $evEndTs) . ')'
        . ($showRawDup ? ' — termasuk duplikat mentah' : '');
    $eventExportSlug   = $evRange . '_' . date('Ymd', $evStartTs) . '_' . date('Ymd', $evEndTs);
}

usort($filteredEvents, function ($a, $b) use ($evSort, $evDir) {
    $cmp = 0;
    switch ($evSort) {
        case 'time':
            $cmp = strcmp($a['time'], $b['time']);
            break;
        case 'hostname':
            $cmp = strnatcasecmp($a['hostname'], $b['hostname']);
            break;
        case 'ip':
            $cmp = compareIp($a['ip'], $b['ip']);
            break;
        case 'user':
            $cmp = strnatcasecmp($a['glpi_user'] ?? '-', $b['glpi_user'] ?? '-');
            break;
        case 'location':
            $cmp = strnatcasecmp($a['glpi_location'] ?? '-', $b['glpi_location'] ?? '-');
            break;
        case 'group':
            $cmp = strnatcasecmp($a['glpi_group'] ?? '-', $b['glpi_group'] ?? '-');
            break;
        case 'event_id':
            $cmp = $a['event_id'] <=> $b['event_id'];
            break;
        case 'status':
            $cmp = strnatcasecmp($a['meta']['label'], $b['meta']['label']);
            break;
        case 'message':
            $cmp = strnatcasecmp($a['message'], $b['message']);
            break;
    }
    if ($cmp === 0) {
        $cmp = strcmp($a['time'], $b['time']);
    }
    return $evDir === 'asc' ? $cmp : -$cmp;
});

$totalEvents  = count($filteredEvents);
$evTotalPages = max(1, (int)ceil($totalEvents / $evPer));
$evPage       = min($evPage, $evTotalPages);
$pagedEvents  = array_slice($filteredEvents, ($evPage - 1) * $evPer, $evPer);

// =========================================================================
// EKSPOR EXCEL (.XLSX) SEBELUM OUTPUT HTML
// =========================================================================
if ($exportType === 'summary' || $exportType === 'events') {
    $hostSuffix = $selectedHost !== '' ? '_' . preg_replace('/[^a-zA-Z0-9_-]/', '', $selectedHost) : '';
    $slugToUse  = $exportType === 'events' ? $eventExportSlug : $exportSlug;
    $filename   = "powerlog_{$exportType}_{$slugToUse}{$hostSuffix}.xlsx";

    if ($exportType === 'summary') {
        $summaryRows = [];
        foreach ($rekapRows as $pc) {
            $avgOnHr    = $daysWithFiles > 0 ? round(($pc['on_sec'] / $daysWithFiles) / 3600, 2) : 0.0;
            $alertTexts = !empty($pc['alerts'])
                ? implode('; ', array_map(fn($a) => $a['type_label'] . ' (' . $a['short'] . ')', $pc['alerts']))
                : 'Normal';

            $summaryRows[] = [
                $periodLabel,
                $pc['hostname'],
                $pc['client_ip'],
                $pc['glpi_user'],
                $pc['glpi_location'],
                $pc['glpi_group'],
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
                (float)$pc['on_pct'],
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
        foreach ($displayedAlerts as $al) {
            $alertRows[] = [
                $periodLabel,
                $al['hostname'],
                $al['client_ip'],
                $al['glpi_user'],
                $al['glpi_location'],
                $al['glpi_group'],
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
                    'User',
                    'Location',
                    'Group',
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
                    'User',
                    'Location',
                    'Group',
                    'Jenis Peringatan',
                    'Tingkat',
                    'Ringkasan',
                    'Detail',
                ],
                'rows'    => $alertRows,
            ],
        ];

        if ($glpiStatus['ok'] && !empty($glpiMissingInPeriod)) {
            $missingRows = array_map(fn($m) => [
                $m['hostname'],
                $m['user'],
                $m['location'],
                $m['group'],
                $m['status_log'],
            ], $glpiMissingInPeriod);

            $sheets[] = [
                'name'    => 'GLPI Belum Ada Log',
                'headers' => ['Hostname GLPI', 'User', 'Location', 'Group', 'Status Log'],
                'rows'    => $missingRows,
            ];
        }

        outputXlsxDownload($filename, $sheets);
    } else {
        $eventRows = [];
        foreach ($filteredEvents as $ev) {
            $eventRows[] = [
                $ev['time'],
                $ev['hostname'],
                $ev['ip'],
                $ev['glpi_user'] ?? '-',
                $ev['glpi_location'] ?? '-',
                $ev['glpi_group'] ?? '-',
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
                    'User',
                    'Location',
                    'Group',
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
// SIAPKAN DATA PIE DIAGRAM, TREN HARIAN & KPI
// =========================================================================
$totalWindowHours  = round($totalWindowSec / 3600, 2);
$powerDurations    = [];
$pieDurationTotals = ['on' => 0.0, 'sleep' => 0.0, 'off' => 0.0];

$pieLastStatus = [
    'on'    => ['key' => 'on',    'label' => 'Nyala (Startup/Wake/Aktif)', 'value' => 0, 'color' => '#22c55e'],
    'sleep' => ['key' => 'sleep', 'label' => 'Sleep / Standby',            'value' => 0, 'color' => '#f59e0b'],
    'off'   => ['key' => 'off',   'label' => 'Mati (Shutdown)',            'value' => 0, 'color' => '#475569'],
    'crash' => ['key' => 'crash', 'label' => 'Crash Terakhir',             'value' => 0, 'color' => '#dc2626'],
    'other' => ['key' => 'other', 'label' => 'Lainnya / Tanpa Event',      'value' => 0, 'color' => '#94a3b8'],
];
$pieOnBuckets = [
    'b0' => ['key' => 'b0', 'label' => '0% (Mati Terus)', 'value' => 0, 'color' => '#475569'],
    'b1' => ['key' => 'b1', 'label' => '>0% – 25%',       'value' => 0, 'color' => '#93c5fd'],
    'b2' => ['key' => 'b2', 'label' => '>25% – 50%',      'value' => 0, 'color' => '#38bdf8'],
    'b3' => ['key' => 'b3', 'label' => '>50% – 75%',      'value' => 0, 'color' => '#4ade80'],
    'b4' => ['key' => 'b4', 'label' => '>75% – 100%',     'value' => 0, 'color' => '#16a34a'],
];

foreach ($basePcSummary as $host => $pc) {
    $powerDurations[$host] = [
        'hostname'  => $host,
        'on_sec'    => $pc['on_sec'],
        'sleep_sec' => $pc['sleep_sec'],
        'off_sec'   => $pc['off_sec'],
        'segments'  => $pc['segments'],
    ];

    $pieDurationTotals['on']    += (float)$pc['on_sec'];
    $pieDurationTotals['sleep'] += (float)$pc['sleep_sec'];
    $pieDurationTotals['off']   += (float)$pc['off_sec'];

    $pieLastStatus[$pc['last_state_key']]['value']++;
    $pieOnBuckets[$pc['on_bucket']]['value']++;
}

$totalDurAllSec  = $pieDurationTotals['on'] + $pieDurationTotals['sleep'] + $pieDurationTotals['off'];
$pieDurationRows = [
    ['key' => 'on',    'label' => 'Nyala',           'value' => $pieDurationTotals['on'],    'color' => '#22c55e'],
    ['key' => 'sleep', 'label' => 'Sleep / Standby', 'value' => $pieDurationTotals['sleep'], 'color' => '#f59e0b'],
    ['key' => 'off',   'label' => 'Mati',            'value' => $pieDurationTotals['off'],   'color' => '#475569'],
];
$pieStatusRows = array_values(array_filter(
    $pieLastStatus,
    fn($item, $k) => $k !== 'other' || $item['value'] > 0,
    ARRAY_FILTER_USE_BOTH
));
$pieBucketRows = array_values($pieOnBuckets);

$piePayload = [
    'pc_count' => count($basePcSummary),
    'duration' => ['total' => $totalDurAllSec,       'items' => $pieDurationRows],
    'status'   => ['total' => count($basePcSummary), 'items' => $pieStatusRows],
    'buckets'  => ['total' => count($basePcSummary), 'items' => $pieBucketRows],
];

$showTimeline = (count($powerDurations) > 0 && count($powerDurations) <= $timelineLimit);

$dailyTrendPayload = [];
if ($mode !== 'daily' && !empty($basePcSummary)) {
    $hostCountForTrend = count($basePcSummary);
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

        $sumOn = 0; $sumSleep = 0; $sumOff = 0;
        foreach (array_keys($basePcSummary) as $h) {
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

$totalPC       = count($basePcSummary);
$totalOnAllSec = array_sum(array_column($basePcSummary, 'on_sec'));
$avgOnPerPcSec = $totalPC > 0 ? (int)round($totalOnAllSec / $totalPC) : 0;
$totalCrash    = array_sum(array_column($basePcSummary, 'crash_count'));

$stateLabels    = ['on' => 'Nyala', 'sleep' => 'Sleep / Standby', 'off' => 'Mati'];
$dailyWindowEnd = ($mode === 'daily' && isset($dailyResults[$selectedDate]))
    ? $dailyResults[$selectedDate]['window_end']
    : time();

// Chip filter aktif untuk memudahkan reset satuan
$activeChips = [];
if ($selectedHost !== '') {
    $activeChips[] = ['label' => "Host: {$selectedHost}", 'clear' => ['host' => null, 'pc_page' => 1, 'ev_page' => 1, 'al_page' => 1]];
}
if ($selectedLocation !== '') {
    $locTxt = $selectedLocation === $glpiNoneToken ? 'Tanpa Lokasi' : $selectedLocation;
    $activeChips[] = ['label' => "Location: {$locTxt}", 'clear' => ['location' => null, 'pc_page' => 1, 'ev_page' => 1, 'al_page' => 1]];
}
if ($selectedGroup !== '') {
    $grpTxt = $selectedGroup === $glpiNoneToken ? 'Tanpa Group' : $selectedGroup;
    $activeChips[] = ['label' => "Group: {$grpTxt}", 'clear' => ['group' => null, 'pc_page' => 1, 'ev_page' => 1, 'al_page' => 1]];
}
if ($selectedUser !== '') {
    $usrTxt = ($selectedUser === $glpiNoneToken || $selectedUser === '-') ? 'Tanpa User' : $selectedUser;
    $activeChips[] = ['label' => "User: {$usrTxt}", 'clear' => ['user' => null, 'pc_page' => 1, 'ev_page' => 1, 'al_page' => 1]];
}
if ($selectedCat !== '') {
    $activeChips[] = ['label' => "Kategori: {$selectedCat}", 'clear' => ['cat' => null, 'ev_page' => 1]];
}
$alertFilterNames = [
    'any'            => 'Hanya Bermasalah',
    'danger'         => 'Kritis',
    'long_uptime'    => 'Nyala Terlalu Lama',
    'frequent_crash' => 'Sering Crash',
    'stale_report'   => 'Belum Melapor',
    'normal'         => 'Normal',
];
if ($selectedAlertFilter !== '') {
    $activeChips[] = ['label' => 'Alert Rekap: ' . ($alertFilterNames[$selectedAlertFilter] ?? $selectedAlertFilter), 'clear' => ['alert_filter' => null, 'pc_page' => 1]];
}
$lastStateNames = ['on' => 'Nyala', 'sleep' => 'Sleep', 'off' => 'Mati', 'crash' => 'Crash Terakhir', 'other' => 'Lainnya'];
if ($selectedLastState !== '') {
    $activeChips[] = ['label' => 'Status Terakhir: ' . ($lastStateNames[$selectedLastState] ?? $selectedLastState), 'clear' => ['last_state' => null, 'pc_page' => 1]];
}
$bucketNames = ['b0' => '0%', 'b1' => '>0–25%', 'b2' => '>25–50%', 'b3' => '>50–75%', 'b4' => '>75–100%'];
if ($selectedOnBucket !== '') {
    $activeChips[] = ['label' => '% Nyala: ' . ($bucketNames[$selectedOnBucket] ?? $selectedOnBucket), 'clear' => ['on_bucket' => null, 'pc_page' => 1]];
}
if ($selectedAlertType !== '') {
    $activeChips[] = ['label' => 'Tab Alert: ' . ($alertFilterNames[$selectedAlertType] ?? $selectedAlertType), 'clear' => ['alert_type' => null, 'al_page' => 1]];
}
if ($pcQuery !== '') {
    $activeChips[] = ['label' => "Cari Rekap: {$pcQuery}", 'clear' => ['pc_q' => null, 'pc_page' => 1]];
}
if ($evQuery !== '') {
    $activeChips[] = ['label' => "Cari Event: {$evQuery}", 'clear' => ['ev_q' => null, 'ev_page' => 1]];
}

$glpiBadgeClass = 'glpi-err';
if ($glpiStatus['source'] === 'live' || $glpiStatus['source'] === 'cache') {
    $glpiBadgeClass = 'glpi-ok';
} elseif ($glpiStatus['source'] === 'stale_cache' || $glpiStatus['source'] === 'unconfigured') {
    $glpiBadgeClass = 'glpi-warn';
}
$glpiLabel = $glpiStatus['ok']
    ? 'GLPI: ' . number_format((int)$glpiStatus['count'], 0, ',', '.') . ' aset · ' . $glpiStatus['message']
    : 'GLPI: ' . $glpiStatus['message'];

$hasDangerAlert = !empty(array_filter($allAlerts, fn($a) => $a['severity'] === 'danger'));
$hasTopUnitData = !empty($topUnitPayload['location']) || !empty($topUnitPayload['group']);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard Power Log Monitoring</title>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <style>
        * { box-sizing: border-box; }
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #f1f5f9; color: #0f172a; margin: 0; padding: 20px; }
        .container { max-width: 1440px; margin: 0 auto; }
        .top-bar { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 12px; margin-bottom: 14px; }
        h1 { margin: 0 0 4px; font-size: 22px; }
        .subtitle { color: #475569; margin: 0; font-size: 13px; }
        .export-actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .btn { display: inline-flex; align-items: center; gap: 6px; padding: 7px 12px; border-radius: 6px; font-size: 12.5px; font-weight: 600; text-decoration: none; cursor: pointer; border: none; transition: background 0.15s, border-color 0.15s; white-space: nowrap; }
        .btn-primary { background: #2563eb; color: #fff; }
        .btn-primary:hover { background: #1d4ed8; }
        .btn-green { background: #16a34a; color: #fff; }
        .btn-green:hover { background: #15803d; }
        .btn-outline { background: #fff; color: #334155; border: 1px solid #cbd5e1; }
        .btn-outline:hover { background: #f8fafc; border-color: #94a3b8; }
        .btn-outline.btn-active { background: #eff6ff; color: #1d4ed8; border-color: #93c5fd; }
        .btn-sm { padding: 5px 10px; font-size: 12px; }

        .card { background: #fff; border-radius: 10px; padding: 16px; box-shadow: 0 1px 3px rgba(0,0,0,0.08); margin-bottom: 16px; }
        .card-header { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 12px; }
        .card-header h2 { margin: 0; font-size: 16px; }
        .card-note { font-size: 12px; color: #64748b; }
        .glpi-note { display: inline-block; margin-top: 5px; font-size: 11.5px; padding: 2px 8px; border-radius: 999px; }
        .glpi-ok { background: #dcfce7; color: #166534; }
        .glpi-warn { background: #fef3c7; color: #92400e; }
        .glpi-err { background: #fee2e2; color: #991b1b; }

        /* Filters (Compact Primary + Collapsible Advanced) */
        .filters { display: flex; flex-wrap: wrap; gap: 10px; align-items: end; }
        .filter-group { display: flex; flex-direction: column; gap: 4px; }
        .month-row { display: inline-flex; gap: 6px; align-items: center; }
        label { font-size: 11.5px; font-weight: 600; color: #475569; }
        select, input[type="text"], input[type="date"], input[type="month"], input[type="number"] {
            padding: 7px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 13px; background: #fff; color: #0f172a;
        }
        select { max-width: 220px; }
        input[type="number"] { width: 78px; }
        .user-input { min-width: 190px; }
        .search-input { min-width: 230px; flex: 1; max-width: 380px; }
        .adv-badge { display: inline-flex; align-items: center; justify-content: center; min-width: 18px; height: 18px; padding: 0 5px; border-radius: 999px; background: #2563eb; color: #fff; font-size: 11px; font-weight: 700; }
        .adv-panel { margin-top: 12px; border-top: 1px dashed #cbd5e1; background: #f8fafc; padding: 12px 14px; border-radius: 8px; }
        .adv-section-title { font-size: 11.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.03em; color: #64748b; margin: 0 0 8px; }
        .adv-divider { border: none; border-top: 1px solid #e2e8f0; margin: 12px 0; }

        .chips-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin-top: 10px; padding-top: 10px; border-top: 1px solid #f1f5f9; }
        .chip { display: inline-flex; align-items: center; gap: 6px; background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; padding: 3px 9px; border-radius: 999px; font-size: 12px; font-weight: 500; text-decoration: none; }
        .chip:hover { background: #dbeafe; }
        .chip-reset { color: #b91c1c; background: #fef2f2; border-color: #fecaca; }
        .chip-reset:hover { background: #fee2e2; }

        /* KPI Grid */
        .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 12px; margin-bottom: 16px; }
        .kpi { background: #fff; border-radius: 10px; padding: 14px 16px; box-shadow: 0 1px 3px rgba(0,0,0,0.08); border-left: 4px solid #3b82f6; text-decoration: none; color: inherit; display: block; transition: transform 0.1s; }
        a.kpi:hover { transform: translateY(-1px); box-shadow: 0 3px 8px rgba(0,0,0,0.08); }
        .kpi.green { border-left-color: #16a34a; }
        .kpi.red { border-left-color: #dc2626; }
        .kpi.amber { border-left-color: #f59e0b; }
        .kpi.slate { border-left-color: #64748b; }
        .kpi.indigo { border-left-color: #4f46e5; }
        .kpi-label { font-size: 11px; text-transform: uppercase; color: #64748b; font-weight: 700; letter-spacing: 0.02em; }
        .kpi-val { font-size: 22px; font-weight: 700; margin-top: 4px; }
        .kpi-sub { font-size: 11.5px; color: #64748b; margin-top: 4px; }
        .progress-track { height: 6px; background: #e2e8f0; border-radius: 999px; margin-top: 8px; overflow: hidden; }
        .progress-fill { height: 100%; background: #4f46e5; border-radius: 999px; }

        /* Tabs */
        .tab-bar { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 14px; border-bottom: 2px solid #cbd5e1; padding-bottom: 0; }
        .tab-btn { appearance: none; background: transparent; border: none; border-bottom: 3px solid transparent; margin-bottom: -2px; padding: 10px 16px; font-size: 13.5px; font-weight: 600; color: #475569; cursor: pointer; display: inline-flex; align-items: center; gap: 7px; border-radius: 6px 6px 0 0; }
        .tab-btn:hover { background: #e2e8f0; color: #0f172a; }
        .tab-btn.active { color: #1d4ed8; background: #fff; border-bottom-color: #2563eb; }
        .tab-count { font-size: 11px; font-weight: 700; padding: 2px 7px; border-radius: 999px; background: #e2e8f0; color: #334155; }
        .tab-btn.active .tab-count { background: #dbeafe; color: #1d4ed8; }
        .tab-count.count-danger { background: #fee2e2; color: #b91c1c; }
        .tab-count.count-warn { background: #fef3c7; color: #b45309; }
        .tab-panel { display: none; }
        .tab-panel.active { display: block; }

        /* Segmented Toggle (Top 10 Location / Group) */
        .seg-switch { display: inline-flex; background: #e2e8f0; border-radius: 7px; padding: 3px; gap: 2px; }
        .seg-btn { border: none; background: transparent; color: #475569; font-size: 12px; font-weight: 600; padding: 5px 11px; border-radius: 5px; cursor: pointer; transition: background 0.15s, color 0.15s; }
        .seg-btn.active { background: #fff; color: #1d4ed8; box-shadow: 0 1px 2px rgba(0,0,0,0.08); }

        /* Tables */
        .table-toolbar { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 10px; margin-bottom: 12px; }
        .inline-form { display: inline-flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 0; }
        .table-wrap { overflow-x: auto; max-height: 620px; border: 1px solid #e2e8f0; border-radius: 8px; }
        table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
        th, td { text-align: left; padding: 8px 10px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
        th { background: #f8fafc; color: #334155; font-weight: 600; position: sticky; top: 0; z-index: 2; white-space: nowrap; }
        th.sticky-col, td.sticky-col { position: sticky; left: 0; z-index: 1; }
        th.sticky-col { z-index: 3; background: #f8fafc; }
        td.sticky-col { background: #fff; box-shadow: 1px 0 0 #e2e8f0; }
        tr:hover td { background: #f8fafc; }
        tr:hover td.sticky-col { background: #f8fafc; }
        tr.row-alert-danger td, tr.row-alert-danger td.sticky-col { background: #fff5f5; }
        tr.row-alert-danger:hover td, tr.row-alert-danger:hover td.sticky-col { background: #fee2e2; }
        tr.row-alert-warning td, tr.row-alert-warning td.sticky-col { background: #fffbeb; }
        tr.row-alert-warning:hover td, tr.row-alert-warning:hover td.sticky-col { background: #fef3c7; }
        .sort-link { color: inherit; text-decoration: none; display: inline-flex; align-items: center; gap: 4px; }
        .sort-link:hover { color: #2563eb; }
        .sort-arrow { font-size: 10px; color: #94a3b8; }
        .sort-active .sort-arrow { color: #2563eb; }

        .badge { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 11.5px; font-weight: 600; white-space: nowrap; }
        .badge-danger { color: #b91c1c; background: #fee2e2; }
        .badge-warning { color: #b45309; background: #fef3c7; }
        .badge-stale { color: #6d28d9; background: #ede9fe; }
        .badge-ok { color: #15803d; background: #dcfce7; }
        .badge-stack { display: flex; flex-wrap: wrap; gap: 4px; }
        .glpi-cell { min-width: 105px; max-width: 185px; color: #334155; word-break: break-word; }

        /* Expandable Log Message */
        .msg { min-width: 240px; max-width: 460px; color: #475569; font-size: 12px; word-break: break-word; line-height: 1.45; }
        .msg-full { white-space: pre-wrap; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; padding: 8px 10px; color: #1e293b; font-size: 12px; }
        .msg-toggle-btn { margin-top: 4px; display: inline-block; background: none; border: none; padding: 0; color: #2563eb; font-size: 11.5px; font-weight: 600; cursor: pointer; }
        .msg-toggle-btn:hover { text-decoration: underline; color: #1d4ed8; }

        .sub-meta { display: block; font-size: 11px; color: #64748b; margin-top: 2px; }
        .host-link { color: #0f172a; font-weight: 700; text-decoration: none; }
        .host-link:hover { color: #2563eb; text-decoration: underline; }
        .empty { text-align: center; padding: 28px; color: #64748b; }
        .hidden { display: none !important; }

        /* Pagination */
        .pagination-bar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-top: 12px; font-size: 12.5px; color: #475569; }
        .pagination-links { display: flex; flex-wrap: wrap; align-items: center; gap: 4px; }
        .page-btn { display: inline-flex; align-items: center; justify-content: center; min-width: 30px; height: 30px; padding: 0 9px; border: 1px solid #cbd5e1; border-radius: 6px; background: #fff; color: #334155; text-decoration: none; font-weight: 500; }
        .page-btn:hover { background: #f1f5f9; border-color: #94a3b8; }
        .page-btn.active { background: #2563eb; border-color: #2563eb; color: #fff; font-weight: 700; }
        .page-btn.disabled { opacity: 0.45; pointer-events: none; }
        .page-ellipsis { padding: 0 4px; color: #64748b; }

        /* Alert Center */
        .alert-card { border-left: 4px solid #f59e0b; }
        .alert-card.has-danger { border-left-color: #dc2626; }
        .alert-card.all-ok { border-left-color: #16a34a; }
        .alert-pills { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 12px; }
        .pill-link { display: inline-flex; align-items: center; gap: 5px; padding: 5px 11px; border-radius: 999px; font-size: 12px; font-weight: 600; text-decoration: none; border: 1px solid #cbd5e1; background: #f8fafc; color: #334155; }
        .pill-link:hover { border-color: #94a3b8; background: #f1f5f9; }
        .pill-link.active { background: #0f172a; color: #fff; border-color: #0f172a; }
        .loc-summary { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 12px; align-items: center; }
        .loc-chip { font-size: 11.5px; padding: 3px 9px; border-radius: 6px; background: #f1f5f9; border: 1px solid #e2e8f0; color: #334155; text-decoration: none; }
        .loc-chip:hover { background: #e2e8f0; }
        .alert-list { display: flex; flex-direction: column; gap: 8px; }
        .alert-item { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; padding: 10px 14px; border-radius: 8px; border: 1px solid #e2e8f0; background: #f8fafc; flex-wrap: wrap; }
        .alert-item.sev-danger { background: #fef2f2; border-color: #fecaca; }
        .alert-item.sev-warning { background: #fffbeb; border-color: #fde68a; }
        .alert-item.sev-stale { background: #f5f3ff; border-color: #ddd6fe; }
        .alert-main { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; font-size: 12.5px; flex: 1; }
        .alert-meta-right { font-size: 11.5px; color: #475569; text-align: right; min-width: 170px; }
        .alert-ok-banner { display: flex; align-items: center; gap: 10px; padding: 12px 14px; border-radius: 8px; background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; font-size: 13px; font-weight: 500; }

        /* Charts & Top 10 */
        .chart-container { position: relative; width: 100%; }
        .pie-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(290px, 1fr)); gap: 16px; }
        .pie-panel { border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px 16px; background: #f8fafc; display: flex; flex-direction: column; }
        .pie-title { font-size: 14px; font-weight: 700; color: #0f172a; margin: 0 0 2px; }
        .pie-sub { font-size: 11.5px; color: #64748b; margin: 0 0 10px; }
        .pie-canvas-wrap { position: relative; height: 210px; width: 100%; max-width: 230px; margin: 0 auto 12px; cursor: pointer; }
        .pie-empty { height: 210px; display: flex; align-items: center; justify-content: center; text-align: center; font-size: 12px; color: #64748b; }
        .pie-legend { display: flex; flex-direction: column; gap: 5px; margin-top: auto; }
        .pie-legend-row { display: flex; justify-content: space-between; align-items: center; gap: 8px; font-size: 12px; padding: 4px 0; border-bottom: 1px solid #e2e8f0; text-decoration: none; color: inherit; }
        .pie-legend-row:last-child { border-bottom: none; }
        a.pie-legend-row:hover { background: #e2e8f0; padding-left: 4px; padding-right: 4px; border-radius: 4px; }
        .pie-legend-left { display: inline-flex; align-items: center; gap: 7px; color: #334155; }
        .pie-legend-val { font-weight: 600; color: #0f172a; white-space: nowrap; }
        .pie-legend-pct { font-weight: 400; color: #64748b; margin-left: 4px; }
        .pie-dot { width: 11px; height: 11px; border-radius: 3px; flex-shrink: 0; display: inline-block; }

        .top10-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 16px; align-items: start; }
        .top10-panel { border: 1px solid #e2e8f0; border-radius: 8px; overflow: hidden; background: #fff; }
        .top10-head { padding: 10px 14px; font-size: 13.5px; font-weight: 700; border-bottom: 1px solid #e2e8f0; background: #f8fafc; display: flex; justify-content: space-between; align-items: center; }
        .top10-list { list-style: none; margin: 0; padding: 0; }
        .top10-item { display: flex; justify-content: space-between; align-items: center; gap: 10px; padding: 8px 14px; border-bottom: 1px solid #f1f5f9; font-size: 12.5px; }
        .top10-item:last-child { border-bottom: none; }
        .top10-rank { width: 20px; font-weight: 700; color: #64748b; flex-shrink: 0; }
        .top10-info { flex: 1; min-width: 0; }
        .top10-sub { font-size: 11px; line-height: 1.4; color: #64748b; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

        /* Timeline Styles */
        .timeline-list { display: flex; flex-direction: column; gap: 10px; margin-top: 10px; }
        .timeline-row { display: grid; grid-template-columns: 160px 1fr 165px; gap: 12px; align-items: center; }
        @media (max-width: 768px) {
            .timeline-row, .timeline-axis { grid-template-columns: 1fr; gap: 6px; }
        }
        .timeline-host { font-weight: 600; font-size: 12.5px; color: #1e293b; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .timeline-track { position: relative; height: 22px; background: #e2e8f0; border-radius: 6px; overflow: hidden; border: 1px solid #cbd5e1; }
        .timeline-seg { position: absolute; top: 0; bottom: 0; transition: opacity 0.15s; cursor: pointer; }
        .timeline-seg:hover { opacity: 0.82; }
        .seg-on { background: #22c55e; }
        .seg-sleep { background: #f59e0b; }
        .seg-off { background: #475569; }
        .timeline-stats { font-size: 11.5px; color: #475569; text-align: right; white-space: nowrap; }
        .timeline-axis { display: grid; grid-template-columns: 160px 1fr 165px; gap: 12px; margin-bottom: 6px; }
        .timeline-ticks { display: flex; justify-content: space-between; font-size: 11px; color: #64748b; }
        .legend { display: flex; flex-wrap: wrap; gap: 14px; font-size: 12px; color: #475569; }
        .legend-item { display: inline-flex; align-items: center; gap: 6px; }
        .legend-dot { width: 12px; height: 12px; border-radius: 3px; display: inline-block; }
        .notice-muted { background: #f8fafc; border: 1px dashed #cbd5e1; color: #475569; padding: 12px 14px; border-radius: 8px; font-size: 12.5px; }
        details.missing-glpi-box { margin-top: 14px; border: 1px solid #e2e8f0; border-radius: 8px; padding: 10px 14px; background: #f8fafc; }
        details.missing-glpi-box summary { cursor: pointer; font-weight: 600; font-size: 13px; color: #334155; }

        /* Loading Overlay */
        .loading-overlay { position: fixed; inset: 0; background: rgba(15, 23, 42, 0.36); backdrop-filter: blur(2px); z-index: 9999; display: flex; align-items: center; justify-content: center; opacity: 0; pointer-events: none; transition: opacity 0.15s ease; }
        .loading-overlay.active { opacity: 1; pointer-events: all; }
        .loading-box { background: #fff; border-radius: 12px; padding: 18px 24px; box-shadow: 0 12px 30px rgba(15, 23, 42, 0.22); display: flex; align-items: center; gap: 14px; max-width: 90vw; }
        .spinner { width: 26px; height: 26px; border: 3px solid #dbeafe; border-top-color: #2563eb; border-radius: 50%; animation: spin 0.75s linear infinite; flex-shrink: 0; }
        @keyframes spin { to { transform: rotate(360deg); } }
        .loading-title { font-size: 14px; font-weight: 700; color: #0f172a; }
        .loading-sub { font-size: 12px; color: #64748b; margin-top: 2px; }

        /* ===================================================================== */
        /* RESPONSIF LAYAR HP (MAX 640px)                                        */
        /* ===================================================================== */
        @media (max-width: 640px) {
            body { padding: 10px; }
            h1 { font-size: 18px; }
            .subtitle { font-size: 12px; line-height: 1.45; }
            .card { padding: 12px; border-radius: 8px; margin-bottom: 12px; }
            .card-header { gap: 8px; margin-bottom: 10px; }
            .card-header h2 { font-size: 15px; }
            .card-note { font-size: 11.5px; line-height: 1.4; }

            /* KPI jadi 2 kolom ringkas agar tidak terlalu panjang ke bawah */
            .kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; margin-bottom: 12px; }
            .kpi { padding: 10px 12px; }
            .kpi-label { font-size: 10px; }
            .kpi-val { font-size: 18px; }
            .kpi-sub { font-size: 10.5px; }

            /* Tab navigasi tetap 1 baris (bisa digeser horizontal) */
            .tab-bar {
                flex-wrap: nowrap;
                overflow-x: auto;
                -webkit-overflow-scrolling: touch;
                scrollbar-width: none;
                gap: 4px;
                margin-bottom: 12px;
            }
            .tab-bar::-webkit-scrollbar { display: none; }
            .tab-btn {
                flex-shrink: 0;
                padding: 8px 11px;
                font-size: 12.5px;
                white-space: nowrap;
            }

            /* Bar filter & toolbar detail log jadi rapi penuh selebar layar */
            .filters, .export-actions { width: 100%; }
            .filter-group { width: 100%; }
            .filter-group select,
            .filter-group input[type="text"],
            .user-input { width: 100%; max-width: none; font-size: 13px; }
            .month-row { width: 100%; }
            .month-row select { flex: 1; max-width: none; }

            .table-toolbar { flex-direction: column; align-items: stretch; gap: 8px; }
            .inline-form { width: 100%; gap: 6px; }
            .inline-form select { flex: 1; min-width: 0; max-width: none; font-size: 12.5px; }
            .search-input { min-width: 0; width: 100%; max-width: none; flex: 1; font-size: 12.5px; }
            .export-actions .btn { flex: 1; justify-content: center; }

            /* Tabel lebih lega & tulisan tidak patah aneh di layar sempit */
            .table-wrap { max-height: 480px; -webkit-overflow-scrolling: touch; }
            table { font-size: 12px; }
            th, td { padding: 7px 8px; }

            /* Matikan sticky-col di HP agar Hostname tidak menimpa Waktu Event saat digeser */
            th.sticky-col, td.sticky-col {
                position: static;
                box-shadow: none;
                white-space: nowrap;
            }

            /* Cegah baris jadi terlalu tinggi kosong akibat teks Keterangan panjang */
            .msg { min-width: 220px; max-width: 280px; font-size: 11.5px; }
            .msg-short {
                display: -webkit-box;
                -webkit-line-clamp: 2;
                -webkit-box-orient: vertical;
                overflow: hidden;
            }
            .glpi-cell { min-width: 110px; max-width: 160px; font-size: 11.5px; }

            /* Pagination & Alert di HP */
            .pagination-bar { flex-direction: column; align-items: flex-start; gap: 8px; font-size: 12px; }
            .page-btn { min-width: 28px; height: 28px; padding: 0 7px; font-size: 12px; }
            .alert-meta-right { text-align: left; min-width: 0; width: 100%; border-top: 1px dashed #e2e8f0; padding-top: 6px; }
        }
    </style>
</head>
<body>
<!-- LOADING OVERLAY -->
<div class="loading-overlay" id="loadingOverlay" aria-hidden="true">
    <div class="loading-box" role="status" aria-live="polite">
        <div class="spinner"></div>
        <div>
            <div class="loading-title" id="loadingTitle">Memuat data dashboard...</div>
            <div class="loading-sub" id="loadingSub">Mohon tunggu sebentar</div>
        </div>
    </div>
</div>

<div class="container">
    <div class="top-bar">
        <div>
            <h1>Dashboard Monitoring Power Log PC</h1>
            <p class="subtitle">
                Periode aktif: <strong><?= e($periodLabel) ?></strong>
                · <?= $daysWithFiles ?> dari <?= count($rangeDates) ?> hari memiliki file log
                (maks. <?= $totalWindowHours ?> jam/aset)
            </p>
            <span class="glpi-note <?= $glpiBadgeClass ?>"><?= e($glpiLabel) ?></span>
        </div>
        <div class="export-actions">
            <a class="btn btn-outline js-load"
               data-loading-title="Menyinkronkan data dari GLPI..."
               data-loading-sub="Mengambil daftar aset komputer terbaru"
               href="<?= e(buildQueryUrl(['refresh_glpi' => '1', 'export' => null])) ?>">
                &#8635; Refresh GLPI
            </a>
            <a class="btn btn-green" data-no-loading="1" href="<?= e(buildQueryUrl(['export' => 'summary', 'refresh_glpi' => null])) ?>">
                &#11015; Ekspor Rekap (.xlsx)
            </a>
            <a class="btn btn-outline" data-no-loading="1" href="<?= e(buildQueryUrl(['export' => 'events', 'refresh_glpi' => null])) ?>">
                &#11015; Ekspor Event (.xlsx)
            </a>
        </div>
    </div>

    <!-- FILTER RINGKAS + TOGGLE FILTER LANJUTAN -->
    <div class="card">
        <form method="GET" id="globalFilterForm" data-loading-title="Menerapkan filter..." data-loading-sub="Menghitung ulang statistik dan tabel">
            <input type="hidden" name="tab" value="<?= e($activeTab) ?>">
            <input type="hidden" name="ev_range" value="<?= e($evRange) ?>">
            <?php if ($selectedHost !== ''): ?><input type="hidden" name="host" value="<?= e($selectedHost) ?>"><?php endif; ?>
            <?php if ($showRawDup): ?><input type="hidden" name="raw_dup" value="1"><?php endif; ?>
            <?php if ($pcPer !== 50): ?><input type="hidden" name="pc_per" value="<?= $pcPer ?>"><?php endif; ?>
            <?php if ($evPer !== 50): ?><input type="hidden" name="ev_per" value="<?= $evPer ?>"><?php endif; ?>
            <?php if ($alPer !== 25): ?><input type="hidden" name="al_per" value="<?= $alPer ?>"><?php endif; ?>
            <?php if ($pcSort !== 'alerts'): ?><input type="hidden" name="pc_sort" value="<?= e($pcSort) ?>"><?php endif; ?>
            <?php if ($pcSort !== 'alerts' || $pcDir !== 'desc'): ?><input type="hidden" name="pc_dir" value="<?= e($pcDir) ?>"><?php endif; ?>
            <?php if ($evSort !== 'time'): ?><input type="hidden" name="ev_sort" value="<?= e($evSort) ?>"><?php endif; ?>
            <?php if ($evSort !== 'time' || $evDir !== 'desc'): ?><input type="hidden" name="ev_dir" value="<?= e($evDir) ?>"><?php endif; ?>
            <?php if ($pcQuery !== ''): ?><input type="hidden" name="pc_q" value="<?= e($pcQuery) ?>"><?php endif; ?>
            <?php if ($evQuery !== ''): ?><input type="hidden" name="ev_q" value="<?= e($evQuery) ?>"><?php endif; ?>

            <!-- BARIS FILTER UTAMA (RINGKAS) -->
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
                    <select name="date" id="date">
                        <?php foreach ($dateOptions as $d): ?>
                            <?php
                                $hasFile = in_array($d, $availableDates, true);
                                $label   = $d . ($d === $todayDate ? ' (Hari Ini)' : '') . (!$hasFile ? ' - belum ada log' : '');
                            ?>
                            <option value="<?= e($d) ?>" <?= $d === $selectedDate ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- FILTER BULAN JANUARI - DESEMBER + TAHUN -->
                <div class="filter-group <?= $mode !== 'monthly' ? 'hidden' : '' ?>" id="group-month">
                    <label for="month_num">Bulan &amp; Tahun</label>
                    <div class="month-row">
                        <select name="month_num" id="month_num">
                            <?php foreach ($monthNamesId as $mNum => $mLabel): ?>
                                <option value="<?= sprintf('%02d', $mNum) ?>" <?= $mNum === $selectedMonthNum ? 'selected' : '' ?>>
                                    <?= e($mLabel) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <select name="month_year" id="month_year" aria-label="Tahun">
                            <?php foreach ($yearOptions as $yOpt): ?>
                                <option value="<?= $yOpt ?>" <?= $yOpt === $selectedYear ? 'selected' : '' ?>>
                                    <?= $yOpt ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="filter-group">
                    <label for="location">Location (GLPI)</label>
                    <select name="location" id="location">
                        <option value="">Semua Location</option>
                        <option value="<?= e($glpiNoneToken) ?>" <?= $selectedLocation === $glpiNoneToken ? 'selected' : '' ?>>(Tanpa Location)</option>
                        <?php foreach ($locationsList as $loc): ?>
                            <option value="<?= e($loc) ?>" <?= strcasecmp($loc, $selectedLocation) === 0 ? 'selected' : '' ?>><?= e($loc) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="filter-group">
                    <label for="user">User (GLPI)</label>
                    <input type="text"
                           name="user"
                           id="user"
                           class="user-input"
                           list="userList"
                           value="<?= e($selectedUser === $glpiNoneToken ? '(Tanpa User)' : $selectedUser) ?>"
                           placeholder="Ketik nama user..."
                           autocomplete="off">
                    <datalist id="userList">
                        <option value="(Tanpa User)"></option>
                        <?php foreach ($usersList as $usr): ?>
                            <option value="<?= e($usr) ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                </div>

                <button type="submit" class="btn btn-primary">Terapkan Filter</button>

                <button type="button"
                        id="toggleAdvFilterBtn"
                        class="btn btn-outline <?= $advActiveCount > 0 ? 'btn-active' : '' ?>"
                        aria-expanded="false"
                        aria-controls="advancedFilterPanel">
                    Filter Lanjutan
                    <?php if ($advActiveCount > 0): ?>
                        <span class="adv-badge"><?= $advActiveCount ?></span>
                    <?php endif; ?>
                    <span id="advFilterArrow">&#9662;</span>
                </button>

                <a class="btn btn-outline js-load"
                   href="<?= e(buildQueryUrl(['mode' => 'daily', 'date' => $todayDate, 'month' => null, 'month_num' => null, 'month_year' => null, 'export' => null, 'refresh_glpi' => null])) ?>">
                    Hari Ini
                </a>
            </div>

            <!-- PANEL LIPAT FILTER LANJUTAN & AMBANG BATAS -->
            <div class="adv-panel hidden" id="advancedFilterPanel">
                <div class="adv-section-title">Filter Tambahan</div>
                <div class="filters">
                    <div class="filter-group">
                        <label for="group">Group (GLPI)</label>
                        <select name="group" id="group">
                            <option value="">Semua Group</option>
                            <option value="<?= e($glpiNoneToken) ?>" <?= $selectedGroup === $glpiNoneToken ? 'selected' : '' ?>>(Tanpa Group)</option>
                            <?php foreach ($groupsList as $grp): ?>
                                <option value="<?= e($grp) ?>" <?= strcasecmp($grp, $selectedGroup) === 0 ? 'selected' : '' ?>><?= e($grp) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="filter-group">
                        <label for="alert_filter">Status Peringatan (Rekap)</label>
                        <select name="alert_filter" id="alert_filter">
                            <option value="">Semua Aset</option>
                            <option value="any"            <?= $selectedAlertFilter === 'any'            ? 'selected' : '' ?>>Hanya Bermasalah</option>
                            <option value="danger"         <?= $selectedAlertFilter === 'danger'         ? 'selected' : '' ?>>Kritis</option>
                            <option value="frequent_crash" <?= $selectedAlertFilter === 'frequent_crash' ? 'selected' : '' ?>>Sering Crash</option>
                            <option value="long_uptime"    <?= $selectedAlertFilter === 'long_uptime'    ? 'selected' : '' ?>>Nyala Terlalu Lama</option>
                            <option value="stale_report"   <?= $selectedAlertFilter === 'stale_report'   ? 'selected' : '' ?>>Belum Melapor</option>
                            <option value="normal"         <?= $selectedAlertFilter === 'normal'         ? 'selected' : '' ?>>Normal Saja</option>
                        </select>
                    </div>

                    <div class="filter-group">
                        <label for="cat">Kategori Event</label>
                        <select name="cat" id="cat">
                            <option value="">Semua Kategori</option>
                            <option value="startup"   <?= $selectedCat === 'startup'   ? 'selected' : '' ?>>Startup (12, 6005)</option>
                            <option value="shutdown"  <?= $selectedCat === 'shutdown'  ? 'selected' : '' ?>>Shutdown (13, 6006, 1074)</option>
                            <option value="sleep"     <?= $selectedCat === 'sleep'     ? 'selected' : '' ?>>Sleep / Standby (42, 506)</option>
                            <option value="wake"      <?= $selectedCat === 'wake'      ? 'selected' : '' ?>>Wake / Bangun (1, 107, 507)</option>
                            <option value="crash"     <?= $selectedCat === 'crash'     ? 'selected' : '' ?>>Crash / Mati Mendadak (41, 6008)</option>
                            <option value="uptime"    <?= $selectedCat === 'uptime'    ? 'selected' : '' ?>>Uptime Harian (6013)</option>
                            <option value="heartbeat" <?= $selectedCat === 'heartbeat' ? 'selected' : '' ?>>Heartbeat / Aktif Harian (9000)</option>
                        </select>
                    </div>

                    <div class="filter-group <?= $mode !== 'daily' ? 'hidden' : '' ?>" id="group-all24h">
                        <label style="display:inline-flex; align-items:center; gap:5px; cursor:pointer; padding:7px 0;">
                            <input type="checkbox" name="all24h" value="1" <?= $showAll24h ? 'checked' : '' ?>>
                            Sertakan log kemarin (24 jam)
                        </label>
                    </div>
                </div>

                <hr class="adv-divider">

                <div class="adv-section-title">Pengaturan Ambang Batas Peringatan</div>
                <div class="filters">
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
                    <button type="submit" class="btn btn-primary btn-sm">Simpan &amp; Terapkan</button>
                </div>
            </div>
        </form>

        <?php if (!empty($activeChips)): ?>
            <div class="chips-bar">
                <span class="card-note">Filter aktif:</span>
                <?php foreach ($activeChips as $chip): ?>
                    <a class="chip js-load" href="<?= e(buildQueryUrl(array_merge($chip['clear'], ['export' => null, 'refresh_glpi' => null]))) ?>">
                        <?= e($chip['label']) ?> &times;
                    </a>
                <?php endforeach; ?>
                <a class="chip chip-reset js-load" href="?mode=<?= e($mode) ?>&amp;tab=<?= e($activeTab) ?>">Reset Semua Filter</a>
            </div>
        <?php endif; ?>
    </div>

    <!-- KPI CARDS (TERMASUK CAKUPAN ASET GLPI VS LOG MASUK) -->
    <div class="kpi-grid">
        <a class="kpi indigo js-load" href="<?= e(buildQueryUrl(['tab' => 'alerts', 'export' => null, 'refresh_glpi' => null])) ?>">
            <div class="kpi-label">Cakupan Aset GLPI</div>
            <?php if ($glpiStatus['ok'] && $glpiTotalMatched > 0): ?>
                <div class="kpi-val"><?= $coveragePct ?>%</div>
                <div class="kpi-sub">
                    <?= number_format($glpiReportedInPeriod, 0, ',', '.') ?> / <?= number_format($glpiTotalMatched, 0, ',', '.') ?> aset melapor
                    <?= $outsideGlpiCount > 0 ? ' · +' . number_format($outsideGlpiCount, 0, ',', '.') . ' di luar GLPI' : '' ?>
                </div>
                <div class="progress-track">
                    <div class="progress-fill" style="width: <?= min(100, max(0, $coveragePct)) ?>%;"></div>
                </div>
            <?php elseif ($glpiStatus['ok']): ?>
                <div class="kpi-val">0</div>
                <div class="kpi-sub">Tidak ada aset GLPI cocok filter</div>
            <?php else: ?>
                <div class="kpi-val">-</div>
                <div class="kpi-sub">GLPI belum terhubung</div>
            <?php endif; ?>
        </a>

        <a class="kpi js-load" href="<?= e(buildQueryUrl(['tab' => 'summary', 'export' => null, 'refresh_glpi' => null])) ?>">
            <div class="kpi-label">PC Melapor (Periode)</div>
            <div class="kpi-val"><?= number_format($totalPC, 0, ',', '.') ?></div>
            <div class="kpi-sub"><?= e($periodLabel) ?></div>
        </a>

        <div class="kpi green">
            <div class="kpi-label"><?= $totalPC === 1 ? 'Total Durasi Nyala' : 'Rata-rata Nyala / PC' ?></div>
            <div class="kpi-val"><?= formatDuration($avgOnPerPcSec) ?></div>
            <div class="kpi-sub">
                <?= $daysWithFiles > 0 ? '~' . formatDuration((int)round($avgOnPerPcSec / $daysWithFiles)) . ' per hari log' : 'Belum ada data log' ?>
            </div>
        </div>

        <a class="kpi <?= $totalAlertsAll > 0 ? 'amber' : 'green' ?> js-load" href="<?= e(buildQueryUrl(['tab' => 'alerts', 'export' => null, 'refresh_glpi' => null])) ?>">
            <div class="kpi-label">Peringatan Aktif</div>
            <div class="kpi-val"><?= number_format($totalAlertsAll, 0, ',', '.') ?></div>
            <div class="kpi-sub"><?= $totalAlertsAll > 0 ? 'Klik untuk detail alert' : 'Semua aset normal' ?></div>
        </a>

        <a class="kpi slate js-load" href="<?= e(buildQueryUrl(['tab' => 'events', 'export' => null, 'refresh_glpi' => null])) ?>">
            <div class="kpi-label">Total Event Terfilter</div>
            <div class="kpi-val"><?= number_format($totalEvents, 0, ',', '.') ?></div>
            <div class="kpi-sub"><?= e($evRangeLabels[$evRange]) ?></div>
        </a>

        <a class="kpi red js-load" href="<?= e(buildQueryUrl(['tab' => 'summary', 'alert_filter' => 'frequent_crash', 'pc_page' => 1, 'export' => null, 'refresh_glpi' => null])) ?>">
            <div class="kpi-label">Mati Mendadak (Crash)</div>
            <div class="kpi-val"><?= number_format($totalCrash, 0, ',', '.') ?></div>
            <div class="kpi-sub">Event ID 41 &amp; 6008</div>
        </a>
    </div>

    <!-- NAVIGASI TAB -->
    <div class="tab-bar" role="tablist">
        <button type="button" class="tab-btn <?= $activeTab === 'overview' ? 'active' : '' ?>" data-tab="overview">
            Ringkasan
        </button>
        <button type="button" class="tab-btn <?= $activeTab === 'alerts' ? 'active' : '' ?>" data-tab="alerts">
            Peringatan
            <span class="tab-count <?= $hasDangerAlert ? 'count-danger' : ($totalAlertsAll > 0 ? 'count-warn' : '') ?>">
                <?= number_format($totalAlertsAll, 0, ',', '.') ?>
            </span>
        </button>
        <button type="button" class="tab-btn <?= $activeTab === 'summary' ? 'active' : '' ?>" data-tab="summary">
            Rekap Aset
            <span class="tab-count"><?= number_format($totalRekapRows, 0, ',', '.') ?></span>
        </button>
        <button type="button" class="tab-btn <?= $activeTab === 'events' ? 'active' : '' ?>" data-tab="events">
            Detail Log Event
            <span class="tab-count"><?= number_format($totalEvents, 0, ',', '.') ?></span>
        </button>
    </div>

    <!-- ================================================================ -->
    <!-- TAB 1: RINGKASAN (PIE DIAGRAM, TOP 10 LOKASI/GROUP, TOP 10 PC)    -->
    <!-- ================================================================ -->
    <section class="tab-panel <?= $activeTab === 'overview' ? 'active' : '' ?>" id="tab-overview">
        <div class="card">
            <div class="card-header">
                <h2>
                    Ringkasan Visual (Pie Diagram) —
                    <?= $mode === 'daily' ? 'Harian' : ($mode === 'weekly' ? 'Mingguan' : 'Bulanan') ?>
                </h2>
                <span class="card-note">
                    <?php if ($mode === 'daily'): ?>
                        <?= number_format($totalPC, 0, ',', '.') ?> aset · 00:00 – <?= e(date('H:i', $dailyWindowEnd)) ?> (<?= $totalWindowHours ?> jam/aset) · Klik irisan untuk filter Rekap
                    <?php else: ?>
                        <?= number_format($totalPC, 0, ',', '.') ?> aset · <?= $daysWithFiles ?> hari berlog (maks. <?= $totalWindowHours ?> jam/aset) · Klik irisan untuk filter Rekap
                    <?php endif; ?>
                </span>
            </div>

            <?php if (empty($basePcSummary)): ?>
                <div class="empty">Belum ada data log yang cocok dengan filter pada periode <?= e($periodLabel) ?>.</div>
            <?php else: ?>
                <div class="pie-grid">
                    <!-- PIE 1 -->
                    <div class="pie-panel">
                        <h3 class="pie-title">Proporsi Total Durasi Daya</h3>
                        <p class="pie-sub">
                            <?= $totalPC === 1
                                ? 'Total durasi aset terpilih'
                                : 'Gabungan ' . number_format($totalPC, 0, ',', '.') . ' aset (' . formatDurationLarge($totalDurAllSec) . ')' ?>
                        </p>
                        <?php if ($totalDurAllSec > 0): ?>
                            <div class="pie-canvas-wrap">
                                <canvas id="pieDurationChart"></canvas>
                            </div>
                        <?php else: ?>
                            <div class="pie-empty">Belum ada durasi tercatat pada rentang waktu ini.</div>
                        <?php endif; ?>
                        <div class="pie-legend">
                            <?php foreach ($pieDurationRows as $item): ?>
                                <?php $pct = $totalDurAllSec > 0 ? round(($item['value'] / $totalDurAllSec) * 100, 1) : 0; ?>
                                <div class="pie-legend-row">
                                    <span class="pie-legend-left">
                                        <span class="pie-dot" style="background:<?= e($item['color']) ?>;"></span>
                                        <?= e($item['label']) ?>
                                    </span>
                                    <span class="pie-legend-val">
                                        <?= formatDurationLarge($item['value']) ?>
                                        <span class="pie-legend-pct">(<?= $pct ?>%)</span>
                                    </span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- PIE 2 -->
                    <div class="pie-panel">
                        <h3 class="pie-title">Status Terakhir Aset</h3>
                        <p class="pie-sub">Berdasarkan event terakhir tiap aset (klik baris/irisan untuk filter)</p>
                        <div class="pie-canvas-wrap">
                            <canvas id="pieStatusChart"></canvas>
                        </div>
                        <div class="pie-legend">
                            <?php foreach ($pieStatusRows as $item): ?>
                                <?php $pct = $totalPC > 0 ? round(($item['value'] / $totalPC) * 100, 1) : 0; ?>
                                <a class="pie-legend-row js-load" href="<?= e(buildQueryUrl(['tab' => 'summary', 'last_state' => $item['key'], 'pc_page' => 1, 'export' => null, 'refresh_glpi' => null])) ?>">
                                    <span class="pie-legend-left">
                                        <span class="pie-dot" style="background:<?= e($item['color']) ?>;"></span>
                                        <?= e($item['label']) ?>
                                    </span>
                                    <span class="pie-legend-val">
                                        <?= number_format($item['value'], 0, ',', '.') ?> aset
                                        <span class="pie-legend-pct">(<?= $pct ?>%)</span>
                                    </span>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- PIE 3 -->
                    <div class="pie-panel">
                        <h3 class="pie-title">Distribusi % Nyala per Aset</h3>
                        <p class="pie-sub">Sebaran lama waktu menyala dibanding total rentang</p>
                        <div class="pie-canvas-wrap">
                            <canvas id="pieBucketChart"></canvas>
                        </div>
                        <div class="pie-legend">
                            <?php foreach ($pieBucketRows as $item): ?>
                                <?php $pct = $totalPC > 0 ? round(($item['value'] / $totalPC) * 100, 1) : 0; ?>
                                <a class="pie-legend-row js-load" href="<?= e(buildQueryUrl(['tab' => 'summary', 'on_bucket' => $item['key'], 'pc_page' => 1, 'export' => null, 'refresh_glpi' => null])) ?>">
                                    <span class="pie-legend-left">
                                        <span class="pie-dot" style="background:<?= e($item['color']) ?>;"></span>
                                        <?= e($item['label']) ?>
                                    </span>
                                    <span class="pie-legend-val">
                                        <?= number_format($item['value'], 0, ',', '.') ?> aset
                                        <span class="pie-legend-pct">(<?= $pct ?>%)</span>
                                    </span>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <hr style="border:none; border-top:1px solid #e2e8f0; margin: 20px 0 14px;">

                <?php if ($mode === 'daily'): ?>
                    <?php if ($showTimeline): ?>
                        <div class="card-header" style="margin-bottom: 10px;">
                            <h2 style="font-size: 14.5px;">Timeline 24 Jam (Arahkan kursor untuk detail jam)</h2>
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
                                <span>00:00</span><span>04:00</span><span>08:00</span><span>12:00</span><span>16:00</span><span>20:00</span><span>24:00</span>
                            </div>
                            <div></div>
                        </div>
                        <div class="timeline-list">
                            <?php foreach ($powerDurations as $d): ?>
                                <div class="timeline-row">
                                    <div class="timeline-host" title="<?= e($d['hostname']) ?>"><?= e($d['hostname']) ?></div>
                                    <div class="timeline-track">
                                        <?php foreach ($d['segments'] as $seg): ?>
                                            <?php
                                                $label = $stateLabels[$seg['state']] ?? $seg['state'];
                                                $tip   = sprintf('%s | %s – %s (%s)', $label, date('H:i', $seg['start']), date('H:i', $seg['end']), formatDuration($seg['dur']));
                                            ?>
                                            <div class="timeline-seg seg-<?= e($seg['state']) ?>"
                                                 style="left: <?= number_format($seg['left_pct'], 4, '.', '') ?>%; width: <?= number_format($seg['width_pct'], 4, '.', '') ?>%;"
                                                 title="<?= e($tip) ?>"></div>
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
                        <div class="notice-muted">
                            Timeline 24 jam disembunyikan otomatis karena jumlah aset mencapai <strong><?= number_format(count($powerDurations), 0, ',', '.') ?></strong> (batas tampil: <?= $timelineLimit ?> aset).
                            Saring berdasarkan <strong>Location / Group / User</strong> atau klik nama PC di Tab <strong>Rekap Aset</strong> untuk melihat timeline detailnya.
                        </div>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="card-header" style="margin-bottom: 10px;">
                        <h2 style="font-size: 14.5px;">
                            <?= $totalPC === 1 ? 'Tren Harian Aset Terpilih' : 'Tren Harian (Rata-rata Jam per Aset per Hari)' ?>
                        </h2>
                        <span class="card-note">Tanggal tanpa file log bernilai 0</span>
                    </div>
                    <div class="chart-container" style="height: 260px;">
                        <canvas id="dailyTrendChart"></canvas>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <!-- GRAFIK BATANG TOP 10 LOCATION / GROUP -->
        <div class="card">
            <div class="card-header">
                <div>
                    <h2 id="topUnitChartTitle">Sebaran Aset: Top 10 Location</h2>
                    <span class="card-note">Perbandingan aset Normal, Bermasalah (Alert), dan Belum Melapor (GLPI) · Klik batang untuk memfilter</span>
                </div>
                <div class="seg-switch" role="group" aria-label="Pilih dimensi pengelompokan">
                    <button type="button" class="seg-btn active" data-unit-dim="location">Location</button>
                    <button type="button" class="seg-btn" data-unit-dim="group">Group</button>
                </div>
            </div>
            <?php if (!$hasTopUnitData): ?>
                <div class="empty">Belum ada data Location atau Group yang dapat ditampilkan pada periode ini.</div>
            <?php else: ?>
                <div class="chart-container" id="topUnitChartWrap" style="height: 310px; cursor: pointer;">
                    <canvas id="topUnitBarChart"></canvas>
                </div>
            <?php endif; ?>
        </div>

        <!-- KARTU TOP 10 ASET EKSTREM -->
        <div class="card">
            <div class="card-header">
                <h2>Top 10 Aset Ekstrem</h2>
                <span class="card-note">Menampilkan outlier yang mudah tersembunyi di dalam Pie Diagram</span>
            </div>
            <div class="top10-grid">
                <!-- TOP 10 CRASH -->
                <div class="top10-panel">
                    <div class="top10-head">
                        <span>Crash Terbanyak</span>
                        <span class="badge badge-danger">Event 41/6008</span>
                    </div>
                    <?php if (empty($topCrash)): ?>
                        <div class="empty" style="padding:18px;">Tidak ada crash tercatat.</div>
                    <?php else: ?>
                        <ul class="top10-list">
                            <?php foreach ($topCrash as $i => $item): ?>
                                <?php $subText = formatTop10Subtitle($item['glpi_location'] ?? '-', $item['glpi_user'] ?? '-', $item['client_ip'] ?? '-'); ?>
                                <li class="top10-item">
                                    <span class="top10-rank"><?= $i + 1 ?>.</span>
                                    <div class="top10-info">
                                        <a class="host-link js-load" href="<?= e(buildQueryUrl(['tab' => 'events', 'host' => $item['hostname'], 'cat' => 'crash', 'ev_page' => 1, 'export' => null, 'refresh_glpi' => null])) ?>">
                                            <?= e($item['hostname']) ?>
                                        </a>
                                        <div class="top10-sub" title="<?= e($subText) ?>"><?= e($subText) ?></div>
                                    </div>
                                    <span class="badge badge-danger"><?= $item['crash_count'] ?>x</span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>

                <!-- TOP 10 NYALA TERLAMA -->
                <div class="top10-panel">
                    <div class="top10-head">
                        <span>Nyala Berturut-turut Terlama</span>
                        <span class="badge badge-warning">&ge; <?= $maxOnHours ?>j</span>
                    </div>
                    <?php if (empty($topUptime)): ?>
                        <div class="empty" style="padding:18px;">Belum ada durasi nyala.</div>
                    <?php else: ?>
                        <ul class="top10-list">
                            <?php foreach ($topUptime as $i => $item): ?>
                                <?php
                                    $isOver  = $item['max_on_streak_sec'] >= $maxOnThresholdSec;
                                    $subText = formatTop10Subtitle($item['glpi_location'] ?? '-', $item['glpi_user'] ?? '-', $item['client_ip'] ?? '-');
                                ?>
                                <li class="top10-item">
                                    <span class="top10-rank"><?= $i + 1 ?>.</span>
                                    <div class="top10-info">
                                        <a class="host-link js-load" href="<?= e(buildQueryUrl(['tab' => 'summary', 'host' => $item['hostname'], 'pc_page' => 1, 'export' => null, 'refresh_glpi' => null])) ?>">
                                            <?= e($item['hostname']) ?>
                                        </a>
                                        <div class="top10-sub" title="<?= e($subText) ?>"><?= e($subText) ?></div>
                                    </div>
                                    <span class="badge <?= $isOver ? 'badge-warning' : '' ?>" style="<?= $isOver ? '' : 'background:#f1f5f9; color:#334155;' ?>">
                                        <?= formatDuration($item['max_on_streak_sec']) ?>
                                    </span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>

                <!-- TOP 10 PALING LAMA TIDAK MELAPOR -->
                <div class="top10-panel">
                    <div class="top10-head">
                        <span>Paling Lama Tidak Melapor</span>
                        <span class="badge badge-stale">&ge; <?= $staleReportDays ?> hr</span>
                    </div>
                    <?php if (empty($topStale)): ?>
                        <div class="empty" style="padding:18px;">Belum ada riwayat lapor PC.</div>
                    <?php else: ?>
                        <ul class="top10-list">
                            <?php foreach ($topStale as $i => $item): ?>
                                <?php
                                    $isStale   = $item['elapsed_sec'] >= $staleThresholdSec;
                                    $staleLoc  = trim((string)($item['glpi_location'] ?? ''));
                                    $staleSub  = ($staleLoc !== '' && $staleLoc !== '-' ? $staleLoc . ' · ' : '')
                                        . 'Push: ' . $item['last_report'];
                                ?>
                                <li class="top10-item">
                                    <span class="top10-rank"><?= $i + 1 ?>.</span>
                                    <div class="top10-info">
                                        <a class="host-link js-load" href="<?= e(buildQueryUrl(['tab' => 'events', 'host' => $item['hostname'], 'ev_range' => '1m', 'ev_page' => 1, 'export' => null, 'refresh_glpi' => null])) ?>">
                                            <?= e($item['hostname']) ?>
                                        </a>
                                        <div class="top10-sub" title="<?= e($staleSub) ?>"><?= e($staleSub) ?></div>
                                    </div>
                                    <span class="badge <?= $isStale ? 'badge-stale' : 'badge-ok' ?>">
                                        <?= formatDaysHours($item['elapsed_sec']) ?>
                                    </span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </section>

    <!-- ================================================================ -->
    <!-- TAB 2: PERINGATAN (ALERT CENTER + GROUPING LOKASI + GLPI PASIF)   -->
    <!-- ================================================================ -->
    <section class="tab-panel <?= $activeTab === 'alerts' ? 'active' : '' ?>" id="tab-alerts">
        <div class="card alert-card <?= $totalAlertsAll === 0 ? 'all-ok' : ($hasDangerAlert ? 'has-danger' : '') ?>">
            <div class="card-header">
                <div>
                    <h2>Indikator Peringatan (Alert)</h2>
                    <span class="card-note">
                        Aturan: Nyala &ge; <?= $maxOnHours ?>j berturut-turut · Crash &ge; <?= $minCrashCount ?>x · Tidak melapor &ge; <?= $staleReportDays ?> hari
                    </span>
                </div>
                <form method="GET" class="inline-form">
                    <?php foreach ($_GET as $k => $v): ?>
                        <?php if ($k === 'al_per' || $k === 'al_page' || $k === 'tab' || $k === 'export' || $k === 'refresh_glpi' || is_array($v)) continue; ?>
                        <input type="hidden" name="<?= e((string)$k) ?>" value="<?= e((string)$v) ?>">
                    <?php endforeach; ?>
                    <input type="hidden" name="tab" value="alerts">
                    <input type="hidden" name="al_page" value="1">
                    <label for="al_per" style="margin:0;">Per halaman:</label>
                    <select name="al_per" id="al_per" class="js-auto-submit">
                        <?php foreach ($perPageOptions as $opt): ?>
                            <option value="<?= $opt ?>" <?= $alPer === $opt ? 'selected' : '' ?>><?= $opt ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>

            <?php if ($totalAlertsAll === 0): ?>
                <div class="alert-ok-banner">
                    <span>&#10004;</span>
                    <span>Semua aset yang cocok dengan filter berada dalam kondisi normal.</span>
                </div>
            <?php else: ?>
                <div class="alert-pills">
                    <a class="pill-link js-load <?= $selectedAlertType === '' ? 'active' : '' ?>"
                       href="<?= e(buildQueryUrl(['tab' => 'alerts', 'alert_type' => null, 'al_page' => 1, 'export' => null, 'refresh_glpi' => null])) ?>">
                        Semua (<?= number_format($totalAlertsAll, 0, ',', '.') ?>)
                    </a>
                    <a class="pill-link js-load <?= $selectedAlertType === 'frequent_crash' ? 'active' : '' ?>"
                       href="<?= e(buildQueryUrl(['tab' => 'alerts', 'alert_type' => 'frequent_crash', 'al_page' => 1, 'export' => null, 'refresh_glpi' => null])) ?>">
                        Sering Crash (<?= number_format($alertCountsByType['frequent_crash'], 0, ',', '.') ?>)
                    </a>
                    <a class="pill-link js-load <?= $selectedAlertType === 'long_uptime' ? 'active' : '' ?>"
                       href="<?= e(buildQueryUrl(['tab' => 'alerts', 'alert_type' => 'long_uptime', 'al_page' => 1, 'export' => null, 'refresh_glpi' => null])) ?>">
                        Nyala Terlalu Lama (<?= number_format($alertCountsByType['long_uptime'], 0, ',', '.') ?>)
                    </a>
                    <a class="pill-link js-load <?= $selectedAlertType === 'stale_report' ? 'active' : '' ?>"
                       href="<?= e(buildQueryUrl(['tab' => 'alerts', 'alert_type' => 'stale_report', 'al_page' => 1, 'export' => null, 'refresh_glpi' => null])) ?>">
                        Belum Melapor (<?= number_format($alertCountsByType['stale_report'], 0, ',', '.') ?>)
                    </a>
                </div>

                <?php if (!empty($alertsByLocation)): ?>
                    <div class="loc-summary">
                        <span class="card-note">Sebaran lokasi teratas:</span>
                        <?php foreach (array_slice($alertsByLocation, 0, 10, true) as $locName => $cnt): ?>
                            <?php $locFilterVal = $locName === 'Tanpa Lokasi' ? $glpiNoneToken : $locName; ?>
                            <a class="loc-chip js-load"
                               href="<?= e(buildQueryUrl(['tab' => 'alerts', 'location' => $locFilterVal, 'al_page' => 1, 'export' => null, 'refresh_glpi' => null])) ?>">
                                <?= e($locName) ?>: <strong><?= number_format($cnt, 0, ',', '.') ?></strong>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <div class="alert-list">
                    <?php if (empty($pagedAlerts)): ?>
                        <div class="empty">Tidak ada peringatan untuk jenis filter ini.</div>
                    <?php else: ?>
                        <?php foreach ($pagedAlerts as $al): ?>
                            <?php
                                $badgeClass = $al['severity'] === 'danger'
                                    ? 'badge-danger'
                                    : ($al['severity'] === 'stale' ? 'badge-stale' : 'badge-warning');
                            ?>
                            <div class="alert-item sev-<?= e($al['severity']) ?>">
                                <div class="alert-main">
                                    <span class="badge <?= $badgeClass ?>"><?= e($al['type_label']) ?></span>
                                    <a class="host-link js-load"
                                       href="<?= e(buildQueryUrl(['tab' => 'events', 'host' => $al['hostname'], 'ev_range' => ($al['type'] === 'stale_report' ? '1m' : $evRange), 'ev_page' => 1, 'export' => null, 'refresh_glpi' => null])) ?>"
                                       title="Lihat Detail Log Event aset ini">
                                        <?= e($al['hostname']) ?>
                                    </a>
                                    <span style="color:#334155;"><?= e($al['detail']) ?></span>
                                </div>
                                <div class="alert-meta-right">
                                    <div>IP: <?= e($al['client_ip']) ?> · User: <strong><?= e($al['glpi_user']) ?></strong></div>
                                    <div>Loc: <?= e($al['glpi_location']) ?> · Grp: <?= e($al['glpi_group']) ?></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

                <?= renderPagination($alPage, $alTotalPages, $totalAlertsFiltered, $alPer, 'al_page', 'alerts') ?>
            <?php endif; ?>

            <?php if ($glpiStatus['ok'] && !empty($glpiMissingInPeriod)): ?>
                <details class="missing-glpi-box">
                    <summary>
                        Aset GLPI Belum Melapor pada Periode Ini:
                        <?= number_format(count($glpiMissingInPeriod), 0, ',', '.') ?> aset
                        (<?= number_format(count($glpiNeverReportedList), 0, ',', '.') ?> belum pernah kirim di <?= $alertDefaults['lookback_log_files'] ?> file log terakhir)
                    </summary>
                    <p class="card-note" style="margin:8px 0;">
                        Menampilkan maksimal 100 aset pertama di browser. Untuk daftar lengkap, klik <strong>Ekspor Rekap (.xlsx)</strong> dan buka sheet <em>GLPI Belum Ada Log</em>.
                    </p>
                    <div class="table-wrap" style="max-height:320px;">
                        <table>
                            <thead>
                                <tr>
                                    <th>Hostname GLPI</th>
                                    <th>User</th>
                                    <th>Location</th>
                                    <th>Group</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach (array_slice($glpiMissingInPeriod, 0, 100) as $mg): ?>
                                    <tr>
                                        <td><strong><?= e($mg['hostname']) ?></strong></td>
                                        <td><?= e($mg['user']) ?></td>
                                        <td><?= e($mg['location']) ?></td>
                                        <td><?= e($mg['group']) ?></td>
                                        <td><?= e($mg['status_log']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </details>
            <?php endif; ?>
        </div>
    </section>

    <!-- ================================================================ -->
    <!-- TAB 3: REKAP ASET (GLPI + SEARCH + SORTING + PAGINASI)           -->
    <!-- ================================================================ -->
    <section class="tab-panel <?= $activeTab === 'summary' ? 'active' : '' ?>" id="tab-summary">
        <div class="card">
            <div class="card-header">
                <div>
                    <h2>Rekap Aktivitas per Aset</h2>
                    <span class="card-note">Klik judul kolom untuk mengurutkan · Kolom Hostname terkunci saat digeser horizontal</span>
                </div>
                <a class="btn btn-outline" data-no-loading="1" href="<?= e(buildQueryUrl(['export' => 'summary', 'refresh_glpi' => null])) ?>">
                    &#11015; Unduh Rekap (.xlsx)
                </a>
            </div>

            <div class="table-toolbar">
                <form method="GET" class="inline-form" style="flex:1;">
                    <?php foreach ($_GET as $k => $v): ?>
                        <?php if ($k === 'pc_q' || $k === 'pc_per' || $k === 'pc_page' || $k === 'tab' || $k === 'export' || $k === 'refresh_glpi' || is_array($v)) continue; ?>
                        <input type="hidden" name="<?= e((string)$k) ?>" value="<?= e((string)$v) ?>">
                    <?php endforeach; ?>
                    <input type="hidden" name="tab" value="summary">
                    <input type="hidden" name="pc_page" value="1">
                    <input type="text" name="pc_q" class="search-input" value="<?= e($pcQuery) ?>" placeholder="Cari host, IP, user, lokasi...">
                    <button type="submit" class="btn btn-primary btn-sm">Cari</button>
                    <?php if ($pcQuery !== ''): ?>
                        <a class="btn btn-outline btn-sm js-load" href="<?= e(buildQueryUrl(['tab' => 'summary', 'pc_q' => null, 'pc_page' => 1])) ?>">Reset</a>
                    <?php endif; ?>
                </form>

                <form method="GET" class="inline-form">
                    <?php foreach ($_GET as $k => $v): ?>
                        <?php if ($k === 'pc_per' || $k === 'pc_page' || $k === 'tab' || $k === 'export' || $k === 'refresh_glpi' || is_array($v)) continue; ?>
                        <input type="hidden" name="<?= e((string)$k) ?>" value="<?= e((string)$v) ?>">
                    <?php endforeach; ?>
                    <input type="hidden" name="tab" value="summary">
                    <input type="hidden" name="pc_page" value="1">
                    <label for="pc_per" style="margin:0;">Baris/hal:</label>
                    <select name="pc_per" id="pc_per" class="js-auto-submit">
                        <?php foreach ($perPageOptions as $opt): ?>
                            <option value="<?= $opt ?>" <?= $pcPer === $opt ? 'selected' : '' ?>><?= $opt ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <?= renderSortHeader('Hostname', 'hostname', $pcSort, $pcDir, 'pc_sort', 'pc_dir', 'pc_page', 'summary', 'sticky-col') ?>
                            <?= renderSortHeader('IP Klien', 'ip', $pcSort, $pcDir, 'pc_sort', 'pc_dir', 'pc_page', 'summary') ?>
                            <?= renderSortHeader('User', 'user', $pcSort, $pcDir, 'pc_sort', 'pc_dir', 'pc_page', 'summary') ?>
                            <?= renderSortHeader('Location', 'location', $pcSort, $pcDir, 'pc_sort', 'pc_dir', 'pc_page', 'summary') ?>
                            <?= renderSortHeader('Group', 'group', $pcSort, $pcDir, 'pc_sort', 'pc_dir', 'pc_page', 'summary') ?>
                            <?= renderSortHeader('Peringatan', 'alerts', $pcSort, $pcDir, 'pc_sort', 'pc_dir', 'pc_page', 'summary') ?>
                            <?php if ($mode !== 'daily'): ?>
                                <?= renderSortHeader('Hari Melapor', 'days', $pcSort, $pcDir, 'pc_sort', 'pc_dir', 'pc_page', 'summary') ?>
                            <?php endif; ?>
                            <?= renderSortHeader('Total Nyala', 'on_sec', $pcSort, $pcDir, 'pc_sort', 'pc_dir', 'pc_page', 'summary') ?>
                            <?= renderSortHeader('Nyala Terlama', 'max_on', $pcSort, $pcDir, 'pc_sort', 'pc_dir', 'pc_page', 'summary') ?>
                            <?= renderSortHeader('Sleep', 'sleep_sec', $pcSort, $pcDir, 'pc_sort', 'pc_dir', 'pc_page', 'summary') ?>
                            <?= renderSortHeader('Mati', 'off_sec', $pcSort, $pcDir, 'pc_sort', 'pc_dir', 'pc_page', 'summary') ?>
                            <?= renderSortHeader('% Nyala', 'on_pct', $pcSort, $pcDir, 'pc_sort', 'pc_dir', 'pc_page', 'summary') ?>
                            <?= renderSortHeader('Status Terakhir', 'last_time', $pcSort, $pcDir, 'pc_sort', 'pc_dir', 'pc_page', 'summary') ?>
                            <?= renderSortHeader('Crash', 'crash', $pcSort, $pcDir, 'pc_sort', 'pc_dir', 'pc_page', 'summary') ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($pagedRekapRows)): ?>
                        <tr><td colspan="<?= $mode !== 'daily' ? 14 : 13 ?>" class="empty">Tidak ada aset yang cocok dengan filter pada periode <?= e($periodLabel) ?>.</td></tr>
                    <?php else: ?>
                        <?php foreach ($pagedRekapRows as $pc): ?>
                        <?php
                            $avgDaySec = $daysWithFiles > 0 ? (int)round($pc['on_sec'] / $daysWithFiles) : 0;
                            $rowClass  = $pc['alert_rank'] >= 3 ? 'row-alert-danger' : ($pc['alert_rank'] > 0 ? 'row-alert-warning' : '');
                        ?>
                        <tr class="<?= $rowClass ?>">
                            <td class="sticky-col">
                                <a class="host-link js-load"
                                   href="<?= e(buildQueryUrl(['tab' => 'events', 'host' => $pc['hostname'], 'ev_page' => 1, 'export' => null, 'refresh_glpi' => null])) ?>"
                                   title="Klik untuk membuka Detail Log Event PC ini">
                                    <?= e($pc['hostname']) ?>
                                </a>
                                <span class="sub-meta">Push: <?= e($pc['last_report'] ?: '-') ?></span>
                            </td>
                            <td style="white-space:nowrap;"><?= e($pc['client_ip']) ?></td>
                            <td class="glpi-cell"><?= e($pc['glpi_user']) ?></td>
                            <td class="glpi-cell"><?= e($pc['glpi_location']) ?></td>
                            <td class="glpi-cell"><?= e($pc['glpi_group']) ?></td>
                            <td>
                                <?php if (empty($pc['alerts'])): ?>
                                    <span class="badge badge-ok">Normal</span>
                                <?php else: ?>
                                    <div class="badge-stack">
                                        <?php foreach ($pc['alerts'] as $a): ?>
                                            <?php $cls = $a['severity'] === 'danger' ? 'badge-danger' : ($a['severity'] === 'stale' ? 'badge-stale' : 'badge-warning'); ?>
                                            <span class="badge <?= $cls ?>" title="<?= e($a['detail']) ?>"><?= e($a['short']) ?></span>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <?php if ($mode !== 'daily'): ?>
                                <td style="white-space:nowrap;"><?= $pc['days_reported'] ?> / <?= $daysWithFiles ?> hr</td>
                            <?php endif; ?>
                            <td>
                                <span class="badge" style="color:#15803d; background:#dcfce7;"><?= formatDuration($pc['on_sec']) ?></span>
                                <?php if ($mode !== 'daily'): ?>
                                    <span class="sub-meta">~<?= formatDuration($avgDaySec) ?>/hr</span>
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
                            <td><strong><?= $pc['on_pct'] ?>%</strong></td>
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

            <?= renderPagination($pcPage, $pcTotalPages, $totalRekapRows, $pcPer, 'pc_page', 'summary') ?>
        </div>
    </section>

    <!-- ================================================================ -->
    <!-- TAB 4: DETAIL LOG EVENT (EXPAND PESAN PENUH + SEARCH + PAGINASI)  -->
    <!-- ================================================================ -->
    <section class="tab-panel <?= $activeTab === 'events' ? 'active' : '' ?>" id="tab-events">
        <div class="card">
            <div class="card-header">
                <div>
                    <h2>Detail Log Event</h2>
                    <span class="card-note">Rentang tampil: <?= e($evRangeWindowNote) ?></span>
                </div>
                <div class="export-actions">
                    <form method="GET" class="inline-form" data-loading-title="Memuat baris log event..." data-loading-sub="Membaca file log sesuai rentang waktu">
                        <?php foreach ($_GET as $k => $v): ?>
                            <?php if ($k === 'ev_range' || $k === 'raw_dup' || $k === 'ev_page' || $k === 'tab' || $k === 'export' || $k === 'refresh_glpi' || is_array($v)) continue; ?>
                            <input type="hidden" name="<?= e((string)$k) ?>" value="<?= e((string)$v) ?>">
                        <?php endforeach; ?>
                        <input type="hidden" name="tab" value="events">
                        <input type="hidden" name="ev_page" value="1">
                        <label for="ev_range" style="margin:0;">Rentang Waktu:</label>
                        <select name="ev_range" id="ev_range" class="js-auto-submit">
                            <option value="12h"    <?= $evRange === '12h'    ? 'selected' : '' ?>>12 Jam</option>
                            <option value="1d"     <?= $evRange === '1d'     ? 'selected' : '' ?>>1 Hari</option>
                            <option value="1w"     <?= $evRange === '1w'     ? 'selected' : '' ?>>1 Minggu</option>
                            <option value="1m"     <?= $evRange === '1m'     ? 'selected' : '' ?>>1 Bulan</option>
                            <option value="period" <?= $evRange === 'period' ? 'selected' : '' ?>>Sesuai Periode Rekap</option>
                            <option value="all"    <?= $evRange === 'all'    ? 'selected' : '' ?>>Semua Log (Seluruh File)</option>
                        </select>
                        <label style="display:inline-flex; align-items:center; gap:5px; margin:0; cursor:pointer; font-weight:500;">
                            <input type="checkbox" name="raw_dup" value="1" class="js-auto-submit" <?= $showRawDup ? 'checked' : '' ?>>
                            Tampilkan duplikat mentah
                        </label>
                    </form>
                    <a class="btn btn-outline" data-no-loading="1" href="<?= e(buildQueryUrl(['export' => 'events', 'refresh_glpi' => null])) ?>">
                        &#11015; Unduh Event (.xlsx)
                    </a>
                </div>
            </div>

            <div class="table-toolbar">
                <form method="GET" class="inline-form" style="flex:1;">
                    <?php foreach ($_GET as $k => $v): ?>
                        <?php if ($k === 'ev_q' || $k === 'ev_page' || $k === 'tab' || $k === 'export' || $k === 'refresh_glpi' || is_array($v)) continue; ?>
                        <input type="hidden" name="<?= e((string)$k) ?>" value="<?= e((string)$v) ?>">
                    <?php endforeach; ?>
                    <input type="hidden" name="tab" value="events">
                    <input type="hidden" name="ev_page" value="1">
                    <input type="text" name="ev_q" class="search-input" value="<?= e($evQuery) ?>" placeholder="Cari host, IP, user, Event ID...">
                    <button type="submit" class="btn btn-primary btn-sm">Cari</button>
                    <?php if ($evQuery !== ''): ?>
                        <a class="btn btn-outline btn-sm js-load" href="<?= e(buildQueryUrl(['tab' => 'events', 'ev_q' => null, 'ev_page' => 1])) ?>">Reset</a>
                    <?php endif; ?>
                </form>

                <form method="GET" class="inline-form">
                    <?php foreach ($_GET as $k => $v): ?>
                        <?php if ($k === 'ev_per' || $k === 'ev_page' || $k === 'tab' || $k === 'export' || $k === 'refresh_glpi' || is_array($v)) continue; ?>
                        <input type="hidden" name="<?= e((string)$k) ?>" value="<?= e((string)$v) ?>">
                    <?php endforeach; ?>
                    <input type="hidden" name="tab" value="events">
                    <input type="hidden" name="ev_page" value="1">
                    <label for="ev_per" style="margin:0;">Baris/hal:</label>
                    <select name="ev_per" id="ev_per" class="js-auto-submit">
                        <?php foreach ($perPageOptions as $opt): ?>
                            <option value="<?= $opt ?>" <?= $evPer === $opt ? 'selected' : '' ?>><?= $opt ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <?= renderSortHeader('Waktu Event', 'time', $evSort, $evDir, 'ev_sort', 'ev_dir', 'ev_page', 'events') ?>
                            <?= renderSortHeader('Hostname', 'hostname', $evSort, $evDir, 'ev_sort', 'ev_dir', 'ev_page', 'events', 'sticky-col') ?>
                            <?= renderSortHeader('IP', 'ip', $evSort, $evDir, 'ev_sort', 'ev_dir', 'ev_page', 'events') ?>
                            <?= renderSortHeader('User', 'user', $evSort, $evDir, 'ev_sort', 'ev_dir', 'ev_page', 'events') ?>
                            <?= renderSortHeader('Location', 'location', $evSort, $evDir, 'ev_sort', 'ev_dir', 'ev_page', 'events') ?>
                            <?= renderSortHeader('Group', 'group', $evSort, $evDir, 'ev_sort', 'ev_dir', 'ev_page', 'events') ?>
                            <?= renderSortHeader('Event ID', 'event_id', $evSort, $evDir, 'ev_sort', 'ev_dir', 'ev_page', 'events') ?>
                            <?= renderSortHeader('Status', 'status', $evSort, $evDir, 'ev_sort', 'ev_dir', 'ev_page', 'events') ?>
                            <?= renderSortHeader('Keterangan', 'message', $evSort, $evDir, 'ev_sort', 'ev_dir', 'ev_page', 'events') ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($pagedEvents)): ?>
                        <tr><td colspan="9" class="empty">Tidak ada event yang cocok dengan filter dan rentang waktu.</td></tr>
                    <?php else: ?>
                        <?php foreach ($pagedEvents as $ev): ?>
                        <?php
                            $fullMsg   = trim((string)($ev['message'] ?? ''));
                            $isLongMsg = mb_strlen($fullMsg) > 180 || strpos($fullMsg, "\n") !== false;
                            $shortMsg  = $isLongMsg ? mb_strimwidth(preg_replace('/\s+/', ' ', $fullMsg), 0, 180, '...') : $fullMsg;
                        ?>
                        <tr>
                            <td style="white-space:nowrap;"><?= e($ev['time']) ?></td>
                            <td class="sticky-col"><strong><?= e($ev['hostname']) ?></strong></td>
                            <td style="white-space:nowrap;"><?= e($ev['ip']) ?></td>
                            <td class="glpi-cell"><?= e($ev['glpi_user'] ?? '-') ?></td>
                            <td class="glpi-cell"><?= e($ev['glpi_location'] ?? '-') ?></td>
                            <td class="glpi-cell"><?= e($ev['glpi_group'] ?? '-') ?></td>
                            <td><code><?= $ev['event_id'] ?></code></td>
                            <td>
                                <span class="badge" style="color:<?= e($ev['meta']['color']) ?>; background:<?= e($ev['meta']['bg']) ?>;">
                                    <?= e($ev['meta']['label']) ?>
                                </span>
                            </td>
                            <td class="msg">
                                <?php if ($fullMsg === ''): ?>
                                    -
                                <?php elseif (!$isLongMsg): ?>
                                    <?= e($fullMsg) ?>
                                <?php else: ?>
                                    <div class="msg-short"><?= e($shortMsg) ?></div>
                                    <div class="msg-full hidden"><?= e($fullMsg) ?></div>
                                    <button type="button" class="msg-toggle-btn" aria-expanded="false">Lihat penuh &#9662;</button>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?= renderPagination($evPage, $evTotalPages, $totalEvents, $evPer, 'ev_page', 'events') ?>
        </div>
    </section>
</div>

<script>
(function () {
    // =====================================================================
    // 1. LOADING OVERLAY
    // =====================================================================
    const overlay      = document.getElementById('loadingOverlay');
    const loadingTitle = document.getElementById('loadingTitle');
    const loadingSub   = document.getElementById('loadingSub');

    function showLoading(title, sub) {
        if (!overlay) return;
        if (loadingTitle) loadingTitle.textContent = title || 'Memuat data dashboard...';
        if (loadingSub) loadingSub.textContent = sub || 'Mohon tunggu sebentar';
        overlay.classList.add('active');
        overlay.setAttribute('aria-hidden', 'false');
    }

    function hideLoading() {
        if (!overlay) return;
        overlay.classList.remove('active');
        overlay.setAttribute('aria-hidden', 'true');
    }

    window.addEventListener('pageshow', hideLoading);

    document.querySelectorAll('form').forEach(form => {
        form.addEventListener('submit', function () {
            showLoading(
                form.dataset.loadingTitle || 'Memuat data...',
                form.dataset.loadingSub || 'Memproses filter dan menyusun tampilan'
            );
        });
    });

    document.querySelectorAll('.js-auto-submit').forEach(el => {
        el.addEventListener('change', function () {
            const form = el.closest('form');
            if (!form) return;
            showLoading(
                form.dataset.loadingTitle || 'Memuat data...',
                form.dataset.loadingSub || 'Menyesuaikan tampilan data'
            );
            form.submit();
        });
    });

    document.addEventListener('click', function (evt) {
        const link = evt.target.closest('a');
        if (!link) return;
        if (evt.metaKey || evt.ctrlKey || evt.shiftKey || evt.altKey || evt.button !== 0) return;
        if (link.dataset.noLoading === '1' || link.target === '_blank') return;

        const href = link.getAttribute('href') || '';
        if (!href || href.startsWith('#') || href.indexOf('export=') !== -1) return;

        if (
            link.classList.contains('js-load')
            || link.classList.contains('sort-link')
            || link.classList.contains('page-btn')
        ) {
            showLoading(
                link.dataset.loadingTitle || 'Memuat data...',
                link.dataset.loadingSub || 'Mohon tunggu sebentar'
            );
        }
    });

    // =====================================================================
    // 2. TOGGLE FILTER LANJUTAN & SINKRONISASI MODE TANGGAL/BULAN
    // =====================================================================
    const advToggleBtn = document.getElementById('toggleAdvFilterBtn');
    const advPanel     = document.getElementById('advancedFilterPanel');
    const advArrow     = document.getElementById('advFilterArrow');

    if (advToggleBtn && advPanel) {
        advToggleBtn.addEventListener('click', function () {
            const isHidden = advPanel.classList.toggle('hidden');
            advToggleBtn.setAttribute('aria-expanded', isHidden ? 'false' : 'true');
            if (advArrow) {
                advArrow.innerHTML = isHidden ? '&#9662;' : '&#9652;';
            }
        });
    }

    const modeEl      = document.getElementById('mode');
    const groupDate   = document.getElementById('group-date');
    const groupMonth  = document.getElementById('group-month');
    const groupAll24h = document.getElementById('group-all24h');
    const labelDate   = document.getElementById('label-date');

    function syncFilterControls() {
        if (!modeEl) return;
        const m = modeEl.value;
        groupDate.classList.toggle('hidden', m === 'monthly');
        groupMonth.classList.toggle('hidden', m !== 'monthly');
        if (groupAll24h) groupAll24h.classList.toggle('hidden', m !== 'daily');
        if (labelDate) {
            labelDate.textContent = m === 'weekly' ? 'Tanggal Akhir (7 Hari s/d)' : 'Tanggal File Log';
        }
    }
    if (modeEl) {
        modeEl.addEventListener('change', syncFilterControls);
    }

    // =====================================================================
    // 3. EXPAND KETERANGAN LOG PENUH (TAB DETAIL LOG EVENT)
    // =====================================================================
    const eventsTab = document.getElementById('tab-events');
    if (eventsTab) {
        eventsTab.addEventListener('click', function (evt) {
            const btn = evt.target.closest('.msg-toggle-btn');
            if (!btn) return;
            const cell = btn.closest('.msg');
            if (!cell) return;
            const shortEl = cell.querySelector('.msg-short');
            const fullEl  = cell.querySelector('.msg-full');
            if (!shortEl || !fullEl) return;

            const isExpanded = btn.getAttribute('aria-expanded') === 'true';
            shortEl.classList.toggle('hidden', !isExpanded);
            fullEl.classList.toggle('hidden', isExpanded);
            btn.setAttribute('aria-expanded', isExpanded ? 'false' : 'true');
            btn.innerHTML = isExpanded ? 'Lihat penuh &#9662;' : 'Ringkas &#9652;';
        });
    }

    // =====================================================================
    // 4. INISIALISASI CHART.JS (PIE + TOP 10 LOCATION/GROUP + TREN HARIAN)
    // =====================================================================
    const piePayload      = <?= json_encode($piePayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const topUnitPayload  = <?= json_encode($topUnitPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const trendData       = <?= json_encode($dailyTrendPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const hasOverviewData = <?= !empty($basePcSummary) ? 'true' : 'false' ?>;
    const hasTopUnitData  = <?= $hasTopUnitData ? 'true' : 'false' ?>;

    let chartsInitialized = false;
    let activeUnitDim     = 'location';
    let topUnitChart      = null;
    const chartInstances  = [];

    function fmtSeconds(sec) {
        if (!sec || sec <= 0) return '0m';
        const totalMins = Math.floor(sec / 60);
        const h = Math.floor(totalMins / 60);
        const m = totalMins % 60;
        const hFmt = h.toLocaleString('id-ID');
        if (h > 0 && m > 0) return `${hFmt}j ${m}m`;
        if (h > 0) return `${hFmt}j`;
        return `${m}m`;
    }

    function navigateWithParams(overrides, loadTitle) {
        showLoading(loadTitle || 'Menerapkan filter...', 'Mohon tunggu sebentar');
        const url = new URL(window.location.href);
        url.searchParams.delete('export');
        url.searchParams.delete('refresh_glpi');
        Object.keys(overrides).forEach(k => {
            if (overrides[k] === null || overrides[k] === '') {
                url.searchParams.delete(k);
            } else {
                url.searchParams.set(k, overrides[k]);
            }
        });
        window.location.href = url.toString();
    }

    function createPie(canvasId, dataset, labelCallback, onClickKey) {
        const el = document.getElementById(canvasId);
        if (!el || !dataset || !dataset.items) return;

        const nonZero = dataset.items.filter(item => item.value > 0);
        if (nonZero.length === 0 || dataset.total <= 0) return;

        const chart = new Chart(el, {
            type: 'pie',
            data: {
                labels: nonZero.map(i => i.label),
                datasets: [{
                    data: nonZero.map(i => i.value),
                    backgroundColor: nonZero.map(i => i.color),
                    borderColor: '#ffffff',
                    borderWidth: 2
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                onClick: function (_evt, elements) {
                    if (!elements || elements.length === 0) return;
                    const idx  = elements[0].index;
                    const item = nonZero[idx];
                    if (onClickKey) {
                        navigateWithParams({ tab: 'summary', [onClickKey]: item.key, pc_page: 1 });
                    } else {
                        navigateWithParams({ tab: 'summary', pc_page: 1 });
                    }
                },
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        callbacks: {
                            label: ctx => labelCallback(ctx, dataset.total)
                        }
                    }
                }
            }
        });
        chartInstances.push(chart);
    }

    function renderTopUnitChart(dim) {
        if (!hasTopUnitData) return;
        const canvas = document.getElementById('topUnitBarChart');
        const wrap   = document.getElementById('topUnitChartWrap');
        const title  = document.getElementById('topUnitChartTitle');
        if (!canvas) return;

        activeUnitDim = dim === 'group' ? 'group' : 'location';
        const rows = topUnitPayload[activeUnitDim] || [];
        if (title) {
            title.textContent = activeUnitDim === 'group'
                ? 'Sebaran Aset: Top 10 Group'
                : 'Sebaran Aset: Top 10 Location';
        }
        if (wrap) {
            wrap.style.height = Math.max(220, rows.length * 34 + 66) + 'px';
        }

        const hasMissing = rows.some(r => r.missing > 0);
        const datasets = [
            {
                label: 'Normal (Melapor)',
                data: rows.map(r => r.normal),
                backgroundColor: '#22c55e',
                borderRadius: 3
            },
            {
                label: 'Bermasalah (Alert)',
                data: rows.map(r => r.alert),
                backgroundColor: '#ef4444',
                borderRadius: 3
            }
        ];
        if (hasMissing) {
            datasets.push({
                label: 'Belum Melapor (GLPI)',
                data: rows.map(r => r.missing),
                backgroundColor: '#94a3b8',
                borderRadius: 3
            });
        }

        if (topUnitChart) {
            topUnitChart.destroy();
            const oldIdx = chartInstances.indexOf(topUnitChart);
            if (oldIdx !== -1) chartInstances.splice(oldIdx, 1);
            topUnitChart = null;
        }

        topUnitChart = new Chart(canvas, {
            type: 'bar',
            data: {
                labels: rows.map(r => r.label),
                datasets: datasets
            },
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                onClick: function (_evt, elements) {
                    if (!elements || elements.length === 0) return;
                    const row = rows[elements[0].index];
                    if (!row) return;
                    const paramKey = activeUnitDim === 'group' ? 'group' : 'location';
                    navigateWithParams(
                        { tab: 'summary', [paramKey]: row.filter_val, pc_page: 1 },
                        `Memfilter ${activeUnitDim === 'group' ? 'Group' : 'Location'}: ${row.label}...`
                    );
                },
                scales: {
                    x: {
                        stacked: true,
                        beginAtZero: true,
                        ticks: { precision: 0 },
                        title: { display: true, text: 'Jumlah Aset' }
                    },
                    y: {
                        stacked: true,
                        ticks: {
                            callback: function (value) {
                                const lbl = this.getLabelForValue(value) || '';
                                return lbl.length > 32 ? lbl.slice(0, 31) + '…' : lbl;
                            }
                        }
                    }
                },
                plugins: {
                    legend: { position: 'top' },
                    tooltip: {
                        callbacks: {
                            title: function (items) {
                                const row = rows[items[0].dataIndex];
                                return row ? row.label : '';
                            },
                            label: function (ctx) {
                                const val = ctx.parsed.x || 0;
                                return ` ${ctx.dataset.label}: ${val.toLocaleString('id-ID')} aset`;
                            },
                            afterBody: function (items) {
                                const row = rows[items[0].dataIndex];
                                if (!row) return '';
                                const lines = [`Total: ${row.total.toLocaleString('id-ID')} aset`];
                                if (row.crashes > 0) lines.push(`Total Crash: ${row.crashes.toLocaleString('id-ID')}x`);
                                if (row.avg_on > 0) lines.push(`Rata-rata Nyala: ${fmtSeconds(row.avg_on)}/aset`);
                                return lines;
                            }
                        }
                    }
                }
            }
        });
        chartInstances.push(topUnitChart);
    }

    document.querySelectorAll('.seg-btn[data-unit-dim]').forEach(btn => {
        btn.addEventListener('click', function () {
            document.querySelectorAll('.seg-btn[data-unit-dim]').forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
            renderTopUnitChart(btn.dataset.unitDim);
        });
    });

    function ensureOverviewCharts() {
        if (chartsInitialized) {
            requestAnimationFrame(() => chartInstances.forEach(c => c.resize()));
            return;
        }
        chartsInitialized = true;

        if (hasOverviewData) {
            createPie('pieDurationChart', piePayload.duration, function (ctx, totalSec) {
                const sec = ctx.parsed || 0;
                const pct = totalSec > 0 ? ((sec / totalSec) * 100).toFixed(1) : '0.0';
                const pcCount = piePayload.pc_count || 1;
                const avgText = pcCount > 1 ? ` · avg ${fmtSeconds(sec / pcCount)}/aset` : '';
                return ` ${ctx.label}: ${fmtSeconds(sec)} (${pct}%)${avgText}`;
            }, null);

            createPie('pieStatusChart', piePayload.status, function (ctx, totalPc) {
                const count = ctx.parsed || 0;
                const pct = totalPc > 0 ? ((count / totalPc) * 100).toFixed(1) : '0.0';
                return ` ${ctx.label}: ${count.toLocaleString('id-ID')} aset (${pct}%)`;
            }, 'last_state');

            createPie('pieBucketChart', piePayload.buckets, function (ctx, totalPc) {
                const count = ctx.parsed || 0;
                const pct = totalPc > 0 ? ((count / totalPc) * 100).toFixed(1) : '0.0';
                return ` ${ctx.label}: ${count.toLocaleString('id-ID')} aset (${pct}%)`;
            }, 'on_bucket');

            const trendCtx = document.getElementById('dailyTrendChart');
            if (trendCtx && trendData.length > 0) {
                const trendChart = new Chart(trendCtx, {
                    type: 'bar',
                    data: {
                        labels: trendData.map(d => d.date),
                        datasets: [
                            { label: 'Nyala',           data: trendData.map(d => d.on_hrs),    rawSec: trendData.map(d => d.on_sec),    backgroundColor: '#22c55e' },
                            { label: 'Sleep / Standby', data: trendData.map(d => d.sleep_hrs), rawSec: trendData.map(d => d.sleep_sec), backgroundColor: '#f59e0b' },
                            { label: 'Mati',            data: trendData.map(d => d.off_hrs),   rawSec: trendData.map(d => d.off_sec),   backgroundColor: '#475569' }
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
                chartInstances.push(trendChart);
            }
        }

        if (hasTopUnitData) {
            renderTopUnitChart(activeUnitDim);
        }
    }

    // =====================================================================
    // 5. NAVIGASI TAB
    // =====================================================================
    const tabButtons = document.querySelectorAll('.tab-btn');
    const tabPanels  = document.querySelectorAll('.tab-panel');

    function activateTab(tabName) {
        tabButtons.forEach(btn => btn.classList.toggle('active', btn.dataset.tab === tabName));
        tabPanels.forEach(panel => panel.classList.toggle('active', panel.id === 'tab-' + tabName));

        document.querySelectorAll('input[name="tab"]').forEach(inp => {
            inp.value = tabName;
        });

        const url = new URL(window.location.href);
        url.searchParams.set('tab', tabName);
        history.replaceState(null, '', url.toString());

        if (tabName === 'overview') {
            ensureOverviewCharts();
        }
    }

    tabButtons.forEach(btn => {
        btn.addEventListener('click', () => activateTab(btn.dataset.tab));
    });

    const initialTab = <?= json_encode($activeTab) ?>;
    if (initialTab === 'overview') {
        ensureOverviewCharts();
    }
})();
</script>
</body>
</html>