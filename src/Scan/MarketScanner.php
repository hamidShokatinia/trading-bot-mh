<?php

declare(strict_types=1);

namespace TradingBot\Scan;

use TradingBot\Ai\PendingEntryFiller;
use TradingBot\Data\MarketDataProvider;
use TradingBot\Indicators\IndicatorCalculator;
use TradingBot\Repository\PositionRepositoryInterface;
use TradingBot\Repository\StrategyRecord;
use TradingBot\Repository\StrategyRepositoryInterface;
use TradingBot\Risk\RiskManager;
use TradingBot\Signals\SignalEngine;
use TradingBot\Strategies\Martingale\MartingaleCycleManager;
use TradingBot\Strategies\StrategyEnablement;
use TradingBot\Strategies\StrategyFactory;
use TradingBot\Support\AppTime;
use TradingBot\Support\Config;
use TradingBot\Support\CronLock;
use TradingBot\Support\Format;
use TradingBot\Support\Logger;
use TradingBot\Trading\OrderManager;
use TradingBot\Trading\TradingProfile;
use Throwable;

final class MarketScanner
{
    public function __construct(
        private readonly Config $config,
        private readonly Logger $logger,
        private readonly CronLock $lock,
        private readonly MarketDataProvider $market,
        private readonly StrategyRepositoryInterface $strategies,
        private readonly StrategyFactory $factory,
        private readonly SignalEngine $engine,
        private readonly IndicatorCalculator $indicators,
        private readonly PositionRepositoryInterface $positions,
        private readonly RiskManager $risk,
        private readonly ?PendingEntryFiller $pendingFiller = null,
        private readonly ?OrderManager $orderManager = null,
        private readonly ?MartingaleCycleManager $martingale = null,
    ) {
    }

    public function run(bool $alreadyLocked = false): void
    {
        if (!$alreadyLocked && !$this->lock->acquire('market_scan', 180)) {
            echo '[' . AppTime::now() . '] Market scan already running' . PHP_EOL;
            return;
        }

        try {
            $started = '[' . AppTime::now() . '] Market scan started';
            echo $started . PHP_EOL . PHP_EOL;

            $token = trim((string) $this->config->get('telegram.bot_token', ''));
            $chatId = trim((string) $this->config->get('telegram.chat_id', ''));
            if ($token === '' || $chatId === '') {
                echo 'TELEGRAM DISABLED: TELEGRAM_BOT_TOKEN or TELEGRAM_CHAT_ID is empty' . PHP_EOL . PHP_EOL;
            }

            $profiles = $this->risk->activeProfiles();
            $liveOn = $this->risk->liveEnabled();
            $paperOn = $this->risk->paperEnabled();
            echo 'Trading books: LIVE=' . ($liveOn ? 'ON' : 'OFF')
                . ' PAPER=' . ($paperOn ? 'ON' : 'OFF')
                . PHP_EOL . PHP_EOL;

            foreach ($profiles as $profile) {
                $this->printCapMessages($profile);
            }

            if ($profiles === []) {
                echo 'No trading books enabled (LIVE_ENABLED / PAPER_ENABLED).' . PHP_EOL;
                return;
            }

            $timeframe = (string) $this->config->get('market.default_timeframe', '5m');
            $limit = (int) $this->config->get('market.candle_limit', 300);
            $catalog = $this->strategies->catalog();
            $martingalePrefetch = $this->prefetchMartingaleCandles($profiles, $catalog, $limit);

            $qualified = 0;
            $openedCount = 0;

            foreach ($profiles as $profile) {
                $row = $this->logger->withBook(
                    $profile->mode,
                    fn (): array => $this->runProfile($profile, $catalog, $timeframe, $limit, $martingalePrefetch)
                );
                $qualified += $row['qualified'];
                $openedCount += $row['opened'];
            }

            echo 'Scan completed.' . PHP_EOL;
            if ($this->extraSystemLogs()) {
                $this->logger->info('Market scan completed', [
                    'qualified_signals' => $qualified,
                    'opened' => $openedCount,
                    'live_enabled' => $liveOn,
                    'paper_enabled' => $paperOn,
                ]);
            }
            if ($openedCount > 0) {
                $this->logger->event('Market scan opened positions', [
                    'qualified_signals' => $qualified,
                    'opened' => $openedCount,
                ]);
            }        } finally {
            if (!$alreadyLocked) {
                $this->lock->release('market_scan');
            }
        }
    }

