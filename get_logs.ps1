param(
    [ValidateSet("single", "scan")]
    [string]$Mode = "single",
    [string]$TargetIP = "",
    [string]$StartDate = "",
    [string]$EndDate = "",
    [int]$MaxEvents = 25,
    [string]$CredPath = "C:\Users\ACER\OneDrive\Documents\testing_event\kredensial.xml"
)

$ErrorActionPreference = "SilentlyContinue"

function Get-KeteranganEvent ($EventObj) {
    switch ($EventObj.Id) {
        12   { "Nyala (OS Start)" }
        6005 { "Nyala (Event Log Start)" }
        13   { "Mati (OS Shutdown)" }
        6006 { "Mati (Normal Shutdown)" }
        41   { "Mati Mendadak (Kernel-Power)" }
        6008 { "Mati Tidak Normal (Unexpected)" }
        42   { "Sleep (Masuk Mode Tidur)" }
        506  { "Sleep (Modern Standby)" }
        107  { "Bangun dari Sleep (Resume)" }
        507  { "Bangun dari Sleep (Modern Standby)" }
        1074 {
            if ($EventObj.Message -match "restart|mulai ulang") { "Restart" }
            else { "Mati / Shutdown (User/Sistem)" }
        }
        default { "Lainnya" }
    }
}

# Muat kredensial jika tersedia
$SavedCred = $null
if (Test-Path $CredPath) {
    try { $SavedCred = Import-Clixml -Path $CredPath } catch {}
}

$EventIds = @(12, 13, 41, 42, 107, 506, 507, 1074, 6005, 6006, 6008)
$TargetList = @()

if ($Mode -eq "single") {
    if ([string]::IsNullOrWhiteSpace($TargetIP)) {
        @{ status = "error"; message = "TargetIP wajib diisi pada mode single." } | ConvertTo-Json
        exit
    }
    $TargetList = @($TargetIP)
}
else {
    # Deteksi otomatis semua subnet IPv4 aktif pada jaringan yang sama
    $LocalIPs = Get-NetIPAddress -AddressFamily IPv4 | Where-Object {
        $_.IPAddress -notlike "127.*" -and $_.IPAddress -notlike "169.254.*" -and $_.AddressState -eq "Preferred"
    }

    $Subnets = $LocalIPs | ForEach-Object {
        $octets = $_.IPAddress.Split('.')
        "$($octets[0]).$($octets[1]).$($octets[2])"
    } | Select-Object -Unique

    if (-not $Subnets) {
        @{ status = "error"; message = "Tidak ditemukan subnet jaringan lokal yang aktif." } | ConvertTo-Json
        exit
    }

    # Scan paralel port 135 (RPC) di seluruh subnet yang terdeteksi
    $Kandidat = foreach ($sub in $Subnets) {
        foreach ($i in 1..254) {
            $ip  = "$sub.$i"
            $tcp = New-Object System.Net.Sockets.TcpClient
            try {
                $task = $tcp.BeginConnect($ip, 135, $null, $null)
                [PSCustomObject]@{ IP = $ip; Tcp = $tcp; Task = $task }
            } catch {
                $tcp.Close()
            }
        }
    }

    Start-Sleep -Milliseconds 1500

    $TargetList = @(foreach ($item in $Kandidat) {
        try {
            if ($item.Task.IsCompleted -and $item.Tcp.Connected) {
                $item.Tcp.EndConnect($item.Task)
                $item.IP
            }
        } catch {} finally {
            $item.Tcp.Close()
        }
    })

    if ($TargetList.Count -eq 0) {
        @{ status = "ok"; subnets = @($Subnets); active_ips = @(); data = @() } | ConvertTo-Json -Depth 3
        exit
    }
}

# Siapkan FilterHashtable
$Filter = @{
    LogName = 'System'
    Id      = $EventIds
}

if (-not [string]::IsNullOrWhiteSpace($StartDate)) {
    $Filter['StartTime'] = [datetime]::ParseExact($StartDate.Trim(), "yyyy-MM-dd", $null)
}
if (-not [string]::IsNullOrWhiteSpace($EndDate)) {
    $Filter['EndTime'] = [datetime]::ParseExact($EndDate.Trim(), "yyyy-MM-dd", $null).AddDays(1).AddSeconds(-1)
}

$AllResults = @()

foreach ($IP in $TargetList) {
    # Pada mode single, cek cepat port 135 terlebih dahulu
    if ($Mode -eq "single") {
        $tcp = New-Object System.Net.Sockets.TcpClient
        $conn = $tcp.BeginConnect($IP, 135, $null, $null)
        $ok = $conn.AsyncWaitHandle.WaitOne(1500, $false)
        if (-not $ok -or -not $tcp.Connected) {
            $tcp.Close()
            @{ status = "error"; message = "Komputer offline atau port 135 (RPC/Firewall) diblokir." } | ConvertTo-Json
            exit
        }
        $tcp.Close()
    }

    try {
        $Params = @{
            ComputerName    = $IP
            FilterHashtable = $Filter
            ErrorAction     = 'Stop'
        }
        if ($Mode -eq "single") {
            $Params['MaxEvents'] = $MaxEvents
        }
        if ($SavedCred) {
            $UserInput = $SavedCred.UserName
            $FullUser  = if ($UserInput -match '\\|@') { $UserInput } else { "$IP\$UserInput" }
            $Params['Credential'] = New-Object System.Management.Automation.PSCredential($FullUser, $SavedCred.Password)
        }

        $Events = Get-WinEvent @Params

        foreach ($ev in $Events) {
            $AllResults += [PSCustomObject]@{
                ip             = $IP
                nama_komputer  = $ev.MachineName
                waktu          = $ev.TimeCreated.ToString("yyyy-MM-dd HH:mm:ss")
                event_id       = $ev.Id
                kategori       = Get-KeteranganEvent $ev
                pesan          = ($ev.Message -split "`r?`n")[0]
            }
        }
    }
    catch {
        if ($Mode -eq "single") {
            if ($_.FullyQualifiedErrorId -like '*NoMatchingEventsFound*') {
                @{ status = "ok"; data = @() } | ConvertTo-Json
            } else {
                @{ status = "error"; message = $_.Exception.Message } | ConvertTo-Json
            }
            exit
        }
        else {
            # Pada mode scan massal, catat status error/kosong per IP agar tetap terlihat di rekap
            $msg = if ($_.FullyQualifiedErrorId -like '*NoMatchingEventsFound*') {
                "Tidak ada log pada rentang tanggal ini"
            } else {
                $_.Exception.Message
            }
            $AllResults += [PSCustomObject]@{
                ip             = $IP
                nama_komputer  = "-"
                waktu          = "-"
                event_id       = "-"
                kategori       = "Info / Gagal Akses"
                pesan          = $msg
            }
        }
    }
}

if ($Mode -eq "single") {
    @{ status = "ok"; data = @($AllResults) } | ConvertTo-Json -Depth 3
} else {
    @{
        status     = "ok"
        subnets    = @($Subnets)
        active_ips = @($TargetList)
        data       = @($AllResults)
    } | ConvertTo-Json -Depth 3
}