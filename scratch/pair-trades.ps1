$ErrorActionPreference = 'Stop'

function Parse-Money([string]$s) {
  if ([string]::IsNullOrWhiteSpace($s)) { return 0.0 }
  $t = $s.Trim()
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
      idn = [int]($cols[0] -replace '#','')
      symbol = $cols[1]
      side = $cols[2]
      status = $cols[3]
      outcome = $cols[4]
      entry = Parse-Money $cols[6]
      exit = Parse-Money $cols[8]
      tp = Parse-Money $cols[10]
      net = Parse-Money $cols[17]
      margin = Parse-Money $cols[19]
      opened = [datetime]$cols[21]
      closed = [datetime]$cols[22]
      reason = $cols[26]
      book = $cols[27]
    }
  }
  return $rows
}

$live = Parse-CsvFile 'C:\Users\1402815\.cursor\projects\c-Users-1402815-TRading-bot-mh\agent-tools\4d54c002-be12-4bfb-a2b8-dd6c88693893.txt'
$paper = Parse-CsvFile 'C:\Users\1402815\.cursor\projects\c-Users-1402815-TRading-bot-mh\agent-tools\ee1c26a8-b0fd-4522-9d4f-7dc61496e199.txt'

$used = @{}
$pairs = @()
$unpairedLive = @()
foreach ($l in ($live | Sort-Object opened)) {
  $best = $null
  $bestDt = 999999
  foreach ($p in $paper) {
    if ($used.ContainsKey($p.id)) { continue }
    if ($p.symbol -ne $l.symbol -or $p.side -ne $l.side) { continue }
    $dt = [math]::Abs(($p.opened - $l.opened).TotalSeconds)
    if ($dt -le 30 -and $dt -lt $bestDt) { $best = $p; $bestDt = $dt }
  }
  if ($null -eq $best) { $unpairedLive += $l; continue }
  $used[$best.id] = $true
  $pairs += [pscustomobject]@{
    liveId = $l.id; paperId = $best.id; symbol = $l.symbol; side = $l.side
    liveOutcome = $l.outcome; paperOutcome = $best.outcome
    liveStatus = $l.status; paperStatus = $best.status
    liveEntry = $l.entry; paperEntry = $best.entry
    liveExit = $l.exit; paperExit = $best.exit
    liveTp = $l.tp; paperTp = $best.tp
    liveNet = $l.net; paperNet = $best.net
    liveMargin = $l.margin; paperMargin = $best.margin
    openDeltaSec = [math]::Round($bestDt,1)
    closeDeltaSec = [math]::Round([math]::Abs(($best.closed - $l.closed).TotalSeconds),1)
    liveClosed = $l.closed; paperClosed = $best.closed
    exitDiff = [math]::Round($best.exit - $l.exit, 6)
    netDiff = [math]::Round($best.net - $l.net, 4)
  }
}

$paperOnly = @($paper | Where-Object { -not $used.ContainsKey($_.id) })

Write-Output ("PAIRS " + $pairs.Count + " UNPAIRED_LIVE " + $unpairedLive.Count + " PAPER_ONLY " + $paperOnly.Count)
$pairLiveNet = ($pairs | ForEach-Object { $_.liveNet } | Measure-Object -Sum).Sum
$pairPaperNet = ($pairs | ForEach-Object { $_.paperNet } | Measure-Object -Sum).Sum
$paperOnlyNet = ($paperOnly | ForEach-Object { $_.net } | Measure-Object -Sum).Sum
Write-Output ("PAIR_LIVE_NET " + [math]::Round($pairLiveNet,4))
Write-Output ("PAIR_PAPER_NET " + [math]::Round($pairPaperNet,4))
Write-Output ("PAPER_ONLY_NET " + [math]::Round($paperOnlyNet,4) + " n=" + $paperOnly.Count + " wins=" + @($paperOnly | Where-Object { $_.outcome -eq 'WIN' }).Count)

Write-Output 'DIVERGENT_PAIRS'
$div = @($pairs | Where-Object { $_.liveOutcome -ne $_.paperOutcome -or [math]::Abs($_.netDiff) -gt 0.2 -or $_.closeDeltaSec -gt 60 })
Write-Output ("divergent " + $div.Count)
$div | Sort-Object liveClosed | ForEach-Object {
  "{0}/{1} {2} {3} live={4}/{5} paper={6}/{7} liveExit={8} paperExit={9} liveNet={10} paperNet={11} closeDelta={12}s" -f $_.liveId, $_.paperId, $_.symbol, $_.side, $_.liveStatus, $_.liveOutcome, $_.paperStatus, $_.paperOutcome, $_.liveExit, $_.paperExit, $_.liveNet, $_.paperNet, $_.closeDeltaSec
}

Write-Output 'ALL_PAIRS'
$pairs | Sort-Object liveClosed | ForEach-Object {
  "{0}/{1} {2} {3} L {4} {5} P {6} {7} dNet={8} closeD={9}" -f $_.liveId, $_.paperId, $_.symbol, $_.side, $_.liveOutcome, $_.liveNet, $_.paperOutcome, $_.paperNet, $_.netDiff, $_.closeDeltaSec
}

Write-Output 'UNPAIRED_LIVE'
$unpairedLive | ForEach-Object { "{0} {1} {2} {3} net={4} opened={5}" -f $_.id, $_.symbol, $_.side, $_.outcome, $_.net, $_.opened }

Write-Output 'PAPER_ONLY_RANGE'
if ($paperOnly.Count) {
  $fo = $paperOnly | Sort-Object opened | Select-Object -First 1
  $lc = $paperOnly | Sort-Object closed | Select-Object -Last 1
  "first=$($fo.opened) last=$($lc.closed)"
  $paperOnly | Group-Object { $_.opened.ToString('yyyy-MM-dd') } | Sort-Object Name | ForEach-Object {
    $net = ($_.Group | ForEach-Object { $_.net } | Measure-Object -Sum).Sum
    "{0} n={1} net={2}" -f $_.Name, $_.Count, [math]::Round($net,4)
  }
}

Write-Output 'LIVE_TP_LOSS_SUM'
$tpLoss = @($live | Where-Object { $_.status -eq 'TP_HIT' -and $_.outcome -eq 'LOSS' })
"n=$($tpLoss.Count) net=$([math]::Round((($tpLoss | ForEach-Object { $_.net }) | Measure-Object -Sum).Sum,4))"

Write-Output 'LIVE_OTHER_LOSS_SUM'
$oLoss = @($live | Where-Object { $_.outcome -eq 'LOSS' -and $_.status -ne 'TP_HIT' })
"n=$($oLoss.Count) net=$([math]::Round((($oLoss | ForEach-Object { $_.net }) | Measure-Object -Sum).Sum,4))"

Write-Output 'LIVE_WIN_SUM'
$wins = @($live | Where-Object { $_.outcome -eq 'WIN' })
"n=$($wins.Count) net=$([math]::Round((($wins | ForEach-Object { $_.net }) | Measure-Object -Sum).Sum,4))"

Write-Output 'PAPER_BEFORE_LIVE'
$cut = [datetime]'2026-12-04 21:16:24'
$before = @($paper | Where-Object { $_.opened -lt $cut })
"n=$($before.Count) net=$([math]::Round((($before | ForEach-Object { $_.net }) | Measure-Object -Sum).Sum,4))"