    /**
     * @param list<StrategyRecord> $catalog
     * @param array<string, array<string, list<\TradingBot\Data\Candle>>> $martingalePrefetch
     * @return array{evaluations: list<array<string, mixed>>, qualified: int, opened: int}
     */
    private function runProfile(
        TradingProfile $profile,
        array $catalog,
        string $timeframe,
        int $limit,
        array $martingalePrefetch = []
    ): array {
        $enabled = [];
        foreach ($catalog as $record) {
            if ($profile->isStrategyEnabled($record->slug)) {
                $enabled[] = $record;
            }
        }

        $symbols = $profile->symbols;
        $slugs = array_map(static fn ($record): string => (string) $record->slug, $enabled);

        echo '--- ' . strtoupper($profile->mode) . ' ---' . PHP_EOL;
        echo 'Symbols: ' . ($symbols === [] ? '(none)' : implode(',', $symbols)) . PHP_EOL;
        echo 'Strategies: ' . ($slugs === [] ? '(none)' : implode(',', $slugs)) . PHP_EOL . PHP_EOL;

        if ($enabled === [] || $symbols === []) {
            $profileFlags = [];
            foreach (StrategyEnablement::CATALOG as $slug) {
                $profileFlags[$slug] = $profile->isStrategyEnabled($slug);
            }
            $catalogSlugs = array_map(
                static fn (StrategyRecord $record): string => (string) $record->slug,
                $catalog
            );
            $reason = $symbols === []
                ? 'no_symbols'
                : ($catalog === [] ? 'empty_strategy_catalog' : 'none_enabled_for_book');

            echo 'Skipping ' . $profile->mode . ': ' . $reason . PHP_EOL;
            echo '  catalog=' . ($catalogSlugs === [] ? '(none)' : implode(',', $catalogSlugs)) . PHP_EOL;
            echo '  enabled_flags=' . json_encode($profileFlags, JSON_UNESCAPED_SLASHES) . PHP_EOL . PHP_EOL;

            $this->logger->event('Market scan book skipped', [
                'mode' => $profile->mode,
                'reason' => $reason,
                'symbols' => $symbols,
                'strategies' => $slugs,
                'catalog' => $catalogSlugs,
                'profile_strategy_enabled' => $profileFlags,
            ]);
            return ['evaluations' => [], 'qualified' => 0, 'opened' => 0];
        }

        $evaluations = [];
        $qualified = 0;
        $openedCount = 0;

        $prices = [];
        foreach ($symbols as $symbol) {
            try {
                $candles = $this->market->getCandles((string) $symbol, $timeframe, min(5, $limit));
                if ($candles !== []) {
                    $last = $candles[array_key_last($candles)];
                    $prices[strtoupper((string) $symbol)] = (float) $last->close;
                }
            } catch (Throwable) {
                // Pending fill can skip symbols without a fresh price.
            }
        }
        if ($this->pendingFiller !== null && $prices !== []) {
            $openedCount += $this->pendingFiller->process($profile, $prices);
        }

        $nyOpened = $this->scanNySession($profile, $enabled);
        $qualified += $nyOpened;
        $openedCount += $nyOpened;

        if ($this->martingale !== null) {
            foreach ($enabled as $record) {
                if ($record->slug !== 'martingale') {
                    continue;
                }
                try {
                    $mtgCfg = \TradingBot\Strategies\Martingale\MartingaleConfig::forBook($this->config, $profile->mode);
                    $mtgCandles = $martingalePrefetch[$mtgCfg->timeframe] ?? [];
                    $mirrorOnly = $profile->mode === 'paper'
                        && $this->risk->liveEnabled()
                        && $this->risk->profile('live')->isStrategyEnabled('martingale')
                        && \TradingBot\Strategies\Martingale\MartingaleConfig::forBook($this->config, 'live')->enabled;
                    $mtgStats = $this->martingale->scanBook($profile, (int) $record->id, $mtgCandles, $mtgCfg->timeframe, $mirrorOnly);
                    $qualified += $mtgStats['opened'];
                    $openedCount += $mtgStats['opened'];
                    echo sprintf(
                        '  [Martingale DCA] scanned=%d safety_orders=%d opened=%d closed=%d',
                        $mtgStats['scanned'],
                        $mtgStats['safety_orders'],
                        $mtgStats['opened'],
                        $mtgStats['closed']
                    ) . PHP_EOL;
                } catch (Throwable $exception) {
                    $this->logger->exception('Martingale book scan failed', $exception, [
                        'mode' => $profile->mode,
                    ]);
                }
            }
        }

        if ($this->extraSystemLogs()) {
            $this->logger->info('Market scan book finished', [
                'mode' => $profile->mode,
                'symbols' => count($symbols),
                'qualified' => $qualified,
                'opened' => $openedCount,
                'strategies' => $slugs,
            ]);
        }

        return [
            'evaluations' => $evaluations,
            'qualified' => $qualified,
            'opened' => $openedCount,
        ];
    }

