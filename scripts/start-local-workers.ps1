param(
    [ValidateSet('default','catalog-ai','catalog-prices','catalog-photos','catalog-web-photos','catalog-release')]
    [string]$Queue
)
$ErrorActionPreference = 'Stop'
$root = Split-Path $PSScriptRoot -Parent
$php = Join-Path $root '.tools\php84\php.exe'
Set-Location -LiteralPath $root
# Only local database queues are allowed; never silently use a remote deployment.
$status = (& $php (Join-Path $PSScriptRoot 'queue-worker-status.php') | ConvertFrom-Json)
if ($LASTEXITCODE -ne 0 -or $status.app_env -ne 'local' -or $status.host -notin @('127.0.0.1','localhost') -or $status.queue -ne 'database') {
    throw 'Expected local environment and local database queue.'
}
$queues = @('default','catalog-ai','catalog-prices','catalog-photos','catalog-web-photos','catalog-release')
if (!$Queue) {
    $processes = @(Get-CimInstance Win32_Process)
    foreach ($name in $queues) {
        $covered = $processes | Where-Object {
            $_.CommandLine -and $_.ProcessId -ne $PID -and
            $_.CommandLine.Contains($root) -and
            ($_.CommandLine -match ('--queue=(?:[^\s]*,)?' + [regex]::Escape($name) + '(?:,|\s|$)') -or
             $_.CommandLine -match ('start-local-workers.ps1.*-Queue\s+' + [regex]::Escape($name) + '(?:\s|$)'))
        }
        if ($covered) { Write-Output "$name already covered"; continue }
        $process = Start-Process -FilePath (Get-Process -Id $PID).Path -WorkingDirectory $root -WindowStyle Hidden -ArgumentList @('-NoProfile','-ExecutionPolicy','Bypass','-File',('"'+$PSCommandPath+'"'),'-Queue',$name) -PassThru
        Write-Output "$name supervisor PID $($process.Id)"
    }
    exit
}
$mutexName = 'Local\AltechQueue-' + (($root -replace '[^a-zA-Z0-9]','_')) + '-' + $Queue
$mutex = [Threading.Mutex]::new($false,$mutexName)
if (!$mutex.WaitOne(0)) { $mutex.Dispose(); exit }
try {
    $log = Join-Path $root "storage\logs\local-$Queue-listener.log"
    # Import-photo lease is 180 seconds; stop its child before the lease expires.
    $timeout = switch ($Queue) { 'catalog-photos' { 150 }; 'catalog-web-photos' { 240 }; default { 600 } }
    while ($true) {
        "[$([DateTime]::UtcNow.ToString('o'))] listener starting queue=$Queue timeout=$timeout" | Add-Content $log
        & $php -d max_execution_time=0 -d memory_limit=512M artisan queue:listen database "--queue=$Queue" --sleep=2 --tries=1 "--timeout=$timeout" --memory=512 *>> $log
        "[$([DateTime]::UtcNow.ToString('o'))] listener exited code=$LASTEXITCODE; restarting in 5s" | Add-Content $log
        Start-Sleep -Seconds 5
    }
} finally { $mutex.ReleaseMutex(); $mutex.Dispose() }

