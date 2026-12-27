$ErrorActionPreference = 'Stop'
$p = 'C:\Users\1402815\.cursor\projects\c-Users-1402815-TRading-bot-mh\agent-tools\522858c0-137b-4b27-9364-725e46d84300.txt'
$raw = Get-Content -Raw -Path $p
$i = $raw.IndexOf('{')
if ($i -gt 0) { $raw = $raw.Substring($i) }
$j = $raw | ConvertFrom-Json

Write-Output 'GENERATED'
$j.generated_at

Write-Output 'OVERALL_KEYS'
$j.overall.PSObject.Properties.Name -join ', '

Write-Output 'OVERALL'
$j.overall | ConvertTo-Json -Depth 8 -Compress

Write-Output 'TODAY_LIVE'
$j.today_live | ConvertTo-Json -Depth 6 -Compress

Write-Output 'TODAY_PAPER'
$j.today_paper | ConvertTo-Json -Depth 6 -Compress

Write-Output 'DAILY_PNL'
$j.daily_pnl | ConvertTo-Json -Depth 6 -Compress

Write-Output 'DIRECTIONS'
$j.directions | ConvertTo-Json -Depth 6 -Compress

Write-Output 'SYMBOLS'
$j.symbols | ConvertTo-Json -Depth 6 -Compress

Write-Output 'OPEN_COUNT'
@($j.open_positions).Count

if (@($j.open_positions).Count -gt 0) {
  Write-Output 'OPEN_FIRST_KEYS'
  @($j.open_positions)[0].PSObject.Properties.Name -join ', '
}

Write-Output 'RECENT_COUNT'
@($j.recent_trades).Count
if (@($j.recent_trades).Count -gt 0) {
  Write-Output 'RECENT_FIRST_KEYS'
  @($j.recent_trades)[0].PSObject.Properties.Name -join ', '
}

Write-Output 'STRATEGIES'
$j.strategies | ConvertTo-Json -Depth 6 -Compress

Write-Output 'LOG_KEYS'
if ($j.logs) { $j.logs.PSObject.Properties.Name -join ', ' }
if ($j.logs.live) { 'live log keys: ' + ($j.logs.live.PSObject.Properties.Name -join ', ') }
if ($j.logs.paper) { 'paper log keys: ' + ($j.logs.paper.PSObject.Properties.Name -join ', ') }
