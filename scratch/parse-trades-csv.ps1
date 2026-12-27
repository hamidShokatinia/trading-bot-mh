$ErrorActionPreference = 'Stop'

function Parse-Money([string]$s) {
  if ([string]::IsNullOrWhiteSpace($s)) { return 0.0 }
  $t = $s.Trim()
  if ($t -eq '-' -or $t -eq [char]0x2014 -or $t -eq '—' -or $t -eq 'â€”') { return 0.0 }
  $t = $t -replace '[,$+%x]', ''
  $t = $t -replace '[^\d\.\-]', ''
  if ($t -eq '' -or $t -eq '-' -or $t -eq '.') { return 0.0 }
  return [double]$t
}

function Parse-CsvFile([string]$path) {
  $lines = Get-Content -Path $path -Encoding UTF8
  $start = 0
  for ($i = 0; $i -lt $lines.Count; $i++) {
    if ($lines[$i] -like '| Position ID |*') { $start = $i; break }
  }
  $rows = @()
  for ($i = $start + 2; $i -lt $lines.Count; $i++) {
    $line = $lines[$i]
    if ($line -notlike '| #*') { continue }
    $cols = ($line.Trim().Trim('|') -split '\|') | ForEach-Object { $_.Trim() }
    if ($cols.Count -lt 28) { continue }
    $rows += [pscustomobject]@{
      id = $cols[0]
      symbol = $cols[1]
      side = $cols[2]
      status = $cols[3]
      outcome = $cols[4]
      leverage = $cols[5]
      entry = Parse-Money $cols[6]
      be = Parse-Money $cols[7]
      exit = Parse-Money $cols[8]
      sl = Parse-Money $cols[9]
      tp = Parse-Money $cols[10]
      gross = Parse-Money $cols[12]
      openFee = Parse-Money $cols[13]
      closeFee = Parse-Money $cols[14]
      funding = Parse-Money $cols[15]
      fees = Parse-Money $cols[16]
      net = Parse-Money $cols[17]
      levPct = Parse-Money $cols[18]
      margin = Parse-Money $cols[19]
      qty = $cols[20]
      opened = $cols[21]
      closed = $cols[22]
      durationSec = $cols[24]
      strategy = $cols[25]
      reason = $cols[26]
      book = $cols[27]
    }
  }
  return $rows
}

function Summarize($subset, $label) {
  $n = @($subset).Count
  $wins = @($subset | Where-Object { $_.outcome -eq 'WIN' }).Count
  $losses = @($subset | Where-Object { $_.outcome -eq 'LOSS' }).Count
  $net = 0.0; $gross = 0.0; $fees = 0.0; $funding = 0.0; $marginSum = 0.0
  foreach ($r in $subset) { $net += $r.net; $gross += $r.gross; $fees += $r.fees; $funding += $r.funding; $marginSum += $r.margin }
  $avgMargin = if ($n) { $marginSum / $n } else { 0 }
  $winRate = if ($n) { 100.0 * $wins / $n } else { 0 }
  $avgWin = 0.0; $avgLoss = 0.0
  $winRows = @($subset | Where-Object { $_.outcome -eq 'WIN' })
  $lossRows = @($subset | Where-Object { $_.outcome -eq 'LOSS' })
  if ($winRows.Count) { $avgWin = (($winRows | ForEach-Object { $_.net }) | Measure-Object -Sum).Sum / $winRows.Count }
  if ($lossRows.Count) { $avgLoss = (($lossRows | ForEach-Object { $_.net }) | Measure-Object -Sum).Sum / $lossRows.Count }
  Write-Output ("SUM $label n=$n wins=$wins losses=$losses winRate=$([math]::Round($winRate,2)) net=$([math]::Round($net,4)) gross=$([math]::Round($gross,4)) fees=$([math]::Round($fees,4)) funding=$([math]::Round($funding,4)) avgMargin=$([math]::Round($avgMargin,2)) avgWin=$([math]::Round($avgWin,4)) avgLoss=$([math]::Round($avgLoss,4))")
}

$allPath = 'C:\Users\1402815\.cursor\projects\c-Users-1402815-TRading-bot-mh\agent-tools\0bc4097f-ae4c-435b-bac7-2785280162a2.txt'
$livePath = 'C:\Users\1402815\.cursor\projects\c-Users-1402815-TRading-bot-mh\agent-tools\4d54c002-be12-4bfb-a2b8-dd6c88693893.txt'
$paperPath = 'C:\Users\1402815\.cursor\projects\c-Users-1402815-TRading-bot-mh\agent-tools\ee1c26a8-b0fd-4522-9d4f-7dc61496e199.txt'

