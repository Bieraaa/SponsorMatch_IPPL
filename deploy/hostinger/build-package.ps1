<#!
.SYNOPSIS
  Membuat arsip ZIP deploy SponsorMatch untuk Hostinger (tanpa menyentuh server).
.DESCRIPTION
  - Membangun aset (npm ci + npm run build) di repo lokal.
  - Menjalankan composer install --no-dev di direktori sementara (di luar repo).
  - Menjalankan package:discover di salinan sementara agar bootstrap/cache/packages.php ada.
  - Memverifikasi vendor/composer/platform_check.php terhadap target PHP.
  - Membuat ZIP di luar repo. TIDAK menghapus apa pun di dalam repo.

  Jalankan dari root repo: powershell -ExecutionPolicy Bypass -File deploy/hostinger/build-package.ps1
#>
[CmdletBinding()]
param(
  # Target default mengikuti permintaan awal (8.3). Dengan composer.lock saat ini,
  # vendor mensyaratkan 8.4.1 sehingga skrip akan MENOLAK. Jalankan dengan
  # -TargetPhp 8.4.1 setelah versi PHP hPanel dipastikan.
  [string]$TargetPhp = '8.3',
  [string]$OutputDir = '',
  [switch]$SkipBuild,
  [switch]$SkipNpmCi
)

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest

function Assert-Command([string]$Name) {
  if (-not (Get-Command $Name -ErrorAction SilentlyContinue)) {
    throw "Perintah '$Name' tidak ditemukan di PATH."
  }
}

function Copy-RepoItem([string]$SourceRoot, [string]$DestRoot, [string]$RelativePath) {
  $src = Join-Path $SourceRoot $RelativePath
  if (-not (Test-Path $src)) { return $false }
  $dst = Join-Path $DestRoot $RelativePath
  $parent = Split-Path $dst -Parent
  if (-not (Test-Path $parent)) { New-Item -ItemType Directory -Force -Path $parent | Out-Null }
  Copy-Item -Path $src -Destination $dst -Recurse -Force
  return $true
}

$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
if (-not (Test-Path (Join-Path $repoRoot 'artisan'))) {
  throw "Root repo tidak terdeteksi: $repoRoot"
}

Assert-Command php
Assert-Command composer
if (-not $SkipBuild) { Assert-Command npm }

$timestamp = Get-Date -Format 'yyyyMMdd_HHmmss'
if ([string]::IsNullOrWhiteSpace($OutputDir)) {
  $OutputDir = Join-Path ([System.IO.Path]::GetTempPath()) 'opencode\sponsormatch_deploy'
}
New-Item -ItemType Directory -Force -Path $OutputDir | Out-Null

$stageDir = Join-Path $OutputDir "stage_$timestamp"
$zipPath = Join-Path $OutputDir "sponsormatch_hostinger_$timestamp.zip"
if (Test-Path $stageDir) { throw "Direktori staging sementara sudah ada: $stageDir (tidak dihapus otomatis)" }
if (Test-Path $zipPath) { throw "File ZIP sudah ada: $zipPath (tidak dihapus otomatis)" }

Write-Host "== SponsorMatch Hostinger package builder =="
Write-Host "Repo      : $repoRoot"
Write-Host "Stage     : $stageDir"
Write-Host "Zip       : $zipPath"
Write-Host "TargetPHP : $TargetPhp"

# 1) Build frontend (di repo, menghasilkan public/build; tidak menghapus apa pun)
if (-not $SkipBuild) {
  Push-Location $repoRoot
  try {
    if (-not $SkipNpmCi) {
      Write-Host "`n[1/6] npm ci"
      npm ci
      if ($LASTEXITCODE -ne 0) { throw "npm ci gagal ($LASTEXITCODE)" }
    } else {
      Write-Host "`n[1/6] npm ci dilewati (-SkipNpmCi)"
    }
    Write-Host "`n[2/6] npm run build"
    npm run build
    if ($LASTEXITCODE -ne 0) { throw "npm run build gagal ($LASTEXITCODE)" }
  } finally {
    Pop-Location
  }
} else {
  Write-Host "`n[1/6] Build dilewati (-SkipBuild). Pastikan public/build sudah ada."
}

