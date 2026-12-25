[CmdletBinding()]
param(
    [ValidateRange(1,50000)][int]$Limit = 512,
    [ValidateRange(4,65536)][int]$MiB = 512,
    [ValidateRange(1,4)][int]$Workers = 2,
    [ValidateRange(0,65536)][int]$DailyMiB = 0,
    [ValidateRange(1,100)][int]$Passes = 4,
    [string]$Review,
    [switch]$Audit,
    [switch]$Trace,
    [switch]$Patterns,
    [switch]$HeadersOnly,
    [switch]$ReportOnly
)
$ErrorActionPreference = 'Stop'
Push-Location -LiteralPath (Join-Path $PSScriptRoot '../..')
try {
    $options = @('compose','--profile','indexing','run','--rm','--no-deps','-T','--entrypoint','php')
    foreach ($path in @('app/Services/Yenc/GroupYield.php','app/Services/Yenc/CandidateReview.php','app/Services/Yenc/UploadSearch.php','app/Services/Yenc/ParityEvidence.php','app/Services/Yenc/StorageTrace.php','app/Services/Yenc/PendingHeaderAudit.php','app/Services/Yenc/ArticlePool.php','app/Services/Yenc/GroupMetadataIndex.php','app/Services/Yenc/SkippedSegmentProbe.php','app/Console/Commands/YencGroupIndexCommand.php')) {
        $file = (Resolve-Path -LiteralPath (Join-Path 'src' $path)).Path
        $options += @('--volume',($file + ':/app/' + $path + ':ro'))
    }
    if ($Review) { $Workers = 1 }
    $options += @('web','/app/artisan','nntmux:yenc-index',("--limit=" + $Limit),("--mib=" + $MiB),("--workers=" + $Workers),("--daily-mib=" + $DailyMiB),'--no-interaction')
    if ($Review) {
        $options += "--review=$Review"
        $Passes = 1
    }
    if ($Patterns) { $options += '--patterns' }
    if ($Trace -or $HeadersOnly -or $Patterns) { $options += '--trace' }
    if ($HeadersOnly) { $options += '--headers-only' }
    if ($Audit) { $options += '--audit' }
    if ($ReportOnly) {
        $options += '--report'
        Write-Host 'Nur Indexbericht ohne NNTP-Abrufe.'
    } else {
        Write-Host "u4e: je Lauf bis zu $Limit BODY-Abrufe, Datenziel $MiB MiB. Keine automatische Zusammenfuehrung."
    }
    for ($i = 1; $i -le $Passes; $i++) {
        Write-Host "Durchlauf $i/$Passes | $Workers Verbindungen | Tageslimit in MiB (0 = aus) $DailyMiB"
        $halt = $false
        & docker @options | ForEach-Object {
            Write-Output $_
            if ($_ -match '^Stop: Tagesbudget|^Unteres Bereichsende') { $halt = $true }
            if ($_ -match '^Lauf (\{.*\})$') {
                $stats = ConvertFrom-Json -InputObject $Matches[1]
                if (!$HeadersOnly -and $stats.attempts -eq 0) { $halt = $true }
            }
            if ($_ -match '^UTC (\{.*\})$') {
                $usage = ConvertFrom-Json -InputObject $Matches[1]
                if ($DailyMiB -gt 0 -and $usage.charged_bytes -ge ($DailyMiB * 1MB)) { $halt = $true }
            }
        }
        if ($LASTEXITCODE -ne 0) { throw "Docker-Fehler $LASTEXITCODE" }
        if ($ReportOnly -or $halt) { break }
    }
} finally {
    Pop-Location
}
