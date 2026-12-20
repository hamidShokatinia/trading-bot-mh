# Cloud Agents API multi-model smoke test (no-repo).
# Requires: $env:CURSOR_API_KEY
# Usage: .\scripts\cloud-agent-smoke.ps1

$ErrorActionPreference = "Stop"
$BaseUrl = "https://api.cursor.com/v1"
$ApiKey = $env:CURSOR_API_KEY
if ([string]::IsNullOrWhiteSpace($ApiKey)) {
    Write-Error "CURSOR_API_KEY is not set. Set it in the session only, e.g. `$env:CURSOR_API_KEY = 'crsr_...'"
}

# Prefer TLS 1.2+; bypass broken corporate proxies that break api.cursor.com
try {
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12 -bor [Net.SecurityProtocolType]::Tls13
} catch {
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
}

$Root = Split-Path -Parent $PSScriptRoot
$LogRoot = Join-Path $Root "logs\cloud-agent"
New-Item -ItemType Directory -Force -Path $LogRoot | Out-Null

$PromptText = "Reply with exactly: MODEL=<your model name>; ANSWER=2"
$StreamTimeoutSec = 300

function Get-BasicAuthHeader {
    param([string]$Key)
    $pair = "${Key}:"
    $bytes = [System.Text.Encoding]::ASCII.GetBytes($pair)
    $b64 = [Convert]::ToBase64String($bytes)
    return "Basic $b64"
}

$AuthHeader = Get-BasicAuthHeader -Key $ApiKey

function Write-JsonFile {
    param($Object, [string]$Path)
    $dir = Split-Path -Parent $Path
    if ($dir) { New-Item -ItemType Directory -Force -Path $dir | Out-Null }
    ($Object | ConvertTo-Json -Depth 40) | Set-Content -Path $Path -Encoding UTF8
}

function Invoke-CursorApi {
    param(
        [string]$Method,
        [string]$Url,
        [object]$Body = $null,
        [int]$TimeoutSec = 120
    )
    $headers = @{
        Authorization = $AuthHeader
        Accept        = "application/json"
    }
    $params = @{
        Method      = $Method
        Uri         = $Url
        Headers     = $headers
        TimeoutSec  = $TimeoutSec
        UseBasicParsing = $true
    }
    if ($null -ne $Body) {
        $params.ContentType = "application/json"
        $params.Body = ($Body | ConvertTo-Json -Depth 20 -Compress)
    }
    $prevProxy = [System.Net.WebRequest]::DefaultWebProxy
    try {
        # Direct connection (skip system proxy)
        [System.Net.WebRequest]::DefaultWebProxy = $null
        $response = Invoke-WebRequest @params
        $parsed = $null
        if ($response.Content) {
            try { $parsed = $response.Content | ConvertFrom-Json } catch { $parsed = $response.Content }
        }
        return @{
            Ok         = $true
            StatusCode = [int]$response.StatusCode
            Body       = $parsed
            Raw        = $response.Content
        }
    }
    catch {
        $status = 0
        $raw = $_.Exception.Message
        $body = $null
        if ($_.Exception.Response) {
            $status = [int]$_.Exception.Response.StatusCode
            try {
                $stream = $_.Exception.Response.GetResponseStream()
                $reader = New-Object System.IO.StreamReader($stream)
                $raw = $reader.ReadToEnd()
                $reader.Close()
                try { $body = $raw | ConvertFrom-Json } catch { $body = $raw }
            }
            catch { }
        }
        return @{
            Ok         = $false
            StatusCode = $status
            Body       = $body
            Raw        = $raw
            Error      = $_.Exception.Message
        }
    }
    finally {
        [System.Net.WebRequest]::DefaultWebProxy = $prevProxy
    }
}

function Find-ModelId {
    param(
        [object[]]$Items,
        [string]$Label,
        [scriptblock]$Matcher
    )
    $matches = @($Items | Where-Object { & $Matcher $_ })
    if ($matches.Count -eq 0) { return $null }
    # Prefer thinking / high variants when multiple match
    $preferred = $matches | Where-Object {
        $_.id -match "thinking|high|opus-5|4\.6" -or $_.displayName -match "Thinking"
    } | Select-Object -First 1
    if ($preferred) { return $preferred.id }
    return $matches[0].id
}

