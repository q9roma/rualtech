param([switch]$Run, [switch]$Stop)
$ErrorActionPreference = 'Stop'
$projectRoot = Split-Path $PSScriptRoot -Parent
$stateDir = Join-Path $projectRoot 'dist'
$pidFile = Join-Path $stateDir 'staging-tavily-tunnel.pid'
$relayKey = Join-Path $env:USERPROFILE '.ssh\rualtech_tavily_relay_2026'
if (-not $Stop -and -not (Test-Path -LiteralPath $relayKey)) {
    throw 'Dedicated Tavily relay key is missing. Root credentials are never used as a fallback.'
}
if (-not $Run) {
    if (Test-Path -LiteralPath $pidFile) {
        $savedId = [int](Get-Content -LiteralPath $pidFile -Raw)
        $existing = Get-CimInstance Win32_Process -Filter "ProcessId=$savedId" -ErrorAction SilentlyContinue
        if ($existing -and $existing.CommandLine -like '*start-staging-tavily-tunnel.ps1*') {
            if ($Stop) {
                $children = Get-CimInstance Win32_Process -Filter "ParentProcessId=$savedId" | Where-Object { $_.Name -eq 'ssh.exe' -and $_.CommandLine -like '*127.0.0.1:18443:api.tavily.com:443*' }
                Stop-Process -Id $savedId
                foreach ($child in $children) { Stop-Process -Id $child.ProcessId -ErrorAction SilentlyContinue }
                Write-Host 'Staging Tavily tunnel stopped.'
                exit 0
            }
            Write-Host "Staging Tavily tunnel supervisor already running: $savedId"
            exit 0
        }
    }
    if ($Stop) { Write-Host 'Staging Tavily tunnel is not running.'; exit 0 }
    $runner = Start-Process powershell.exe -ArgumentList @('-NoProfile','-ExecutionPolicy','Bypass','-File',('"'+$PSCommandPath+'"'),'-Run') -WindowStyle Hidden -PassThru
    Set-Content -LiteralPath $pidFile -Value $runner.Id
    Write-Host "Staging Tavily tunnel supervisor started: $($runner.Id). Keep this computer online."
    exit 0
}
$logFile = Join-Path $stateDir 'staging-tavily-tunnel.log'
while ($true) {
    try {
        & ssh.exe -F none -i $relayKey -N -T -o IdentitiesOnly=yes -o IdentityAgent=none -o BatchMode=yes -o StrictHostKeyChecking=yes -o ConnectTimeout=15 -o ExitOnForwardFailure=yes -o ServerAliveInterval=15 -o ServerAliveCountMax=3 -R 127.0.0.1:18443:api.tavily.com:443 altech-tavily-relay@130.49.149.233 2>> $logFile
    } catch {
        Add-Content -LiteralPath $logFile -Value "$(Get-Date -Format o) SSH relay interrupted; reconnecting."
    }
    Start-Sleep -Seconds 10
}
