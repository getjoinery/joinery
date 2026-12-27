<#
Build the Joinery Local AI installer for Windows (x64). Runs on Windows.

  powershell -ExecutionPolicy Bypass -File sync\packaging\windows-localai\build.ps1
      -> <target>\packaging\windows-localai\JoineryLocalAI-<version>-windows-x64-setup.exe
         and local_ai_app_windows.json beside it

x64 only: the Ollama the app runs is an x64 build, which a Windows on ARM PC
would only emulate (specs/joinery_local_ai_windows.md). It builds on an ARM64 PC too,
through Visual Studio's x64 tools.

The installer carries only the app (about 4 MB). The app downloads its pinned
Ollama (sync/jla/src/dist.rs) and the model itself. The installer is
NSIS with `RequestExecutionLevel user`: no administrator and no UAC prompt
(installer.nsi).

Prerequisites: rustup with the x86_64-pc-windows-msvc target; Visual Studio
2022 Build Tools with the MSVC x64 tools; NSIS 3 (makensis on PATH, or
NSIS_HOME naming its folder).

Signing runs only when a certificate is configured, as for Joinery Drive
(sync/packaging/windows/build.ps1):

  WINDOWS_SIGN_CERT_SHA1      thumbprint of a code-signing certificate in the
                              current user's certificate store
  WINDOWS_SIGN_TIMESTAMP_URL  RFC 3161 timestamp server
                              (default http://timestamp.digicert.com)
  SIGNTOOL                    signtool.exe, if not the newest Windows SDK one

What sites link to is local_ai_app_windows.json: copy it to
public_html/plugins/joinery_ai/ and commit it, and upload the installer on the
publishing site's Files page (sync/packaging/README.md).
#>
param(
    [string]$OutDir,
    [string]$TargetDir
)
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest

$Sync = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
if (-not $TargetDir) { $TargetDir = if ($env:CARGO_TARGET_DIR) { $env:CARGO_TARGET_DIR } else { Join-Path $Sync 'target' } }
if (-not $OutDir) { $OutDir = Join-Path $TargetDir 'packaging\windows-localai' }
$Triple = 'x86_64-pc-windows-msvc'

# Windows PowerShell turns a native program's stderr into errors when the
# script's output is redirected (a build run as a scheduled task, a log), and
# Stop would end the build on cargo's progress lines. The exit code decides.
function Invoke-Native {
    param([string]$Exe, [string[]]$Arguments)
    $saved = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try { & $Exe @Arguments 2>&1 | ForEach-Object { "$_" } } finally { $ErrorActionPreference = $saved }
    if ($LASTEXITCODE -ne 0) { throw "$Exe $($Arguments -join ' ') exited with $LASTEXITCODE" }
}

# The app's own version (sync/jla/Cargo.toml), not the Drive client's.
$meta = cargo metadata --no-deps --format-version 1 --manifest-path (Join-Path $Sync 'Cargo.toml') | ConvertFrom-Json
if ($LASTEXITCODE -ne 0) { throw 'cargo metadata failed' }
$Version = ($meta.packages | Where-Object { $_.name -eq 'jla' }).version
if ($Version -notmatch '^\d+\.\d+\.\d+(-(alpha|beta|rc)\.\d+)?$') {
    throw "jla version '$Version' is not MAJOR.MINOR.PATCH[-alpha|beta|rc.N]"
}
$VersionNumeric = $Version -replace '-.*$', ''

# The Ollama the app downloads, as the app pins it.
$dist = Get-Content -Raw (Join-Path $Sync 'jla\src\dist.rs')
if ($dist -notmatch 'pub static OLLAMA_WINDOWS: Dist = Dist \{[^}]*?\sversion: "([0-9.]+)"') { throw 'no Ollama pin found in dist.rs' }
$OllamaVersion = $Matches[1]
Write-Host "=== Joinery Local AI $Version for Windows x64 (Ollama $OllamaVersion) ==="

if (-not ((rustup target list --installed) -contains $Triple)) {
    throw "the $Triple standard library is not installed: rustup target add $Triple"
}

function Find-MakeNsis {
    if ($env:NSIS_HOME) { return (Join-Path $env:NSIS_HOME 'makensis.exe') }
    $onPath = Get-Command makensis.exe -ErrorAction SilentlyContinue
    if ($onPath) { return $onPath.Source }
    $installed = Join-Path ${env:ProgramFiles(x86)} 'NSIS\makensis.exe'
    if (Test-Path $installed) { return $installed }
    throw 'makensis not found: install NSIS 3, or set NSIS_HOME'
}
$MakeNsis = Find-MakeNsis

$Signing = [bool]$env:WINDOWS_SIGN_CERT_SHA1
if ($Signing) {
    $SignTool = $env:SIGNTOOL
    if (-not $SignTool) {
        $hostArch = if ($env:PROCESSOR_ARCHITECTURE -eq 'ARM64') { 'arm64' } else { 'x64' }
        $SignTool = Get-ChildItem (Join-Path ${env:ProgramFiles(x86)} "Windows Kits\10\bin\*\$hostArch\signtool.exe") |
            Sort-Object FullName | Select-Object -Last 1 -ExpandProperty FullName
    }
    if (-not $SignTool) { throw 'signtool.exe not found: install the Windows SDK, or set SIGNTOOL' }
    $TimestampUrl = if ($env:WINDOWS_SIGN_TIMESTAMP_URL) { $env:WINDOWS_SIGN_TIMESTAMP_URL } else { 'http://timestamp.digicert.com' }
}
function Invoke-Sign([string]$Path) {
    Invoke-Native $SignTool @('sign', '/sha1', $env:WINDOWS_SIGN_CERT_SHA1, '/fd', 'sha256', '/tr', $TimestampUrl, '/td', 'sha256', $Path)
}

Write-Host "--- cargo build $Triple ---"
# JSON among its lines says where the build scripts' folders are: jla's build.rs
# draws the app icon in its own, and the installer uses it.
$icon = Invoke-Native cargo @('build', '--release', '--locked', '--message-format=json-render-diagnostics',
    '--manifest-path', (Join-Path $Sync 'Cargo.toml'), '--target-dir', $TargetDir, '--target', $Triple, '-p', 'jla') |
    ForEach-Object { if ($_.StartsWith('{')) { $_ | ConvertFrom-Json } else { Write-Host $_ } } |
    Where-Object { $_.reason -eq 'build-script-executed' } | ForEach-Object { Join-Path $_.out_dir 'joinery-local-ai.ico' } |
    Where-Object { Test-Path $_ } | Select-Object -Last 1
if (-not $icon) { throw "jla's build script left no icon" }

New-Item -ItemType Directory -Force -Path $OutDir | Out-Null
$stage = Join-Path $OutDir 'stage'
Remove-Item -Recurse -Force $stage -ErrorAction SilentlyContinue
New-Item -ItemType Directory -Force -Path $stage | Out-Null
$exe = Join-Path $stage 'joinery-local-ai.exe'
Copy-Item (Join-Path $TargetDir "$Triple\release\joinery-local-ai.exe") $exe

# The program must report the version stamped on its installer. It is a
# windowed program, so its answer is read through a pipe.
$said = (& $exe --version | Out-String).Trim()
if ($said -ne $Version) { throw "the program reports '$said', expected $Version" }

$nsisArgs = @("/DVERSION=$Version", "/DVERSION_NUMERIC=$VersionNumeric", "/DBINDIR=$stage", "/DICON=$icon")
if ($Signing) {
    Write-Host '--- sign the program ---'
    Invoke-Sign $exe
    $signCmd = Join-Path $stage 'sign-uninstaller.cmd'
    "@`"$SignTool`" sign /sha1 $env:WINDOWS_SIGN_CERT_SHA1 /fd sha256 /tr $TimestampUrl /td sha256 %1" |
        Set-Content -Encoding ASCII $signCmd
    $nsisArgs += "/DSIGN_COMMAND=$signCmd"
}

$name = "JoineryLocalAI-$Version-windows-x64-setup.exe"
$setup = Join-Path $OutDir $name
Write-Host '--- makensis ---'
Invoke-Native $MakeNsis (@('/V2') + $nsisArgs + @("/DOUTFILE=$setup", (Join-Path $PSScriptRoot 'installer.nsi')))
if ($Signing) { Invoke-Sign $setup }

# Windows deletes a download its own scanner takes for a virus, also by mistake.
# Report only: nothing is removed here. Exit code 2 is a finding, or no scan.
$defender = Join-Path $env:ProgramFiles 'Windows Defender\MpCmdRun.exe'
if (Test-Path $defender) {
    Write-Host '--- scan by Microsoft Defender ---'
    foreach ($made in $exe, $setup) { Invoke-Native $defender @('-Scan', '-ScanType', '3', '-File', $made, '-DisableRemediation') | Write-Host }
} else {
    Write-Warning 'Microsoft Defender is not on this PC: the installer was not scanned.'
}

# What sites link to: committed as public_html/plugins/joinery_ai/local_ai_app_windows.json.
$pin = [ordered]@{
    version        = $Version
    file           = $name
    size           = (Get-Item $setup).Length
    sha256         = (Get-FileHash -Algorithm SHA256 $setup).Hash.ToLower()
    ollama_version = $OllamaVersion
    signed         = $Signing
}
$json = ($pin | ConvertTo-Json) + "`n"
[IO.File]::WriteAllText((Join-Path $OutDir 'local_ai_app_windows.json'), $json, (New-Object Text.UTF8Encoding $false))
Write-Host 'built:'
Write-Host "  $setup"
Write-Host $json
Write-Host 'then: copy local_ai_app_windows.json to public_html/plugins/joinery_ai/ and commit it;'
Write-Host "      upload $name on the publishing site's Files page, with its address as from (sync/packaging/README.md)."
