$ErrorActionPreference = 'Stop'
$p = 'C:\Users\1402815\.cursor\projects\c-Users-1402815-TRading-bot-mh\agent-tools\71802ee0-cfb1-43e9-b13c-66918aa10008.txt'
$raw = Get-Content -Raw -Path $p
$i = $raw.IndexOf('{')
if ($i -gt 0) { $raw = $raw.Substring($i) }
$j = $raw | ConvertFrom-Json
Write-Output 'LIVE_MODE_META'
$j.meta.data_mode
Write-Output 'LIVE_OVERALL'
$j.overall | ConvertTo-Json -Compress
Write-Output 'LIVE_TODAY'
$j.today_live | ConvertTo-Json -Compress
Write-Output ("closed " + @($j.recent_trades).Count)
