<#
.SYNOPSIS
  แพ็กโค้ดเว็บไซต์ สสอ.เทพา เป็นไฟล์ ZIP สำหรับอัปโหลดขึ้น production
  - ตัดไฟล์ความลับและไฟล์ชั่วคราวออกอัตโนมัติ (.env, logs, .git, deploy_packages)
  - ไม่แตะฐานข้อมูลบนโฮสต์ (DB lives on host, code syncs via source files)
.NOTES
  รันใกล้ deploy จริง:  powershell -ExecutionPolicy Bypass -File scripts\pack-deploy.ps1
#>
[CmdletBinding()]
param(
    [string]$ProjectRoot = '',
    [string]$OutputDir   = ''
)
$ErrorActionPreference = 'Stop'

# --- Resolve project root & output dir ---
if (-not $ProjectRoot) {
    if ($PSScriptRoot) { $ProjectRoot = Split-Path -Parent $PSScriptRoot }
    else { $ProjectRoot = 'c:\laragon\www\thephadho' }
}
if (-not (Test-Path -LiteralPath $ProjectRoot)) {
    throw "Project root not found: $ProjectRoot"
}
if (-not $OutputDir) {
    $OutputDir = Join-Path $ProjectRoot 'deploy_packages'
}
New-Item -ItemType Directory -Force -Path $OutputDir | Out-Null
$stamp  = Get-Date -Format 'yyyyMMdd-HHmmss'
$zipOut = Join-Path $OutputDir "thephadho-deploy-$stamp.zip"

# --- Exclusions: files/dirs that must NEVER be uploaded to production ---
$excludeDirs  = @('.git', '.continue', 'deploy_packages', '.vscode')
$excludeFiles = @('.env', '.env.local', '.DS_Store', '.htaccess_back',
                  'check_env.php', 'check_env_read.php', 'debug_env.php',
                  'debug_host.php', 'phpinfo_test.php', '_db_check_tmp.php')
$excludeExts  = @('.log', '.bak')

# --- Stage copy into a temp folder (safer than zipping in place) ---
$stage = Join-Path $env:TEMP "thephadho-deploy-stage-$stamp"
try {
    New-Item -ItemType Directory -Force -Path $stage | Out-Null
    Get-ChildItem -LiteralPath $ProjectRoot -Force | ForEach-Object {
        $name = $_.Name
        if ($_.PSIsContainer) {
            if ($excludeDirs -contains $name) { return }
            # logs/: copy only .htaccess guard + error pages structure, no *.log content
            if ($name -eq 'logs') {
                New-Item -ItemType Directory -Force -Path (Join-Path $stage 'logs') | Out-Null
                $guard = Join-Path $_.FullName '.htaccess'
                if (Test-Path -LiteralPath $guard) { Copy-Item -LiteralPath $guard -Destination (Join-Path $stage 'logs') -Force }
                return
            }
            Copy-Item -LiteralPath $_.FullName -Destination $stage -Recurse -Force
        } else {
            if ($excludeFiles -contains $name) { return }
            if ($excludeExts -contains $_.Extension.ToLower()) { return }
            Copy-Item -LiteralPath $_.FullName -Destination $stage -Force
        }
    }

    # --- Safety sweep: scan staged tree for anything that slipped through ---
    $leaks = @()
    Get-ChildItem -LiteralPath $stage -Recurse -Force | ForEach-Object {
        $rel = $_.FullName.Substring($stage.Length).TrimStart('\')
        if ($_.Name -eq '.env' -or $_.Extension.ToLower() -in $excludeExts) { $leaks += $rel }
        if ($_.Name -in $excludeFiles) { $leaks += $rel }
        if ((-not $_.PSIsContainer) -and $_.Name -like '*tmp*.php') { $leaks += $rel }
    }
    if ($leaks.Count -gt 0) {
        throw "ABORT: found forbidden files in package staging:`n  $($leaks -join "`n  `")"
    }

    # --- Zip it ---
    if (Test-Path -LiteralPath $zipOut) { Remove-Item -LiteralPath $zipOut -Force }
    Compress-Archive -Path (Join-Path $stage '*') -DestinationPath $zipOut -CompressionLevel Optimal
    $zip = Get-Item -LiteralPath $zipOut
    $count = (Get-ChildItem -LiteralPath $stage -Recurse -File | Measure-Object).Count
    Write-Host ''
    Write-Host 'Deploy package ready:' -ForegroundColor Green
    Write-Host "  $zipOut"
    Write-Host "  Files: $count   Size: $([math]::Round($zip.Length/1MB,2)) MB"
    Write-Host ''
    Write-Host 'Next steps:'
    Write-Host '  1. Upload this ZIP to the host file manager and extract OVER the web root.'
    Write-Host '  2. Do NOT overwrite the production .env (it is not inside this ZIP).'
    Write-Host '  3. Open https://www.thephadho.com/ and hard-refresh (Ctrl+F5) to verify.'
}
finally {
    if (Test-Path -LiteralPath $stage) { Remove-Item -LiteralPath $stage -Recurse -Force }
}
