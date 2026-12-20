# Live health probes for Gemini proxy, GapGPT, and Cursor API proxy.
# Reads keys from local .env; prints only status codes / ok flags (never secrets).
# Uses the process/system proxy (Cursor http.proxy / HTTP_PROXY) — do not hardcode proxies here.
$ErrorActionPreference = 'Continue'
$Root = Split-Path -Parent $PSScriptRoot
$EnvFile = Join-Path $Root '.env'

function Get-EnvValue([string]$Key) {
    $line = Select-String -Path $EnvFile -Pattern "^$([regex]::Escape($Key))=" | Select-Object -First 1
    if (-not $line) { return '' }
    $val = ($line.Line -split '=', 2)[1]
    if ($val.StartsWith('"') -and $val.EndsWith('"')) {
        $val = $val.Substring(1, $val.Length - 2)
    }
    return $val
}

function Probe([string]$Name, [scriptblock]$Action) {
    try {
        $result = & $Action
        "$Name`: $result"
    } catch {
        "$Name`: FAIL $($_.Exception.Message)"
    }
}

$geminiBase = Get-EnvValue 'GEMINI_BASE_URL'
if ($geminiBase -eq '') { $geminiBase = 'https://ai.one-developer.ir' }
$geminiKey = Get-EnvValue 'GEMINI_API_KEY'
$gptUrl = Get-EnvValue 'GPT_BASE_URL'
if ($gptUrl -eq '') { $gptUrl = 'https://api.gapgpt.app/v1/chat/completions' }
$gptKey = Get-EnvValue 'GPT_API_KEY'
$cursorBase = Get-EnvValue 'CURSOR_API_BASE'
if ($cursorBase -eq '') { $cursorBase = 'https://ai.aitraderbot.ir' }
$cursorKey = Get-EnvValue 'CURSOR_API_KEY'

Probe 'cursor_proxy_root' {
    $r = Invoke-WebRequest -Uri $cursorBase -Method GET -TimeoutSec 30 -UseBasicParsing
    "HTTP $($r.StatusCode) body=$($r.Content.Substring(0, [Math]::Min(120, $r.Content.Length)))"
}

Probe 'cursor_agents_list' {
    if ($cursorKey -eq '') { return 'SKIP no CURSOR_API_KEY' }
    $pair = "${cursorKey}:"
    $b64 = [Convert]::ToBase64String([Text.Encoding]::ASCII.GetBytes($pair))
    $r = Invoke-WebRequest -Uri ($cursorBase.TrimEnd('/') + '/v1/agents?limit=1') -Method GET -Headers @{ Authorization = "Basic $b64"; Accept = 'application/json' } -TimeoutSec 90 -UseBasicParsing
    "HTTP $($r.StatusCode) len=$($r.Content.Length)"
}

Probe 'gapgpt_chat' {
    if ($gptKey -eq '') { return 'SKIP no GPT_API_KEY' }
    $body = @{
        model = 'gpt-4o'
        messages = @(
            @{ role = 'system'; content = 'Reply with exactly OK' }
            @{ role = 'user'; content = 'ping' }
        )
        max_tokens = 5
        temperature = 0
    } | ConvertTo-Json -Compress -Depth 5
    $r = Invoke-WebRequest -Uri $gptUrl -Method POST -Headers @{ Authorization = "Bearer $gptKey"; Accept = 'application/json' } -Body $body -ContentType 'application/json' -TimeoutSec 60 -UseBasicParsing
    "HTTP $($r.StatusCode) len=$($r.Content.Length)"
}

Probe 'gemini_interactions' {
    if ($geminiKey -eq '') { return 'SKIP no GEMINI_API_KEY (expected while AI_PROVIDER=gpt)' }
    $endpoint = $geminiBase.TrimEnd('/')
    if (-not $endpoint.ToLower().EndsWith('/interactions')) { $endpoint += '/interactions' }
    $body = @{
        model = 'gemini-3.7-flash'
        store = $false
        system_instruction = 'Reply with exactly OK'
        input = 'ping'
        api_key = $geminiKey
    } | ConvertTo-Json -Compress -Depth 5
    $r = Invoke-WebRequest -Uri $endpoint -Method POST -Body $body -ContentType 'application/json' -TimeoutSec 60 -UseBasicParsing
    "HTTP $($r.StatusCode) len=$($r.Content.Length)"
}

"AI_PROVIDER=$(Get-EnvValue 'AI_PROVIDER') PAPER_V_SHAPE=$(Get-EnvValue 'PAPER_V_SHAPE_ENABLED')"
