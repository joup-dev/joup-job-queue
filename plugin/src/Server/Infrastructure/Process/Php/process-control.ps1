# Joup JobQueue
#
# File: process-control.ps1
# Copyright John Upchurch
# Licensed under MIT. Retain copyright and license notices.

param(
    [ValidateSet('inspect', 'terminate')][string] $Operation,
    [int] $ProcessId,
    [string] $ExpectedStart = '',
    [string] $ExpectedHost = '',
    [ValidateRange(0, 60)][int] $GraceSeconds = 2
)
$ErrorActionPreference = 'Stop'
try {
    $machineGuid = (Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\Cryptography').MachineGuid
    $boot = (Get-CimInstance Win32_OperatingSystem).LastBootUpTime.ToUniversalTime().Ticks.ToString()
    $bytes = [Text.Encoding]::UTF8.GetBytes($env:COMPUTERNAME + ':' + $machineGuid + ':' + $boot)
    $sha = [Security.Cryptography.SHA256]::Create()
    try { $hostId = ([BitConverter]::ToString($sha.ComputeHash($bytes))).Replace('-', '').ToLowerInvariant() }
    finally { $sha.Dispose() }
    try { $process = [Diagnostics.Process]::GetProcessById($ProcessId) }
    catch [ArgumentException] {
        @{ host_id = $hostId; stopped = $true } | ConvertTo-Json -Compress
        exit 0
    }
    try {
        # Hold an OS handle so PID reuse cannot redirect termination to another process.
        $handle = $process.Handle
        $startId = $process.StartTime.ToUniversalTime().Ticks.ToString()
        if ($Operation -eq 'inspect') {
            @{ host_id = $hostId; process_start_id = $startId } | ConvertTo-Json -Compress
        } elseif ($ProcessId -le 1 -or $ProcessId -eq $PID -or $hostId -cne $ExpectedHost) {
            @{ stopped = $false } | ConvertTo-Json -Compress
        } elseif ($startId -cne $ExpectedStart) {
            @{ stopped = $true } | ConvertTo-Json -Compress
        } else {
            # Console processes may have no main window; only escalate after the grace period.
            $null = $process.CloseMainWindow()
            if (!$process.WaitForExit($GraceSeconds * 1000)) { $process.Kill() }
            @{ stopped = $process.WaitForExit(1000) } | ConvertTo-Json -Compress
        }
    } finally { $process.Dispose() }
} catch {
    # Unsupported tooling/access failures must never turn into an unverified kill.
    @{ stopped = $false } | ConvertTo-Json -Compress
    exit 1
}