function Invoke-SseStream {
    param(
        [string]$Url,
        [string]$OutPath,
        [int]$TimeoutSec
    )
    $handler = New-Object System.Net.Http.HttpClientHandler
    $handler.UseProxy = $false
    $client = New-Object System.Net.Http.HttpClient($handler)
    $client.Timeout = [TimeSpan]::FromSeconds($TimeoutSec)
    $client.DefaultRequestHeaders.Authorization = New-Object System.Net.Http.Headers.AuthenticationHeaderValue("Basic", ([Convert]::ToBase64String([System.Text.Encoding]::ASCII.GetBytes("${ApiKey}:"))))
    $client.DefaultRequestHeaders.Accept.Clear()
    $null = $client.DefaultRequestHeaders.Accept.Add([System.Net.Http.Headers.MediaTypeWithQualityHeaderValue]::Parse("text/event-stream"))

    $request = New-Object System.Net.Http.HttpRequestMessage([System.Net.Http.HttpMethod]::Get, $Url)
    $response = $null
    $reader = $null
    $sw = [System.Diagnostics.Stopwatch]::StartNew()
    $finalResult = $null
    $finalStatus = $null
    $done = $false

    try {
        $response = $client.SendAsync($request, [System.Net.Http.HttpCompletionOption]::ResponseHeadersRead).GetAwaiter().GetResult()
        $statusCode = [int]$response.StatusCode
        if (-not $response.IsSuccessStatusCode) {
            $errBody = $response.Content.ReadAsStringAsync().GetAwaiter().GetResult()
            "HTTP $statusCode`n$errBody" | Set-Content -Path $OutPath -Encoding UTF8
            return @{ Ok = $false; StatusCode = $statusCode; Error = $errBody }
        }

        $stream = $response.Content.ReadAsStreamAsync().GetAwaiter().GetResult()
        $reader = New-Object System.IO.StreamReader($stream)
        $writer = New-Object System.IO.StreamWriter($OutPath, $false, [System.Text.UTF8Encoding]::new($false))
        $eventName = ""
        $dataLines = New-Object System.Collections.Generic.List[string]

        while (-not $reader.EndOfStream) {
            if ($sw.Elapsed.TotalSeconds -gt $TimeoutSec) {
                $writer.WriteLine("`n# TIMEOUT after ${TimeoutSec}s")
                break
            }
            $line = $reader.ReadLine()
            if ($null -eq $line) { break }
            $writer.WriteLine($line)
            $writer.Flush()

            if ($line.StartsWith("event:")) {
                $eventName = $line.Substring(6).Trim()
            }
            elseif ($line.StartsWith("data:")) {
                $dataLines.Add($line.Substring(5).Trim())
            }
            elseif ($line -eq "") {
                if ($dataLines.Count -gt 0) {
                    $dataText = [string]::Join("`n", $dataLines)
                    try {
                        $dataObj = $dataText | ConvertFrom-Json
                        if ($eventName -eq "result") {
                            $finalResult = $dataObj
                            if ($dataObj.status) { $finalStatus = $dataObj.status }
                        }
                        elseif ($eventName -eq "status" -and $dataObj.status) {
                            $finalStatus = $dataObj.status
                        }
                        elseif ($eventName -eq "done") {
                            $done = $true
                        }
                        elseif ($eventName -eq "error") {
                            $finalStatus = "ERROR"
                            $finalResult = $dataObj
                            $done = $true
                        }
                    }
                    catch { }
                }
                $eventName = ""
                $dataLines.Clear()
                if ($done) { break }
            }
        }
        $writer.Close()
        return @{
            Ok           = $true
            StatusCode   = $statusCode
            Done         = $done
            FinalStatus  = $finalStatus
            FinalResult  = $finalResult
            ElapsedSec   = [math]::Round($sw.Elapsed.TotalSeconds, 1)
        }
    }
    finally {
        if ($reader) { $reader.Dispose() }
        if ($response) { $response.Dispose() }
        $client.Dispose()
    }
}