$all = Parse-CsvFile $allPath
$live = Parse-CsvFile $livePath
$paper = Parse-CsvFile $paperPath

Write-Output ("ALL_EXPORT " + $all.Count + " LIVE_EXPORT " + $live.Count + " PAPER_EXPORT " + $paper.Count)
if ($live.Count -eq 0) { $live = @($all | Where-Object { $_.book -eq 'Live' }) }
if ($paper.Count -eq 0) { $paper = @($all | Where-Object { $_.book -eq 'Paper' }) }

Summarize $live 'LIVE'
Summarize $paper 'PAPER'
Summarize $all 'ALL'

Write-Output 'LIVE_LOSSES'
$live | Where-Object { $_.outcome -eq 'LOSS' } | ForEach-Object {
  "{0} {1} {2} {3} reason={4} entry={5} exit={6} tp={7} net={8} gross={9} fees={10} funding={11} margin={12} opened={13} closed={14}" -f $_.id, $_.symbol, $_.side, $_.status, $_.reason, $_.entry, $_.exit, $_.tp, $_.net, $_.gross, $_.fees, $_.funding, $_.margin, $_.opened, $_.closed
}

Write-Output 'PAPER_LOSSES'
$paper | Where-Object { $_.outcome -eq 'LOSS' } | ForEach-Object {
  "{0} {1} {2} {3} reason={4} entry={5} exit={6} tp={7} net={8} gross={9} fees={10} funding={11} margin={12} opened={13} closed={14}" -f $_.id, $_.symbol, $_.side, $_.status, $_.reason, $_.entry, $_.exit, $_.tp, $_.net, $_.gross, $_.fees, $_.funding, $_.margin, $_.opened, $_.closed
}

Write-Output 'CLOSE_REASONS_LIVE'
$live | Group-Object reason | Sort-Object Count -Descending | ForEach-Object { "{0} {1}" -f $_.Name, $_.Count }
Write-Output 'CLOSE_REASONS_PAPER'
$paper | Group-Object reason | Sort-Object Count -Descending | ForEach-Object { "{0} {1}" -f $_.Name, $_.Count }

Write-Output 'TP_HIT_BUT_LOSS'
@($live + $paper) | Where-Object { $_.status -eq 'TP_HIT' -and $_.outcome -eq 'LOSS' } | ForEach-Object {
  "{0} {1} {2} {3} entry={4} exit={5} tp={6} net={7}" -f $_.id, $_.book, $_.symbol, $_.side, $_.entry, $_.exit, $_.tp, $_.net
}

Write-Output 'DATE_RANGE_LIVE'
if ($live.Count) {
  $fo = $live | Sort-Object opened | Select-Object -First 1
  $lc = $live | Sort-Object closed | Select-Object -Last 1
  "first_open=$($fo.opened) last_close=$($lc.closed)"
}
Write-Output 'DATE_RANGE_PAPER'
if ($paper.Count) {
  $fo = $paper | Sort-Object opened | Select-Object -First 1
  $lc = $paper | Sort-Object closed | Select-Object -Last 1
  "first_open=$($fo.opened) last_close=$($lc.closed)"
}

Write-Output 'SYMBOL_LIVE'
$live | Group-Object symbol | Sort-Object Count -Descending | ForEach-Object {
  $net = ($_.Group | ForEach-Object { $_.net } | Measure-Object -Sum).Sum
  $w = @($_.Group | Where-Object { $_.outcome -eq 'WIN' }).Count
  "{0} n={1} wins={2} net={3}" -f $_.Name, $_.Count, $w, [math]::Round($net,4)
}
Write-Output 'SYMBOL_PAPER'
$paper | Group-Object symbol | Sort-Object Count -Descending | ForEach-Object {
  $net = ($_.Group | ForEach-Object { $_.net } | Measure-Object -Sum).Sum
  $w = @($_.Group | Where-Object { $_.outcome -eq 'WIN' }).Count
  "{0} n={1} wins={2} net={3}" -f $_.Name, $_.Count, $w, [math]::Round($net,4)
}

Write-Output 'MARGIN_BUCKETS'
$live | Group-Object { [math]::Round($_.margin,0) } | Sort-Object Name | ForEach-Object { "LIVE margin~$($_.Name) n=$($_.Count)" }
$paper | Group-Object { [math]::Round($_.margin,0) } | Sort-Object Name | ForEach-Object { "PAPER margin~$($_.Name) n=$($_.Count)" }
