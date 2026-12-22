<#
  Menyiapkan dan menjalankan Antrian Puskesmas di Windows untuk pengembangan atau demo.

    .\mulai.ps1                  jalankan (jam antrian mengikuti jam komputer)
    .\mulai.ps1 -JamDemo 08:45   jalankan dengan jam antrian digeser ke 08.45
    .\mulai.ps1 -Reset           hapus basis data demo dan isi ulang
    .\mulai.ps1 -Berhenti        hentikan server web, penjadwal, dan basis data proyek

  PHP, Composer, dan data MySQL disimpan di .tools\ sehingga XAMPP dan service MySQL tidak berubah.
#>
param([string]$JamDemo, [switch]$Reset, [switch]$Berhenti, [int]$Port = 8000)
$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
$tools = Join-Path $root '.tools'
$php = Join-Path $tools 'php\php.exe'
$mysqlBin = 'C:\Program Files\MySQL\MySQL Server 8.0\bin'
$pids = Join-Path $tools 'pids.json'
Set-Location $root
$conn = '--user=root', '--host=127.0.0.1', '--port=3307'

function Test-Port([int]$p) { [bool](Get-NetTCPConnection -State Listen -LocalPort $p -ErrorAction SilentlyContinue) }
function Invoke-Artisan { & $php artisan @args; if ($LASTEXITCODE -ne 0) { throw "artisan $($args -join ' ') gagal." } }

if ($Berhenti) {
    if (Test-Path $pids) {
        foreach ($id in (Get-Content $pids -Raw | ConvertFrom-Json)) {
            # /T ikut menghentikan proses php anak milik artisan serve.
            $p = Get-Process -Id $id -ErrorAction SilentlyContinue
            if ($p -and $p.ProcessName -eq 'php') { & taskkill.exe /PID $id /T /F | Out-Null }
        }
    }
    if (Test-Port 3307) { & "$mysqlBin\mysqladmin.exe" --no-defaults @conn shutdown }
    Write-Host 'Aplikasi dihentikan.'
    return
}

New-Item -ItemType Directory -Force $tools | Out-Null
if (-not (Test-Path $php)) {
    Write-Host 'Mengunduh PHP 8.4 portabel...'
    $zip = Join-Path $tools 'php.zip'
    Invoke-WebRequest -UseBasicParsing 'https://downloads.php.net/~windows/releases/archives/php-8.4.29-nts-Win32-vs17-x64.zip' -OutFile $zip
    if ((Get-FileHash $zip -Algorithm SHA256).Hash -ne 'ED349675F2A8D34DD19867285465EE594E24157C4969C1FE7538366892F0EAA6') { throw 'Checksum PHP tidak cocok.' }
    Expand-Archive $zip (Join-Path $tools 'php') -Force
    Invoke-WebRequest -UseBasicParsing 'https://curl.se/ca/cacert.pem' -OutFile (Join-Path $tools 'php\cacert.pem')
    $ca = (Join-Path $tools 'php\cacert.pem') -replace '\\', '/'
    @('extension_dir = "ext"', 'extension=curl', 'extension=fileinfo', 'extension=intl', 'extension=mbstring', 'extension=openssl',
      'extension=pdo_mysql', 'extension=zip', 'extension=gd', 'zend_extension=opcache', 'opcache.enable=1', 'memory_limit=512M', 'date.timezone=UTC',
      "curl.cainfo=`"$ca`"", "openssl.cafile=`"$ca`"") | Set-Content (Join-Path $tools 'php\php.ini') -Encoding ascii
}
if (-not (Test-Path 'vendor\autoload.php')) {
    $composer = Join-Path $tools 'composer.phar'
    if (-not (Test-Path $composer)) { Invoke-WebRequest -UseBasicParsing 'https://getcomposer.org/download/latest-stable/composer.phar' -OutFile $composer }
    & $php $composer install --no-interaction
    if ($LASTEXITCODE -ne 0) { throw 'composer install gagal.' }
}

if (-not (Test-Port 3307)) {
    if (-not (Test-Path "$mysqlBin\mysqld.exe")) { throw "MySQL Server 8.0 tidak ditemukan di $mysqlBin. Pasang MySQL 8 atau sesuaikan .env." }
    $data = Join-Path $tools 'mysql-data'
    if (-not (Test-Path $data)) { & "$mysqlBin\mysqld.exe" --no-defaults --initialize-insecure "--datadir=$data" }
    Start-Process -WindowStyle Hidden "$mysqlBin\mysqld.exe" -ArgumentList '--no-defaults', "--datadir=`"$data`"", '--port=3307', '--bind-address=127.0.0.1', '--mysqlx=OFF', "--log-error=`"$tools\mysql.log`""
    for ($i = 0; $i -lt 60 -and -not (Test-Port 3307); $i++) { Start-Sleep -Milliseconds 500 }
    if (-not (Test-Port 3307)) { throw "MySQL tidak dapat dijalankan. Periksa $tools\mysql.log" }
}
& "$mysqlBin\mysql.exe" --no-defaults @conn -e 'CREATE DATABASE IF NOT EXISTS antrian_puskesmas CHARACTER SET utf8mb4'
if ($LASTEXITCODE -ne 0) { throw 'Basis data tidak dapat dibuat.' }

if (-not (Test-Path '.env')) { Copy-Item '.env.example' '.env'; Invoke-Artisan key:generate }
if ($JamDemo) { Invoke-Artisan demo:jam $JamDemo }
$count = & "$mysqlBin\mysql.exe" --no-defaults @conn -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='antrian_puskesmas'"
# Jangan pernah mengisi ulang hanya karena pemeriksaan ini gagal.
if ($LASTEXITCODE -ne 0 -or "$count" -notmatch '^\d+$') { throw 'Isi basis data tidak dapat diperiksa.' }
if ($Reset -or [int]$count -eq 0) { Invoke-Artisan migrate:fresh --seed --force } else { Invoke-Artisan migrate --force }
Invoke-Artisan antrian:rutin

if (Test-Port $Port) { Write-Host "Server sudah berjalan di http://127.0.0.1:$Port"; return }
$web = Start-Process -PassThru -WindowStyle Hidden $php -ArgumentList 'artisan', 'serve', '--host=127.0.0.1', "--port=$Port" -WorkingDirectory $root
$schedule = Start-Process -PassThru -WindowStyle Hidden $php -ArgumentList 'artisan', 'schedule:work' -WorkingDirectory $root
ConvertTo-Json @($web.Id, $schedule.Id) | Set-Content $pids
for ($i = 0; $i -lt 40 -and -not (Test-Port $Port); $i++) { Start-Sleep -Milliseconds 250 }
Write-Host "Aplikasi berjalan di http://127.0.0.1:$Port"
