<?php

declare(strict_types=1);

namespace TradingBot\Http;

use TradingBot\Support\Config;

final class DashboardSettingsPageHandler
{
    public function __construct(
        private readonly Config $config,
        private readonly DashboardHandler $dashboard,
        private readonly DashboardSettingsAuth $auth,
    ) {
    }

    public function handle(): void
    {
        if (!$this->dashboard->isAuthorized()) {
            $this->redirectToDashboard();

            return;
        }

        if (!$this->auth->isConfigured((string) $this->config->get('dashboard.setting_pass', ''))) {
            http_response_code(503);
            header('Content-Type: text/html; charset=utf-8');
            echo '<!DOCTYPE html><html><body style="background:#070b12;color:#eef2ff;font-family:sans-serif;padding:2rem"><h1>Settings disabled</h1><p>Set DASHBOARD_SETTING_PASS in .env</p></body></html>';

            return;
        }

        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');

        $token = htmlspecialchars(trim((string) ($_GET['token'] ?? '')), ENT_QUOTES, 'UTF-8');
        $assetBase = 'assets';

        echo <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Settings — Trading Bot</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:ital,opsz,wght@0,9..40,400;0,9..40,500;0,9..40,600;0,9..40,700;1,9..40,400&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="{$assetBase}/dashboard.css">
<link rel="stylesheet" href="{$assetBase}/settings.css">
<script defer src="{$assetBase}/settings.js"></script>
</head>
<body class="settings-body">
<div class="bg-grid"></div>
<div class="bg-glow bg-glow-a"></div>
<div class="bg-glow bg-glow-b"></div>
<div class="bg-glow bg-glow-c"></div>
<div id="settings-app" class="settings-app">
<aside class="settings-sidebar">
<div class="settings-sidebar-head">
<a href="dashboard.php?token={$token}" class="settings-back" title="Back to dashboard">
<svg width="18" height="18" viewBox="0 0 24 24" fill="none"><path d="M15 18l-6-6 6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
</a>
<div class="settings-brand">
<div class="settings-brand-mark">⚙</div>
<div>
<strong>Configuration</strong>
<span>تنظیمات ربات</span>
</div>
</div>
</div>
<div class="settings-search-wrap">
<svg width="16" height="16" viewBox="0 0 24 24" fill="none"><circle cx="11" cy="11" r="7" stroke="currentColor" stroke-width="1.8"/><path d="M20 20l-3-3" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
<input id="settings-search" type="search" placeholder="Search settings…" autocomplete="off">
</div>
<div id="settings-book-tabs" class="settings-book-tabs" role="tablist" aria-label="Settings books"></div>
<nav id="settings-nav" class="settings-nav" aria-label="Settings groups"></nav>
</aside>
<main class="settings-main">
<header class="settings-header">
<div>
<p class="settings-eyebrow">Environment editor</p>
<h1 id="settings-group-title">Settings</h1>
<p id="settings-group-subtitle" class="settings-subtitle">Edit bot configuration values</p>
</div>
<div class="settings-header-actions">
<span id="settings-change-count" class="settings-change-pill" hidden>0 changes</span>
<button type="button" id="settings-save-top" class="settings-save-btn" disabled>Save changes</button>
</div>
</header>
<div id="settings-content" class="settings-content">
<div class="settings-loading">
<div class="settings-spinner"></div>
<p>Loading configuration…</p>
</div>
</div>
</main>
</div>
<div id="settings-toast" class="settings-toast" hidden></div>
<div id="settings-modal-root"></div>
<script>window.__DASHBOARD_TOKEN__ = "{$token}";</script>
</body>
</html>
HTML;
    }

    private function redirectToDashboard(): void
    {
        $token = trim((string) ($_GET['token'] ?? ''));

        if ($token !== '') {
            header('Location: dashboard.php?token=' . rawurlencode($token));

            return;
        }

        header('Location: dashboard.php');
    }
}
