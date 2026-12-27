$ErrorActionPreference = 'Stop'
$p = 'C:\Users\1402815\.cursor\projects\c-Users-1402815-TRading-bot-mh\agent-tools\522858c0-137b-4b27-9364-725e46d84300.txt'
$raw = Get-Content -Raw -Path $p
$i = $raw.IndexOf('{')
if ($i -gt 0) { $raw = $raw.Substring($i) }
$j = $raw | ConvertFrom-Json

Write-Output 'LIVE_LEVELS'
$j.logs.live.entries | Group-Object level | ForEach-Object { "{0} {1}" -f $_.Name, $_.Count }
Write-Output 'PAPER_LEVELS'
$j.logs.paper.entries | Group-Object level | ForEach-Object { "{0} {1}" -f $_.Name, $_.Count }

Write-Output 'LIVE_NON_INFO'
$j.logs.live.entries | Where-Object { $_.level -ne 'INFO' } | ForEach-Object {
  "{0} {1} {2}" -f $_.ts, $_.level, $_.message
}

Write-Output 'LIVE_FAIL_MATCH'
$j.logs.live.entries | Where-Object { $_.message -match 'fail|error|reject|insufficient|safety|mirror|slip|fill|TP|close' } | Select-Object -First 50 | ForEach-Object {
  "{0} {1} {2}" -f $_.ts, $_.level, $_.message
}

Write-Output 'LIVE_MESSAGES_FREQ'
$j.logs.live.entries | Group-Object message | Sort-Object Count -Descending | Select-Object -First 25 | ForEach-Object {
  "{0} {1}" -f $_.Count, $_.Name
}

Write-Output 'PAPER_MESSAGES_FREQ'
$j.logs.paper.entries | Group-Object message | Sort-Object Count -Descending | Select-Object -First 15 | ForEach-Object {
  "{0} {1}" -f $_.Count, $_.Name
}

Write-Output 'LIVE_BAL'
$j.balances.live | ConvertTo-Json -Compress
