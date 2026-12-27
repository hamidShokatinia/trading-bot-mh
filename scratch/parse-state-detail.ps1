$ErrorActionPreference = 'Stop'
$p = 'C:\Users\1402815\.cursor\projects\c-Users-1402815-TRading-bot-mh\agent-tools\522858c0-137b-4b27-9364-725e46d84300.txt'
$raw = Get-Content -Raw -Path $p
$i = $raw.IndexOf('{')
if ($i -gt 0) { $raw = $raw.Substring($i) }
$j = $raw | ConvertFrom-Json

Write-Output 'OPEN_POSITIONS'
foreach ($o in @($j.open_positions)) {
  "{0} book={1} live={2} {3} {4} entry={5} mark={6} lev={7} size={8} netU={9} opened={10} statusfees={11}" -f $o.id, $o.mode, $o.is_live, $o.symbol, $o.side, $o.entry_price, $o.current_price, $o.leverage, $o.position_size, $o.unrealized_net_usdt, $o.opened_at, $o.total_fees
}

function TradeSum($trades, $label) {
  $n = @($trades).Count
  $wins = @($trades | Where-Object { $_.result -eq 'WIN' -or $_.status -eq 'WIN' }).Count
  $net = 0.0
  $fees = 0.0
  foreach ($t in $trades) {
    $v = $t.net_pnl_usdt
    if ($null -eq $v) { $v = $t.realized_pnl_usdt }
    $net += [double]$v
    $fees += [double]$t.total_fees
  }
  $liveN = @($trades | Where-Object { $_.is_live -eq $true -or $_.mode -eq 'live' }).Count
  Write-Output ("TRADES $label n=$n net=$([math]::Round($net,4)) fees=$([math]::Round($fees,4))")
}

$live = @($j.recent_trades | Where-Object { $_.mode -eq 'live' -or $_.is_live -eq $true })
$paper = @($j.recent_trades | Where-Object { $_.mode -eq 'paper' -or ($_.is_live -eq $false -and $_.mode -ne 'live') })
TradeSum $live 'LIVE_STATE'
TradeSum $paper 'PAPER_STATE'
Write-Output ("MODE_VALUES " + ((@($j.recent_trades) | ForEach-Object { $_.mode } | Select-Object -Unique) -join ','))

Write-Output 'LIVE_LOG_WARNINGS'
$warn = @($j.logs.live.entries | Where-Object { $_.level -match 'WARN|ERROR' -or $_.message -match 'fail|error|reject|insufficient|not enabled' })
Write-Output ("warn_count " + $warn.Count)
$warn | Select-Object -First 40 | ForEach-Object {
  $msg = $_.message
  if (-not $msg) { $msg = $_.msg }
  if (-not $msg) { $msg = ($_ | ConvertTo-Json -Compress) }
  "{0} {1} {2}" -f $_.ts, $_.level, $msg
}

Write-Output 'LIVE_LOG_SAMPLE_KEYS'
if (@($j.logs.live.entries).Count -gt 0) {
  @($j.logs.live.entries)[0].PSObject.Properties.Name -join ', '
}

Write-Output 'PAPER_LOG_WARNINGS'
$pwarn = @($j.logs.paper.entries | Where-Object { $_.level -match 'WARN|ERROR' })
Write-Output ("paper_warn_count " + $pwarn.Count)
$pwarn | Select-Object -First 15 | ForEach-Object {
  $msg = $_.message
  if (-not $msg) { $msg = $_.msg }
  "{0} {1} {2}" -f $_.ts, $_.level, $msg
}

Write-Output 'BALANCES_LIVE_KEYS'
$j.balances.live.PSObject.Properties.Name -join ', '
Write-Output 'BALANCES_PAPER_KEYS'
$j.balances.paper.PSObject.Properties.Name -join ', '
Write-Output 'PAPER_BAL'
$j.balances.paper | ConvertTo-Json -Depth 4 -Compress
Write-Output 'LIVE_BAL_SAFE'
$lb = $j.balances.live
[ordered]@{
  available = $lb.available
  error = $lb.error
  available_usdt = $lb.available_usdt
  total = $lb.total
  equity = $lb.equity
  wallet_balance = $lb.wallet_balance
  unrealized = $lb.unrealized
} | ConvertTo-Json -Compress