    /**
     * @param list<StrategyRecord> $enabled
     */
    private function scanNySession(TradingProfile $profile, array $enabled): int
    {
        $record = null;
        foreach ($enabled as $candidate) {
            if ($candidate->slug === 'ny_session') {
                $record = $candidate;
                break;
            }
        }
        if ($record === null) {
            return 0;
        }

        if (!$profile->isPaper()) {
            echo '  [NY Session] skipped: paper-only, live book refused' . PHP_EOL;
            $this->logger->event('NY session skipped on live book', [
                'mode' => $profile->mode,
            ]);

            return 0;
        }

        if (!$profile->isStrategyEnabled('ny_session')) {
            return 0;
        }

        $configured = array_map(
            static fn ($symbol): string => strtoupper(trim((string) $symbol)),
            (array) $this->config->get('strategies.ny_session.symbols', ['XAUUSDT', 'BTCUSDT', 'ETHUSDT'])
        );
        $book = array_map(static fn ($symbol): string => strtoupper(trim((string) $symbol)), $profile->symbols);
        $symbols = [];
        foreach ($configured as $symbol) {
            if ($symbol !== '' && in_array($symbol, $book, true)) {
                $symbols[] = $symbol;
            }
        }
        if ($symbols === []) {
            echo '  [NY Session] skipped: no paper symbols in NY_SESSION_SYMBOLS' . PHP_EOL;

            return 0;
        }

        try {
            $strategy = $this->factory->make('ny_session');
        } catch (Throwable $exception) {
            $this->logger->exception('NY session factory failed', $exception, ['mode' => $profile->mode]);

            return 0;
        }

        $opened = 0;
        $scanned = 0;
        foreach ($symbols as $symbol) {
            $scanned++;
            try {
                $candles = $this->market->getCandles($symbol, '1m', 1000);
                $position = $this->engine->process(
                    $symbol,
                    '1m',
                    $candles,
                    $strategy,
                    (int) $record->id,
                    'ny_session',
                    null,
                    $profile
                );
                if ($position !== null) {
                    $opened++;
                }
            } catch (Throwable $exception) {
                $this->logger->exception('NY session scan failed', $exception, [
                    'mode' => $profile->mode,
                    'symbol' => $symbol,
                ]);
            }
        }

        echo sprintf('  [NY Session] scanned=%d opened=%d', $scanned, $opened) . PHP_EOL;

        return $opened;
    }

