<?php

declare(strict_types=1);

namespace TradingBot\Strategies;

use TradingBot\Support\Config;
use TradingBot\Trading\TradingProfileResolver;

final class StrategyEnablement
{
    public const CATALOG = [
        'martingale',
        'ny_session',
    ];

    private readonly TradingProfileResolver $profiles;

    public function __construct(
        private readonly Config $config,
        private readonly ?\PDO $pdo = null,
    ) {
        $this->profiles = new TradingProfileResolver($config);
    }

    public function isEnabled(string $slug): bool
    {
        $slug = trim($slug);
        if (!in_array($slug, self::CATALOG, true)) {
            return false;
        }

        if ($this->pdo instanceof \PDO) {
            try {
                $stmt = $this->pdo->prepare('SELECT enabled FROM strategies WHERE slug = :slug LIMIT 1');
                $stmt->execute(['slug' => $slug]);
                $val = $stmt->fetchColumn();
                if ($val !== false) {
                    return (int) $val === 1;
                }
            } catch (\Throwable) {
            }
        }

        if ($this->profiles->live()->isStrategyEnabled($slug)
            || $this->profiles->paper()->isStrategyEnabled($slug)
        ) {
            return true;
        }

        $configured = $this->config->get('strategies.' . $slug . '.enabled');
        if ($configured !== null) {
            return (bool) $configured;
        }

        return $slug === 'martingale' || $slug === 'ny_session';
    }

    public function isEnabledForMode(string $slug, string $mode): bool
    {
        $slug = trim($slug);
        if (!in_array($slug, self::CATALOG, true)) {
            return false;
        }

        if ($this->pdo instanceof \PDO) {
            try {
                $stmt = $this->pdo->prepare('SELECT enabled FROM strategies WHERE slug = :slug LIMIT 1');
                $stmt->execute(['slug' => $slug]);
                $val = $stmt->fetchColumn();
                if ($val !== false && (int) $val === 0) {
                    return false;
                }
            } catch (\Throwable) {
            }
        }

        return $this->profiles->profile($mode)->isStrategyEnabled($slug);
    }

    /**
     * @return list<string>
     */
    public function enabledSlugs(): array
    {
        $out = [];
        foreach (self::CATALOG as $slug) {
            if ($this->isEnabled($slug)) {
                $out[] = $slug;
            }
        }

        return $out;
    }

    /**
     * SQL fragment: AND alias.slug IN (...)
     */
    public function sqlIn(string $alias = 's'): string
    {
        $slugs = $this->enabledSlugs();
        if ($slugs === []) {
            return ' AND 1 = 0';
        }

        $quoted = [];
        foreach ($slugs as $slug) {
            $quoted[] = "'" . str_replace("'", "''", $slug) . "'";
        }

        return ' AND ' . $alias . '.slug IN (' . implode(', ', $quoted) . ')';
    }
}
