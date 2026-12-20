<?php

declare(strict_types=1);

namespace TradingBot\Ai;

use TradingBot\Signals\SignalEngine;
use TradingBot\Support\AppTime;
use TradingBot\Support\Logger;
use TradingBot\Trading\TradingProfile;

final class PendingEntryFiller
{
    public function __construct(
        private readonly PendingEntryRepositoryInterface $pending,
        private readonly SignalEngine $engine,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @param array<string, float> $pricesBySymbol
     * @return int opened count
     */
    public function process(TradingProfile $profile, array $pricesBySymbol): int
    {
        $prefix = $profile->mode === 'live' ? 'live' : 'sim';
        $pending = $this->pending->listPending($prefix);
        $opened = 0;
        $now = AppTime::now();

        foreach ($pending as $entry) {
            $id = (int) $entry['id'];
            $expiresAt = (string) ($entry['expires_at'] ?? '');
            if ($expiresAt !== '' && $expiresAt <= $now) {
                $this->pending->markExpired($id);
                $this->logger->event('AI pending entry expired', [
                    'label' => 'ai_analyst',
                    'ai_decision' => 'WAIT',
                    'pending_id' => $id,
                    'symbol' => $entry['symbol'] ?? '',
                    'fingerprint' => $entry['fingerprint'] ?? '',
                ]);
                continue;
            }

            $symbol = strtoupper((string) ($entry['symbol'] ?? ''));
            if ($symbol === '' || !isset($pricesBySymbol[$symbol])) {
                continue;
            }

            $price = (float) $pricesBySymbol[$symbol];
            $side = (string) ($entry['side'] ?? '');
            $target = (float) ($entry['entry_price'] ?? 0);
            $entryMin = isset($entry['entry_min']) ? (float) $entry['entry_min'] : null;
            $entryMax = isset($entry['entry_max']) ? (float) $entry['entry_max'] : null;
            if ($target <= 0 || !$this->isTouched($side, $price, $target, $entryMin, $entryMax)) {
                continue;
            }

            $position = $this->engine->openFromPending($entry, $price, $profile);
            if ($position === null) {
                continue;
            }

            $this->pending->markFilled($id, $position->id);
            $opened++;
            $this->logger->event('AI pending entry filled', [
                'label' => 'ai_analyst',
                'ai_decision' => 'WAIT',
                'ai_labels' => $entry['labels'] ?? [],
                'pending_id' => $id,
                'position_id' => $position->id,
                'symbol' => $symbol,
                'fill_price' => $price,
                'target_entry' => $target,
            ]);
        }

        return $opened;
    }

    private function isTouched(string $side, float $mark, float $entry, ?float $entryMin = null, ?float $entryMax = null): bool
    {
        if ($entryMin !== null && $entryMax !== null && $entryMin > 0 && $entryMax > 0) {
            $lo = min($entryMin, $entryMax);
            $hi = max($entryMin, $entryMax);

            return $mark >= $lo && $mark <= $hi;
        }

        if ($side === 'LONG') {
            return $mark <= $entry;
        }

        if ($side === 'SHORT') {
            return $mark >= $entry;
        }

        return false;
    }
}