    private function printCapMessages(TradingProfile $profile): void
    {
        $label = strtoupper($profile->mode);
        $profitCap = $profile->maxProfitPercent;
        $closedPct = $this->risk->sumClosedLeveragedPercent($profile);
        if ($profitCap > 0.0 && $closedPct + 1e-12 >= $profitCap) {
            echo 'PROFIT CAP [' . $label . ']: today leveraged PnL '
                . Format::number($closedPct, 2) . '% >= '
                . Format::number($profitCap, 2) . '%. No new ' . $profile->mode . ' positions until '
                . AppTime::resetTimeLabel() . '.' . PHP_EOL . PHP_EOL;
        }

        $lossCap = $profile->maxLossPercent;
        $openUnrealized = $this->risk->storedOpenUnrealizedPercents($profile);
        $dayNet = $this->risk->dayLeveragedPercent($openUnrealized, $profile);
        if ($lossCap > 0.0 && $this->risk->lossCapReachedWithOpen($openUnrealized, $profile)) {
            echo 'DAILY LOSS CAP [' . $label . ']: today day net leveraged PnL '
                . Format::number($dayNet, 2) . '% <= -'
                . Format::number($lossCap, 2) . '%. No new ' . $profile->mode . ' positions until '
                . AppTime::resetTimeLabel() . '.' . PHP_EOL . PHP_EOL;
        }

        if ($this->risk->lossHaltActive($profile)) {
            echo 'DAILY LOSS CAP HALT [' . $label . ']: ' . $profile->mode . ' entries halted until '
                . AppTime::resetTimeLabel() . ' (max loss -'
                . Format::number($lossCap, 2) . '%).' . PHP_EOL . PHP_EOL;
        }

        if ($this->risk->minProfitHaltActive($profile)) {
            $minProfit = $this->risk->minProfitPercent($profile);
            echo 'MIN PROFIT PROTECTION [' . $label . ']: ' . $profile->mode . ' entries halted until '
                . AppTime::resetTimeLabel() . ' (floor '
                . Format::number($minProfit, 2) . '%).' . PHP_EOL . PHP_EOL;
        }
    }

    /**
     * Prefetch Martingale candles once per (timeframe, symbol) so Live and Paper evaluate the exact same snapshot.
     *
     * @param list<TradingProfile> $profiles
     * @param list<StrategyRecord> $catalog
     * @return array<string, array<string, list<\TradingBot\Data\Candle>>>
     */
    private function prefetchMartingaleCandles(array $profiles, array $catalog, int $limit): array
    {
        if ($this->martingale === null) {
            return [];
        }

        $hasMartingale = false;
        foreach ($catalog as $record) {
            if ($record->slug === 'martingale') {
                $hasMartingale = true;
                break;
            }
        }
        if (!$hasMartingale) {
            return [];
        }

        $blacklisted = array_map('strtoupper', (array) $this->config->get('trading.blacklisted_symbols', []));
        $candleLimit = max(60, $limit);
        $byTf = [];

        foreach ($profiles as $profile) {
            if (!$profile->isStrategyEnabled('martingale')) {
                continue;
            }
            $mtgCfg = \TradingBot\Strategies\Martingale\MartingaleConfig::forBook($this->config, $profile->mode);
            if (!$mtgCfg->enabled) {
                continue;
            }
            $tf = $mtgCfg->timeframe;
            $symbols = $mtgCfg->symbols !== [] ? $mtgCfg->symbols : $profile->symbols;
            foreach ($symbols as $rawSymbol) {
                $sym = strtoupper(trim((string) $rawSymbol));
                if ($sym === '' || in_array($sym, $blacklisted, true)) {
                    continue;
                }
                if (isset($byTf[$tf][$sym])) {
                    continue;
                }
                try {
                    $byTf[$tf][$sym] = $this->market->getCandles($sym, $tf, $candleLimit);
                } catch (Throwable) {
                    // scanBook will retry or log individually if needed.
                }
            }
        }

        return $byTf;
    }

    private function extraSystemLogs(): bool
    {
        return (bool) $this->config->get('app.extra_system_logs', false);
    }
}