$manifest = Join-Path $repoRoot 'public\build\manifest.json'
if (-not (Test-Path $manifest)) {
  throw "public/build/manifest.json tidak ditemukan. Jalankan build dulu."
}

# 2) Salin berkas aplikasi yang diizinkan ke staging sementara
Write-Host "`n[3/6] Menyalin berkas aplikasi (tanpa .env/vendor/node_modules/tests/.git)"
New-Item -ItemType Directory -Force -Path $stageDir | Out-Null

$paths = @(
  'app',
  'bootstrap',
  'config',
  'database',
  'public',
  'resources',
  'routes',
  'storage',
  'artisan',
  'composer.json',
  'composer.lock'
)
foreach ($p in $paths) {
  $copied = Copy-RepoItem -SourceRoot $repoRoot -DestRoot $stageDir -RelativePath $p
  if ($copied) { Write-Host "  + $p" } else { Write-Host "  - $p (tidak ada, dilewati)" }
}

# Hapus berkas/folder terlarang yang mungkin ikut tersalin dari public/ atau storage/
$forbidden = @(
  'public\hot',
  'public\storage',              # symlink lokal; di server dibuat manual
  '.env',
  '.env.backup',
  '.env.production',
  'database\database.sqlite'
)
foreach ($f in $forbidden) {
  $target = Join-Path $stageDir $f
  if (Test-Path $target) {
    Remove-Item -Path $target -Recurse -Force
    Write-Host "  ! dibuang dari paket: $f"
  }
}
# Buang semua log lokal (termasuk laravel-YYYY-MM-DD.log)
$logsDir = Join-Path $stageDir 'storage\logs'
Get-ChildItem -Path $logsDir -Force -ErrorAction SilentlyContinue | Where-Object { $_.Name -ne '.gitignore' } | ForEach-Object {
  Remove-Item -Path $_.FullName -Recurse -Force
}

# Bersihkan isi storage runtime tapi pertahankan struktur .gitignore
$runtimeGlobs = @(
  'storage\logs\*',
  'storage\framework\cache\data\*',
  'storage\framework\sessions\*',
  'storage\framework\views\*',
  'storage\framework\testing\*'
)
foreach ($g in $runtimeGlobs) {
  $full = Join-Path $stageDir $g
  Get-ChildItem -Path $full -Force -ErrorAction SilentlyContinue | Where-Object { $_.Name -ne '.gitignore' } | ForEach-Object {
    Remove-Item -Path $_.FullName -Recurse -Force
  }
}
# Jangan ikutkan isi storage/app/private & storage/app/public milik lokal
foreach ($appDir in @('storage\app\private\*', 'storage\app\public\*')) {
  $full = Join-Path $stageDir $appDir
  Get-ChildItem -Path $full -Force -ErrorAction SilentlyContinue | Where-Object { $_.Name -ne '.gitignore' } | ForEach-Object {
    Remove-Item -Path $_.FullName -Recurse -Force
  }
}

# Pastikan direktori cache bootstrap ada
$bootstrapCache = Join-Path $stageDir 'bootstrap\cache'
New-Item -ItemType Directory -Force -Path $bootstrapCache | Out-Null
Get-ChildItem -Path $bootstrapCache -Force -ErrorAction SilentlyContinue | Where-Object { $_.Name -ne '.gitignore' } | ForEach-Object {
  Remove-Item -Path $_.FullName -Recurse -Force
}

# 3) Composer install --no-dev di staging sementara
Write-Host "`n[4/6] composer install --no-dev --optimize-autoloader --no-interaction (di staging sementara)"
Push-Location $stageDir
try {
  composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist --no-scripts
  if ($LASTEXITCODE -ne 0) { throw "composer install gagal ($LASTEXITCODE)" }

  # package:discover untuk menghasilkan bootstrap/cache/packages.php.
  # Dijalankan di staging sementara (bukan server). APP_KEY sementara dipakai
  # hanya agar artisan bisa boot; nilai tidak dicetak dan tidak disimpan ke .env.
  Write-Host "  menjalankan package:discover di staging sementara"
  $tmpKey = php -r "echo 'base64:'.base64_encode(random_bytes(32));"
  if ($LASTEXITCODE -ne 0 -or [string]::IsNullOrWhiteSpace($tmpKey)) { throw "Gagal membuat APP_KEY sementara untuk package:discover." }
  $oldAppKey = $env:APP_KEY
  $env:APP_KEY = $tmpKey.Trim()
  try {
    php artisan package:discover --ansi
    if ($LASTEXITCODE -ne 0) { throw "package:discover gagal ($LASTEXITCODE)" }
  } finally {
    if ($null -eq $oldAppKey) { Remove-Item Env:APP_KEY -ErrorAction SilentlyContinue } else { $env:APP_KEY = $oldAppKey }
  }
} finally {
  Pop-Location
}