# --- 1) /v1/me ---
Write-Host "==> GET /v1/me"
$me = Invoke-CursorApi -Method GET -Url "$BaseUrl/me" -TimeoutSec 30
Write-JsonFile -Object @{
    ok         = $me.Ok
    statusCode = $me.StatusCode
    body       = $me.Body
    error      = $me.Error
    raw        = if (-not $me.Ok) { $me.Raw } else { $null }
} -Path (Join-Path $LogRoot "me.json")
if (-not $me.Ok) {
    $failSummary = [ordered]@{
        createdAt = (Get-Date).ToUniversalTime().ToString("o")
        prompt    = $PromptText
        status    = "NETWORK_OR_AUTH_FAILED"
        error     = "GET /v1/me failed (HTTP $($me.StatusCode)): $($me.Raw)"
        hint      = "Ensure this machine can reach https://api.cursor.com:443 (firewall/VPN/proxy). CURSOR_API_KEY must be set."
        results   = @()
    }
    Write-JsonFile -Object $failSummary -Path (Join-Path $LogRoot "summary.json")
    Write-Host "FAILED: $($failSummary.error)"
    Write-Host "See $LogRoot\summary.json"
    exit 1
}
Write-Host "    OK: $($me.Body.apiKeyName)"

# --- 2) /v1/models ---
Write-Host "==> GET /v1/models"
$modelsResp = Invoke-CursorApi -Method GET -Url "$BaseUrl/models"
Write-JsonFile -Object @{
    ok         = $modelsResp.Ok
    statusCode = $modelsResp.StatusCode
    body       = $modelsResp.Body
    error      = $modelsResp.Error
} -Path (Join-Path $LogRoot "models.json")
if (-not $modelsResp.Ok) {
    Write-Error "GET /v1/models failed (HTTP $($modelsResp.StatusCode)): $($modelsResp.Raw)"
}

$items = @($modelsResp.Body.items)
Write-Host "    $($items.Count) models available"

$targets = @(
    @{
        Label   = "grok"
        Folder  = "grok"
        Matcher = {
            param($m)
            ($m.id -match "grok") -or ($m.displayName -match "(?i)grok") -or
            (@($m.aliases) -join " " -match "(?i)grok")
        }
    }
    @{
        Label   = "opus"
        Folder  = "opus"
        Matcher = {
            param($m)
            ($m.id -match "opus") -or ($m.displayName -match "(?i)opus") -or
            (@($m.aliases) -join " " -match "(?i)opus")
        }
    }
    @{
        Label   = "gpt56-sol"
        Folder  = "gpt56-sol"
        Matcher = {
            param($m)
            ($m.id -match "gpt-5\.6-sol|gpt-5\.6.*sol|gpt56.*sol") -or
            ($m.displayName -match "(?i)gpt.?5\.?6.*sol|sol") -or
            (@($m.aliases) -join " " -match "(?i)gpt-5\.6-sol|gpt56-sol")
        }
    }
    @{
        Label   = "sonnet4"
        Folder  = "sonnet4"
        Matcher = {
            param($m)
            (
                ($m.id -match "claude-4.*sonnet|claude-4-sonnet|sonnet-4") -or
                ($m.displayName -match "(?i)claude.*4.*sonnet|sonnet 4")
            ) -and ($m.id -notmatch "opus")
        }
    }
)

$resolved = @{}
foreach ($t in $targets) {
    $id = Find-ModelId -Items $items -Label $t.Label -Matcher $t.Matcher
    $resolved[$t.Label] = $id
    if ($id) {
        Write-Host "    $($t.Label) -> $id"
    }
    else {
        Write-Host "    $($t.Label) -> NOT FOUND"
    }
}

# Fallback for gpt56-sol: any gpt-5.6 id
if (-not $resolved["gpt56-sol"]) {
    $fallback = $items | Where-Object { $_.id -match "gpt-5\.6|gpt56" } | Select-Object -First 1
    if ($fallback) {
        $resolved["gpt56-sol"] = $fallback.id
        Write-Host "    gpt56-sol (fallback) -> $($fallback.id)"
    }
}

# --- 3) Create + stream each agent ---
$summaryItems = @()

