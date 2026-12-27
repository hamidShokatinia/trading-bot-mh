<?php

declare(strict_types=1);

namespace TradingBot\Repository;

use PDO;
use TradingBot\Strategies\StrategyEnablement;
use TradingBot\Support\Config;

final class StrategyRepository implements StrategyRepositoryInterface
{
    private readonly StrategyEnablement $enablement;

    public function __construct(
        private readonly PDO $pdo,
        Config|StrategyEnablement|null $configOrEnablement = null,
    ) {
        if ($configOrEnablement instanceof StrategyEnablement) {
            $this->enablement = $configOrEnablement;
        } elseif ($configOrEnablement instanceof Config) {
            $this->enablement = new StrategyEnablement($configOrEnablement, $this->pdo);
        } else {
            $this->enablement = new StrategyEnablement(new Config([]), $this->pdo);
        }
    }

    public function enabled(): array
    {
        $out = [];
        foreach ($this->catalog() as $record) {
            if ($this->enablement->isEnabled($record->slug)) {
                $out[] = $record;
            }
        }

        return $out;
    }

    public function catalog(): array
    {
        $this->ensureCatalogRows();

        $stmt = $this->pdo->query('SELECT * FROM strategies ORDER BY id ASC');
        $rows = $stmt === false ? [] : $stmt->fetchAll();
        $bySlug = [];
        $allowed = array_flip(StrategyEnablement::CATALOG);

        foreach ($rows ?: [] as $row) {
            $record = $this->map($row);
            if (isset($allowed[$record->slug])) {
                $bySlug[$record->slug] = $record;
            }
        }

        $out = [];
        foreach (StrategyEnablement::CATALOG as $slug) {
            if (isset($bySlug[$slug])) {
                $out[] = $bySlug[$slug];
            }
        }

        return $out;
    }

    private function ensureCatalogRows(): void
    {
        static $ensured = false;
        if ($ensured) {
            return;
        }
        $ensured = true;

        $meta = [
            'martingale' => ['Martingale DCA', 'Multi-step Dollar-Cost Averaging (DCA) Martingale with dynamic leverage and ATR/RSI/BB signals'],
            'ny_session' => ['NY Session', 'Paper-only New York session liquidity, structure shift, and propulsion-block entries'],
        ];

        try {
            $select = $this->pdo->prepare('SELECT id FROM strategies WHERE slug = :slug LIMIT 1');
            $insert = $this->pdo->prepare(
                'INSERT INTO strategies (name, slug, description, enabled, configuration_json)
                 VALUES (:name, :slug, :description, 1, JSON_OBJECT())'
            );
            foreach ($meta as $slug => [$name, $description]) {
                $select->execute(['slug' => $slug]);
                if ($select->fetch() !== false) {
                    continue;
                }
                $insert->execute([
                    'name' => $name,
                    'slug' => $slug,
                    'description' => $description,
                ]);
            }
        } catch (\Throwable) {
            // Catalog remains whatever rows already exist.
        }
    }

    public function findBySlug(string $slug): ?StrategyRecord
    {
        $stmt = $this->pdo->prepare('SELECT * FROM strategies WHERE slug = :slug LIMIT 1');
        $stmt->execute(['slug' => $slug]);
        $row = $stmt->fetch();

        return $row ? $this->map($row) : null;
    }

    public function find(int $id): ?StrategyRecord
    {
        $stmt = $this->pdo->prepare('SELECT * FROM strategies WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row ? $this->map($row) : null;
    }

    private function map(array $row): StrategyRecord
    {
        $config = [];
        if (!empty($row['configuration_json'])) {
            $decoded = json_decode((string) $row['configuration_json'], true);
            $config = is_array($decoded) ? $decoded : [];
        }

        $slug = (string) $row['slug'];
        $dbEnabled = isset($row['enabled']) ? ((int) $row['enabled'] === 1) : true;

        return new StrategyRecord(
            (int) $row['id'],
            (string) $row['name'],
            $slug,
            (string) ($row['description'] ?? ''),
            $dbEnabled && $this->enablement->isEnabled($slug),
            $config,
        );
    }
}