# 4) Verifikasi platform_check.php terhadap target PHP
Write-Host "`n[5/6] Memverifikasi platform_check.php untuk target PHP $TargetPhp"
$platformCheck = Join-Path $stageDir 'vendor\composer\platform_check.php'
if (-not (Test-Path $platformCheck)) {
  throw "vendor/composer/platform_check.php tidak ditemukan setelah composer install."
}
$content = Get-Content $platformCheck -Raw
$match = [regex]::Match($content, 'PHP_VERSION_ID\s*>=\s*(\d+)')
if (-not $match.Success) {
  throw "Tidak bisa membaca batas PHP_VERSION_ID dari platform_check.php. Periksa file secara manual."
}
$requiredId = [int]$match.Groups[1].Value
$requiredMajor = [int][math]::Floor($requiredId / 10000)
$requiredMinor = [int][math]::Floor(($requiredId % 10000) / 100)
$requiredPatch = [int]($requiredId % 100)
$requiredText = "$requiredMajor.$requiredMinor.$requiredPatch"

$targetParts = $TargetPhp.Split('.')
$targetMajor = [int]$targetParts[0]
$targetMinor = 0
if ($targetParts.Count -gt 1) { $targetMinor = [int]$targetParts[1] }
$targetPatch = 0
if ($targetParts.Count -gt 2) { $targetPatch = [int]$targetParts[2] }
$targetId = ($targetMajor * 10000) + ($targetMinor * 100) + $targetPatch

Write-Host "  platform_check.php mensyaratkan PHP >= $requiredText (ID $requiredId)"
if ($targetId -lt $requiredId) {
  Write-Host ""
  Write-Host "GAGAL: Target PHP $TargetPhp lebih rendah dari syarat vendor ($requiredText)." -ForegroundColor Red
  Write-Host "Penyebab umum: Symfony 8.1 / paket lain di composer.lock mensyaratkan PHP >= 8.4.1."
  Write-Host "Tindakan (pilih salah satu, butuh keputusan):"
  Write-Host "  - Naikkan PHP di hPanel ke >= $requiredText (jika tersedia), lalu jalankan ulang skrip."
  Write-Host "  - ATAU regenerasi composer.lock dengan batas platform PHP 8.3 (perubahan dependency; perlu review terpisah, bukan otomatis)."
  Write-Host "Skrip TIDAK membuat ZIP."
  exit 2
}

# 5) Buat ZIP
Write-Host "`n[6/6] Membuat ZIP"
$items = Get-ChildItem -Path $stageDir -Force
Compress-Archive -Path $items.FullName -DestinationPath $zipPath -CompressionLevel Optimal

# 6) Laporan
$zip = Get-Item $zipPath
$files = Get-ChildItem -Path $stageDir -Recurse -File
$dirs = Get-ChildItem -Path $stageDir -Recurse -Directory
$totalBytes = ($files | Measure-Object -Property Length -Sum).Sum

Write-Host ""
Write-Host "SELESAI"
Write-Host "ZIP        : $($zip.FullName)"
Write-Host "ZIP bytes  : $($zip.Length)"
Write-Host "Isi files  : $($files.Count)"
Write-Host "Isi dirs   : $($dirs.Count)"
Write-Host "Isi bytes  : $totalBytes"
Write-Host ""
Write-Host "Catatan:"
Write-Host "- .env, .git, node_modules, tests, docs, backup SQL, public/hot, public/storage lokal TIDAK disertakan."
Write-Host "- storage/app/private dan storage/app/public lokal dikosongkan (hanya .gitignore)."
Write-Host "- public/build disertakan (hasil build lokal)."
Write-Host "- bootstrap/cache/packages.php dibuat oleh package:discover di staging sementara."
Write-Host "- Skrip ini tidak menghapus apa pun di repo."

exit 0
