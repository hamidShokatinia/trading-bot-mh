# Build & Deploy Script for Trading Bot React Frontend
# Usage: powershell -ExecutionPolicy Bypass -File scripts/build-and-deploy.ps1

$ErrorActionPreference = "Stop"
$ScriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$FrontendDir = Split-Path -Parent $ScriptDir
$PublicAppDir = Join-Path (Split-Path -Parent $FrontendDir) "public\app"

Write-Host "==========================================" -ForegroundColor Cyan
Write-Host "  Trading Bot React Frontend Builder" -ForegroundColor Cyan
Write-Host "==========================================" -ForegroundColor Cyan

Set-Location $FrontendDir

Write-Host "-> Building production React bundle with Vite..." -ForegroundColor Yellow
npm run build

if (Test-Path (Join-Path $PublicAppDir "index.html")) {
    Write-Host "-> Production build succeeded!" -ForegroundColor Green
    Write-Host "-> Output deployed to: $PublicAppDir" -ForegroundColor Green
    Write-Host "-> Open in browser: http://localhost:8000/ (or your cPanel URL)" -ForegroundColor Cyan
} else {
    Write-Host "-> Warning: index.html was not found in $PublicAppDir" -ForegroundColor Red
}
