<#
.SYNOPSIS
  One-command backup of this project to GitHub (status -> add -> commit -> push).
  - Automatically blocks dangerous files from ever reaching GitHub:
    .env*, *.sql, *.log, *.zip, deploy_packages/, temp *_tmp*.php scripts.
  - Safe to re-run: exits cleanly when there is nothing to commit.
  - Refuses to push over a diverged remote instead of forcing anything.

.EXAMPLE
  powershell -ExecutionPolicy Bypass -File scripts\backup-github.ps1
  powershell -ExecutionPolicy Bypass -File scripts\backup-github.ps1 -Message "fix(admin): correct sidebar link"
  powershell -ExecutionPolicy Bypass -File scripts\backup-github.ps1 -DryRun
#>
[CmdletBinding()]
param(
    [string]$Message = '',
    [switch]$DryRun
)
$ErrorActionPreference = 'Stop'

# --- Locate project root (parent of scripts\) and enter it ---
if ($PSScriptRoot) { $ProjectRoot = Split-Path -Parent $PSScriptRoot }
else { $ProjectRoot = 'c:\laragon\www\thephadho' }
Set-Location -LiteralPath $ProjectRoot

function Invoke-Git {
    param([Parameter(ValueFromRemainingArguments = $true)][string[]]$GitArgs)
    & git @GitArgs
    if ($LASTEXITCODE -ne 0) { throw "git $($GitArgs -join ' ') failed with exit code $LASTEXITCODE" }
}

function Test-ForbiddenPath {
    param([string]$Path)
    $p = ($Path -replace '\\', '/').Trim().Trim('"')
    if ($p -match ' -> ') { $p = ($p -split ' -> ')[-1].Trim().Trim('"') }
    return ($p -match '(^|/)\.env(\..+)?$' -or
            $p -match '(^|/)deploy_packages/' -or
            $p -match '\.(sql|log|zip)$' -or
            $p -match '(^|/)_[^/]*tmp[^/]*\.php$')
}

# --- Sanity: inside a git repo, on a real branch ---
& git rev-parse --is-inside-work-tree *> $null
if ($LASTEXITCODE -ne 0) { throw "Not a git repository: $ProjectRoot" }
$branch = (& git branch --show-current).Trim()
if (-not $branch) { throw "Detached HEAD - switch to a branch first (e.g. git switch main)" }
Write-Host "Project : $ProjectRoot"
Write-Host "Branch  : $branch"
Write-Host "Remote  : origin (GitHub)"
if ($DryRun) { Write-Host "Mode    : DRY RUN (nothing will be committed or pushed)" -ForegroundColor Yellow }

# --- Refresh remote state so ahead/behind info is trustworthy ---
Invoke-Git fetch origin $branch --quiet
$hasUpstream = $true
& git rev-parse --abbrev-ref --symbolic-full-name '@{upstream}' *> $null
if ($LASTEXITCODE -ne 0) { $hasUpstream = $false }

$porcelain = @(git status --porcelain)
$isDirty = ($porcelain.Count -gt 0)

# --- Handle being behind the remote BEFORE touching local work ---
$behind = 0
if ($hasUpstream) {
    $counts = (& git rev-list --left-right --count "HEAD...origin/$branch").Trim() -split '\s+'
    $behind = [int]$counts[1]
}
if ($behind -gt 0) {
    if ($isDirty) {
        throw "GitHub is $behind commit(s) ahead and you have uncommitted changes. Commit or stash your work first, then run this again (or: git stash; git pull --rebase origin $branch; git stash pop)."
    }
    if ($DryRun) {
        Write-Host "Would pull --rebase first (GitHub is $behind commit(s) ahead, tree is clean)." -ForegroundColor Yellow
    } else {
        Write-Host "GitHub is $behind commit(s) ahead - pulling with rebase..."
        Invoke-Git pull --rebase origin $branch
        $porcelain = @(git status --porcelain); $isDirty = ($porcelain.Count -gt 0)
    }
}

# --- Show what would be backed up ---
Write-Host ''
Write-Host '--- git status ---'
Invoke-Git status -sb
if (-not $isDirty) {
    Write-Host ''
    Write-Host 'Nothing to back up - working tree is clean and already in sync.' -ForegroundColor Green
    return
}
Write-Host ''
Write-Host '--- changed files (summary) ---'
Invoke-Git diff --stat

# --- Safety gate 1: refuse dangerous dirty files ---
$dirtyPaths = @($porcelain | ForEach-Object { $_.Substring(3) })
$bad = @($dirtyPaths | Where-Object { Test-ForbiddenPath $_ })
if ($bad.Count -gt 0) {
    throw "Refusing to back up forbidden file(s):`n  $($bad -join "`n  ")`nMove them out of the project (DB dumps belong in C:\laragon\thephadho_localonly\) or add them to .gitignore, then re-run."
}

if ($DryRun) {
    Write-Host ''
    Write-Host "DRY RUN: would stage $($dirtyPaths.Count) file(s) and commit them." -ForegroundColor Yellow
    Write-Host 'No changes were made.'
    return
}

# --- Stage everything, then safety gate 2 on the staged list ---
Invoke-Git add -A
$staged = @(git diff --cached --name-only)
if ($staged.Count -eq 0) { Write-Host 'Nothing staged - already up to date.' -ForegroundColor Green; return }
$badStaged = @($staged | Where-Object { Test-ForbiddenPath $_ })
if ($badStaged.Count -gt 0) {
    Invoke-Git restore --staged .
    throw "Forbidden file(s) reached staging (unstaged everything, nothing committed):`n  $($badStaged -join "`n  ")"
}

# --- Commit message: use -Message, else prompt ---
if (-not $Message.Trim()) {
    $Message = (Read-Host 'Commit message (e.g. fix(admin): correct sidebar link)').Trim()
}
if (-not $Message.Trim()) { throw "Empty commit message - aborting (nothing was pushed, but files remain staged)." }

Write-Host ''
Write-Host "Committing $($staged.Count) file(s): $Message"
Invoke-Git commit -m $Message

# --- Push ---
Write-Host ''
Write-Host 'Pushing to GitHub...'
if ($hasUpstream) { Invoke-Git push origin $branch }
else { Invoke-Git push -u origin $branch }

# --- Verify ---
Write-Host ''
Write-Host '--- verification ---'
Invoke-Git status -sb
git log --oneline -1
Write-Host ''
Write-Host 'Backup to GitHub complete.' -ForegroundColor Green