foreach ($t in $targets) {
    $folder = Join-Path $LogRoot $t.Folder
    New-Item -ItemType Directory -Force -Path $folder | Out-Null
    $modelId = $resolved[$t.Label]
    Write-Host ""
    Write-Host "==> Agent: smoke-$($t.Label) model=$modelId"

    $entry = [ordered]@{
        label     = $t.Label
        modelId   = $modelId
        agentId   = $null
        runId     = $null
        status    = $null
        durationMs = $null
        result    = $null
        agentUrl  = $null
        error     = $null
    }

    if (-not $modelId) {
        $entry.status = "SKIPPED"
        $entry.error = "Model not found in GET /v1/models"
        Write-JsonFile -Object $entry -Path (Join-Path $folder "create.json")
        $summaryItems += $entry
        continue
    }

    $createBody = @{
        prompt = @{ text = $PromptText }
        model  = @{ id = $modelId }
        name   = "smoke-$($t.Label)"
    }

    $create = Invoke-CursorApi -Method POST -Url "$BaseUrl/agents" -Body $createBody -TimeoutSec 180
    Write-JsonFile -Object @{
        ok         = $create.Ok
        statusCode = $create.StatusCode
        request    = $createBody
        body       = $create.Body
        error      = $create.Error
        raw        = if (-not $create.Ok) { $create.Raw } else { $null }
    } -Path (Join-Path $folder "create.json")

    if (-not $create.Ok) {
        $entry.status = "CREATE_FAILED"
        $entry.error = "HTTP $($create.StatusCode): $($create.Raw)"
        $summaryItems += $entry
        Write-Host "    CREATE FAILED: $($entry.error)"
        continue
    }

    $agentId = $create.Body.agent.id
    $runId = $create.Body.run.id
    $entry.agentId = $agentId
    $entry.runId = $runId
    $entry.agentUrl = $create.Body.agent.url
    $entry.status = $create.Body.run.status
    Write-Host "    agent=$agentId run=$runId"

    $streamPath = Join-Path $folder "stream.sse"
    $streamUrl = "$BaseUrl/agents/$agentId/runs/$runId/stream"
    Write-Host "    Streaming..."
    $stream = Invoke-SseStream -Url $streamUrl -OutPath $streamPath -TimeoutSec $StreamTimeoutSec
    Write-JsonFile -Object @{
        ok          = $stream.Ok
        statusCode  = $stream.StatusCode
        done        = $stream.Done
        finalStatus = $stream.FinalStatus
        finalResult = $stream.FinalResult
        elapsedSec  = $stream.ElapsedSec
        error       = $stream.Error
    } -Path (Join-Path $folder "stream-meta.json")

    # Final run state
    $run = Invoke-CursorApi -Method GET -Url "$BaseUrl/agents/$agentId/runs/$runId"
    Write-JsonFile -Object @{
        ok         = $run.Ok
        statusCode = $run.StatusCode
        body       = $run.Body
        error      = $run.Error
    } -Path (Join-Path $folder "run.json")

    if ($run.Ok) {
        $entry.status = $run.Body.status
        $entry.durationMs = $run.Body.durationMs
        $entry.result = $run.Body.result
    }
    elseif ($stream.FinalStatus) {
        $entry.status = $stream.FinalStatus
        if ($stream.FinalResult -and $stream.FinalResult.text) {
            $entry.result = $stream.FinalResult.text
        }
        if ($stream.FinalResult -and $stream.FinalResult.durationMs) {
            $entry.durationMs = $stream.FinalResult.durationMs
        }
    }
    else {
        $entry.status = "STREAM_OR_RUN_FAILED"
        $entry.error = $stream.Error
    }

    $usage = Invoke-CursorApi -Method GET -Url "$BaseUrl/agents/$agentId/usage?runId=$runId"
    Write-JsonFile -Object @{
        ok         = $usage.Ok
        statusCode = $usage.StatusCode
        body       = $usage.Body
        error      = $usage.Error
    } -Path (Join-Path $folder "usage.json")

    Write-Host "    status=$($entry.status) durationMs=$($entry.durationMs)"
    if ($entry.result) {
        $snippet = $entry.result
        if ($snippet.Length -gt 120) { $snippet = $snippet.Substring(0, 120) + "..." }
        Write-Host "    result: $snippet"
    }

    $summaryItems += $entry
}

$summary = [ordered]@{
    createdAt = (Get-Date).ToUniversalTime().ToString("o")
    prompt    = $PromptText
    models    = $resolved
    results   = $summaryItems
}
Write-JsonFile -Object $summary -Path (Join-Path $LogRoot "summary.json")

Write-Host ""
Write-Host "==> Done. Summary: $LogRoot\summary.json"
$summaryItems | ForEach-Object {
    Write-Host ("  {0,-12} {1,-12} {2}" -f $_.label, $_.status, $_.modelId)
}
