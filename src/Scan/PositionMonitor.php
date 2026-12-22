<?php

declare(strict_types=1);

namespace TradingBot\Scan;

use TradingBot\Data\Candle;
use TradingBot\Data\MarketDataProvider;
use TradingBot\Data\Ticker;
use TradingBot\Data\ToobitQuoteWebsocket;
use TradingBot\Notifications\NotificationService;
use TradingBot\Notifications\SignalFormatter;
use TradingBot\Repository\PositionRepositoryInterface;
use TradingBot\Repository\PositionUpdateRepositoryInterface;
use TradingBot\Risk\RiskManager;
use TradingBot\Strategies\Martingale\MartingaleCycleManager;
use TradingBot\Support\AppTime;
use TradingBot\Support\Config;
use TradingBot\Support\CronLock;
use TradingBot\Support\Format;
use TradingBot\Support\Logger;
use TradingBot\Trading\PnLCalculator;
use TradingBot\Trading\Position;
use TradingBot\Trading\PositionManager;
use TradingBot\Trading\TradingProfile;
use Throwable;

final class PositionMonitor
{
    private const WS_PRICE_PERSIST_SECONDS = 5.0;
    private const WS_OPEN_REFRESH_SECONDS = 3.0;
    private const WS_EXCHANGE_SYNC_SECONDS = 15.0;

    public function __construct(
        private readonly Config $config,
        private readonly Logger $logger,
        private readonly CronLock $lock,
        private readonly MarketDataProvider $market,
        private readonly PositionRepositoryInterface $positions,
        private readonly PositionUpdateRepositoryInterface $updates,
        private readonly PositionManager $manager,
        private readonly NotificationService $notifications,
        private readonly SignalFormatter $formatter,
        private readonly PnLCalculator $pnl,
        private readonly RiskManager $risk,
        private readonly ToobitQuoteWebsocket $quoteWebsocket,
        private readonly ?MartingaleCycleManager $martingale = null,
    ) {
    }

    public function run(bool $alreadyLocked = false): void
    {
        $startedAt = microtime(true);
        $live = $this->risk->profile('live');
        $paper = $this->risk->profile('paper');
        $books = [
            'live' => $live,
            'paper' => $paper,
        ];
        $budgetSeconds = $this->followBudgetSeconds($live, $paper);
        $lockTtl = max(60, $budgetSeconds + 5);

        if (!$alreadyLocked && !$this->lock->acquire('position_monitor', $lockTtl)) {
            echo '[' . AppTime::now() . '] Position monitor already running' . PHP_EOL;
            return;
        }

        try {
            echo '[' . AppTime::now() . '] Position monitor started' . PHP_EOL;
            if ($this->extraSystemLogs()) {
                $this->logger->info('Position monitor started');
            }

            try {
                $syncSummary = $this->manager->reconcileLivePositions();
                if (($syncSummary['imported'] ?? 0) > 0 || ($syncSummary['closed'] ?? 0) > 0) {
                    $this->logger->event('Live exchange positions reconciled', $syncSummary);
                }
            } catch (Throwable $exception) {
                $this->logger->exception('Live exchange position reconciliation failed', $exception);
            }

            if ($this->martingale !== null) {
                try {
                    $this->martingale->processActiveCycles();
                } catch (Throwable $exception) {
                    $this->logger->exception('Martingale cycle monitor failed', $exception);
                }
            }

            $open = $this->positions->open();

            if ($open === []) {
                echo 'No open positions.' . PHP_EOL;
                if ($this->extraSystemLogs()) {
                    $this->logger->info('Position monitor idle', ['open_positions' => 0]);
                }
                return;
            }

            $tickers = $this->fetchTickers($open);
            $haltedModes = [];
            foreach ($books as $profile) {
                if (!$profile->enabled) {
                    continue;
                }
                if ($this->maybeProtectLossCap($open, $tickers, $profile)) {
                    echo 'Monitor daily loss cap protection triggered (' . $profile->mode . ').' . PHP_EOL;
                    $haltedModes[$profile->mode] = true;
                    continue;
                }

                if ($this->maybeProtectMinProfit($open, $tickers, $profile)) {
                    echo 'Monitor min profit protection triggered (' . $profile->mode . ').' . PHP_EOL;
                    $haltedModes[$profile->mode] = true;
                }
            }

            if ($haltedModes !== []) {
                $open = $this->positions->open();
                if ($open === []) {
                    echo 'Monitor completed after cap protection.' . PHP_EOL;
                    return;
                }
            }

            $openUnrealizedByBook = [
                'live' => $this->openUnrealizedPercents($open, $tickers, 'live'),
                'paper' => $this->openUnrealizedPercents($open, $tickers, 'paper'),
            ];
            foreach ($books as $bookKey => $bookProfile) {
                $bookUnrealizedList = $openUnrealizedByBook[$bookKey];
                if ($this->risk->profitCapCloseEnabled($bookProfile)
                    && $this->risk->profitCapReachedWithOpen($bookUnrealizedList, $bookProfile)
                ) {
                    $dayPnl = $this->risk->dayLeveragedPercent($bookUnrealizedList, $bookProfile);
                    echo 'PROFIT CAP HARVEST [' . $bookKey . ']: day leveraged PnL '
                        . Format::number($dayPnl, 2) . '% >= '
                        . Format::number($bookProfile->maxProfitPercent, 2) . '%.' . PHP_EOL;
                }
            }

            foreach ($open as $position) {
                try {
                    $posBook = $this->positionBookKey($position);
                    $bookUnrealized = $openUnrealizedByBook[$posBook];
                    $this->logger->withBook(
                        $posBook,
                        function () use ($position, $tickers, $bookUnrealized): void {
                            $this->monitorOne($position, $tickers, $bookUnrealized, true);
                        }
                    );
                } catch (Throwable $exception) {
                    $this->logger->exception('Position monitor failed', $exception, [
                        'position_id' => $position->id,
                        'symbol' => $position->symbol,
                    ]);
                    echo $position->symbol . ' #' . $position->id . ' ERROR: ' . $exception->getMessage() . PHP_EOL;
                }
            }

            $this->followOpenPositions($startedAt, $budgetSeconds, $live, $paper);

            echo 'Monitor completed.' . PHP_EOL;
            if ($this->extraSystemLogs()) {
                $this->logger->info('Position monitor completed', [
                    'open_positions' => count($this->positions->open()),
                    'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                ]);
            }
        } finally {
            if (!$alreadyLocked) {
                $this->lock->release('position_monitor');
            }
        }
    }

    private function followBudgetSeconds(
        TradingProfile $live,
        TradingProfile $paper
    ): int {
        $budget = 1;
        foreach ([$live, $paper] as $profile) {
            $mode = $this->transportMode($profile);
            if ($mode === 'ws') {
                $budget = max($budget, max(5, min(120, $profile->openPositionWsSeconds)));
            } elseif ($mode === 'poll') {
                $budget = max($budget, max(1, $profile->openPositionPollBudgetSeconds));
            }
        }

        return $budget;
    }

    /**
     * Resolve how open positions for a book are followed: websocket, HTTP poll, or none.
     *
     * WS wins when enabled, matching cron/position_monitor.php budget selection.
     *
     * @return 'ws'|'poll'|'off'
     */
    private function transportMode(TradingProfile $profile): string
    {
        if (!$profile->enabled) {
            return 'off';
        }

        if ($profile->openPositionWsEnabled) {
            return 'ws';
        }

        if ($profile->openPositionPollEnabled) {
            return 'poll';
        }

        return 'off';
    }

    private function positionBookKey(Position $position): string
    {
        return $position->isExchangeLive() ? 'live' : 'paper';
    }

    private function positionMatchesProfile(Position $position, TradingProfile $profile): bool
    {
        if ($profile->isLive()) {
            return $position->isExchangeLive();
        }

        return !$position->isExchangeLive();
    }

    private function followOpenPositions(
        float $startedAt,
        int $budgetSeconds,
        TradingProfile $live,
        TradingProfile $paper
    ): void {
        $liveMode = $this->transportMode($live);
        $paperMode = $this->transportMode($paper);
        if ($liveMode === 'off' && $paperMode === 'off') {
            return;
        }

        if ($liveMode === 'ws' || $paperMode === 'ws') {
            $this->streamOpenPositions($startedAt, $budgetSeconds, $live, $paper, $liveMode, $paperMode);

            return;
        }

        $this->pollOpenPositions($startedAt, $budgetSeconds, $live, $paper, $liveMode, $paperMode);
    }

    private function streamOpenPositions(
        float $startedAt,
        int $budgetSeconds,
        TradingProfile $live,
        TradingProfile $paper,
        string $liveMode,
        string $paperMode
    ): void {
        $deadline = $startedAt + $budgetSeconds;
        echo 'OPEN WS: streaming marks until budget (' . $budgetSeconds . 's)...' . PHP_EOL;

        while (microtime(true) < $deadline) {
            $open = $this->positions->open();
            if ($open === []) {
                echo 'OPEN WS: no open positions left.' . PHP_EOL;
                return;
            }

            $followed = $this->positionsForTransport($open, $liveMode, $paperMode);
            if ($followed === []) {
                echo 'OPEN WS: no positions use WS/poll transport.' . PHP_EOL;
                return;
            }

            $wsSymbols = $this->symbolsForTransportMode($followed, $liveMode, $paperMode, 'ws');
            if ($wsSymbols === []) {
                echo 'OPEN WS: no live/paper WS positions; using HTTP poll only.' . PHP_EOL;
                $this->pollOpenPositions($startedAt, $budgetSeconds, $live, $paper, $liveMode, $paperMode);

                return;
            }

            /** @var array<int, Position> $byId */
            $byId = [];
            foreach ($followed as $position) {
                $byId[$position->id] = $position;
            }

            /** @var array<string, float> $marks */
            $marks = [];
            /** @var array<int, float> $lastPersistAt */
            $lastPersistAt = [];
            /** @var array<int, float> $lastExchangeSyncAt */
            $lastExchangeSyncAt = [];
            $lastOpenRefreshAt = microtime(true);
            $lastPollEvalAt = 0.0;
            $restart = false;
            $stopSession = false;

            $pollInterval = $this->pollIntervalSeconds($live, $paper, $liveMode, $paperMode);

            echo 'OPEN WS: listening ' . implode(',', $wsSymbols)
                . ' (' . count($byId) . ' position(s); WS symbols only)' . PHP_EOL;

            $session = [
                'byId' => $byId,
                'marks' => $marks,
                'lastPersistAt' => $lastPersistAt,
                'lastExchangeSyncAt' => $lastExchangeSyncAt,
                'lastOpenRefreshAt' => $lastOpenRefreshAt,
                'lastPollEvalAt' => $lastPollEvalAt,
                'restart' => $restart,
                'stopSession' => $stopSession,
                'wsSymbols' => $wsSymbols,
                'live' => $live,
                'paper' => $paper,
                'liveMode' => $liveMode,
                'paperMode' => $paperMode,
                'pollInterval' => $pollInterval,
                'deadline' => $deadline,
            ];

            try {
                $this->quoteWebsocket->listen(
                    $wsSymbols,
                    $deadline,
                    function (string $spot, float $price) use (&$session): void {
                        $this->handleOpenPositionWsTick($session, $spot, $price);
                    },
                    function () use (&$session): void {
                        $this->handleOpenPositionWsIdle($session);
                    },
                    static function () use (&$session): bool {
                        return empty($session['stopSession']);
                    }
                );
            } catch (Throwable $exception) {
                echo 'OPEN WS FAILED: ' . $exception->getMessage() . PHP_EOL;
                echo 'OPEN WS: falling back to HTTP poll for remaining budget.' . PHP_EOL;
                $fallbackLive = $liveMode === 'ws' ? 'poll' : $liveMode;
                $fallbackPaper = $paperMode === 'ws' ? 'poll' : $paperMode;
                $this->pollOpenPositions($startedAt, $budgetSeconds, $live, $paper, $fallbackLive, $fallbackPaper);

                return;
            }

            $byId = $session['byId'];
            $restart = (bool) $session['restart'];
            $stopSession = (bool) $session['stopSession'];

            if ($stopSession && !$restart) {
                if ($byId === []) {
                    echo 'OPEN WS: no open positions left.' . PHP_EOL;
                }

                return;
            }
        }

        echo 'OPEN WS: time budget reached.' . PHP_EOL;
    }

    /**
     * @param array<string, mixed> $session
     */
    private function handleOpenPositionWsTick(array &$session, string $spot, float $price): void
    {
        if (!empty($session['stopSession']) || $session['byId'] === []) {
            return;
        }

        /** @var array<int, Position> $byId */
        $byId = &$session['byId'];
        /** @var array<string, float> $marks */
        $marks = &$session['marks'];
        /** @var array<int, float> $lastPersistAt */
        $lastPersistAt = &$session['lastPersistAt'];
        /** @var array<int, float> $lastExchangeSyncAt */
        $lastExchangeSyncAt = &$session['lastExchangeSyncAt'];
        $live = $session['live'];
        $paper = $session['paper'];
        $liveMode = (string) $session['liveMode'];
        $paperMode = (string) $session['paperMode'];

        $marks[$spot] = $price;
        $tickers = $this->tickersFromMarks($marks);

        if ($this->protectCapsFromMarks($byId, $tickers, $live, $paper)) {
            $session['stopSession'] = true;

            return;
        }

        foreach ($byId as $id => $position) {
            if ($position->symbol !== $spot) {
                continue;
            }
            $posBook = $this->positionBookKey($position);
            $mode = $posBook === 'live' ? $liveMode : $paperMode;
            if ($mode !== 'ws') {
                continue;
            }

            $now = microtime(true);
            $persistPrice = !isset($lastPersistAt[$id])
                || ($now - $lastPersistAt[$id]) >= self::WS_PRICE_PERSIST_SECONDS;
            $syncExchange = !isset($lastExchangeSyncAt[$id])
                || ($now - $lastExchangeSyncAt[$id]) >= self::WS_EXCHANGE_SYNC_SECONDS;

            try {
                $updated = $this->logger->withBook(
                    $posBook,
                    fn (): Position => $this->monitorMark(
                        $position,
                        $price,
                        $this->openUnrealizedFromMemory($byId, $marks, $posBook),
                        $persistPrice,
                        $syncExchange,
                        ' WS'
                    )
                );
                if ($persistPrice || !$updated->isOpen()) {
                    $lastPersistAt[$id] = $now;
                }
                if ($syncExchange) {
                    $lastExchangeSyncAt[$id] = $now;
                }
                if ($updated->isOpen()) {
                    $byId[$id] = $updated;
                } else {
                    unset($byId[$id], $lastPersistAt[$id], $lastExchangeSyncAt[$id]);
                }
            } catch (Throwable $exception) {
                $this->logger->exception('Open position WebSocket tick failed', $exception, [
                    'position_id' => $position->id,
                    'symbol' => $position->symbol,
                ]);
                echo $position->symbol . ' #' . $position->id
                    . ' WS ERROR: ' . $exception->getMessage() . PHP_EOL;
            }
        }

        if ($byId === []) {
            $session['stopSession'] = true;
        }
    }

    /**
     * @param array<string, mixed> $session
     */
    private function handleOpenPositionWsIdle(array &$session): void
    {
        if (!empty($session['stopSession'])) {
            return;
        }

        /** @var array<int, Position> $byId */
        $byId = &$session['byId'];
        /** @var array<string, float> $marks */
        $marks = &$session['marks'];
        /** @var array<int, float> $lastPersistAt */
        $lastPersistAt = &$session['lastPersistAt'];
        /** @var array<int, float> $lastExchangeSyncAt */
        $lastExchangeSyncAt = &$session['lastExchangeSyncAt'];
        /** @var list<string> $wsSymbols */
        $wsSymbols = $session['wsSymbols'];
        $live = $session['live'];
        $paper = $session['paper'];
        $liveMode = (string) $session['liveMode'];
        $paperMode = (string) $session['paperMode'];
        $pollInterval = (int) $session['pollInterval'];
        $deadline = (float) $session['deadline'];

        $now = microtime(true);
        if (($now - (float) $session['lastOpenRefreshAt']) >= self::WS_OPEN_REFRESH_SECONDS) {
            $session['lastOpenRefreshAt'] = $now;
            $freshOpen = $this->positions->open();
            $followed = $this->positionsForTransport($freshOpen, $liveMode, $paperMode);
            $freshWsSymbols = $this->symbolsForTransportMode($followed, $liveMode, $paperMode, 'ws');
            sort($freshWsSymbols);
            $currentWsSymbols = $wsSymbols;
            sort($currentWsSymbols);
            if ($freshWsSymbols !== $currentWsSymbols) {
                $session['restart'] = true;
                $session['stopSession'] = true;

                return;
            }

            $nextById = [];
            foreach ($followed as $position) {
                $nextById[$position->id] = $byId[$position->id] ?? $position;
            }
            $byId = $nextById;
            if ($byId === []) {
                $session['stopSession'] = true;

                return;
            }
        }

        $lastMartingaleAt = (float) ($session['lastMartingaleAt'] ?? 0.0);
        if ($this->martingale !== null && ($now - $lastMartingaleAt) >= 15.0) {
            $session['lastMartingaleAt'] = $now;
            try {
                $this->martingale->processActiveCycles();
            } catch (Throwable $exception) {
                $this->logger->exception('Martingale WS idle cycle check failed', $exception);
            }
        }

        $lastIdleLiveSyncAt = (float) ($session['lastIdleLiveSyncAt'] ?? 0.0);
        if (($now - $lastIdleLiveSyncAt) >= self::WS_EXCHANGE_SYNC_SECONDS) {
            $session['lastIdleLiveSyncAt'] = $now;
            foreach ($byId as $id => $position) {
                if (!$position->isExchangeLive()) {
                    continue;
                }
                if (isset($lastExchangeSyncAt[$id]) && ($now - $lastExchangeSyncAt[$id]) < self::WS_EXCHANGE_SYNC_SECONDS) {
                    continue;
                }
                try {
                    $updated = $this->logger->withBook(
                        'live',
                        fn (): Position => $this->manager->syncExchangeState($position)
                    );
                    $lastExchangeSyncAt[$id] = $now;
                    if ($updated->isOpen()) {
                        $byId[$id] = $updated;
                    } else {
                        $this->echoClosed($updated);
                        $this->notifyClose($updated);
                        unset($byId[$id], $lastPersistAt[$id], $lastExchangeSyncAt[$id]);
                    }
                } catch (Throwable $exception) {
                    $this->logger->exception('Live WS idle exchange sync failed', $exception, [
                        'position_id' => $position->id,
                        'symbol' => $position->symbol,
                    ]);
                }
            }
            if ($byId === []) {
                $session['stopSession'] = true;

                return;
            }
        }

        if ($pollInterval <= 0 || ($now - (float) $session['lastPollEvalAt']) < $pollInterval) {
            return;
        }
        $session['lastPollEvalAt'] = $now;

        $pollSymbols = [];
        foreach ($byId as $position) {
            $posBook = $this->positionBookKey($position);
            $mode = $posBook === 'live' ? $liveMode : $paperMode;
            if ($mode !== 'poll') {
                continue;
            }
            $pollSymbols[] = $position->symbol;
        }
        if ($pollSymbols !== []) {
            foreach ($this->fetchTickersBySymbols(array_values(array_unique($pollSymbols))) as $symbol => $ticker) {
                if ($ticker instanceof Ticker) {
                    $marks[$symbol] = (float) $ticker->price;
                }
            }
        }

        $tickers = $this->tickersFromMarks($marks);
        if ($this->protectCapsFromMarks($byId, $tickers, $live, $paper)) {
            $session['stopSession'] = true;

            return;
        }

        foreach ($byId as $id => $position) {
            $posBook = $this->positionBookKey($position);
            $mode = $posBook === 'live' ? $liveMode : $paperMode;
            if ($mode !== 'poll') {
                continue;
            }
            $price = $marks[$position->symbol] ?? 0.0;
            if ($price <= 0.0) {
                continue;
            }
            try {
                $updated = $this->logger->withBook(
                    $posBook,
                    fn (): Position => $this->monitorMark(
                        $position,
                        $price,
                        $this->openUnrealizedFromMemory($byId, $marks, $posBook),
                        true,
                        true,
                        ' POLL'
                    )
                );
                $lastPersistAt[$id] = microtime(true);
                $lastExchangeSyncAt[$id] = microtime(true);
                if ($updated->isOpen()) {
                    $byId[$id] = $updated;
                } else {
                    unset($byId[$id], $lastPersistAt[$id], $lastExchangeSyncAt[$id]);
                }
            } catch (Throwable $exception) {
                $this->logger->exception('Open position poll-in-ws failed', $exception, [
                    'position_id' => $position->id,
                    'symbol' => $position->symbol,
                ]);
            }
        }

        if ($byId === [] || microtime(true) >= $deadline) {
            $session['stopSession'] = true;
        }
    }

    /**
     * @param list<Position> $open
     * @return list<Position>
     */
    private function positionsForTransport(
        array $open,
        string $liveMode,
        string $paperMode
    ): array {
        $out = [];
        foreach ($open as $position) {
            $mode = $this->positionBookKey($position) === 'live' ? $liveMode : $paperMode;
            if ($mode === 'ws' || $mode === 'poll') {
                $out[] = $position;
            }
        }

        return $out;
    }

    /**
     * @param list<Position> $open
     * @return list<string>
     */
    private function symbolsForTransportMode(
        array $open,
        string $liveMode,
        string $paperMode,
        string $wantMode
    ): array {
        $symbols = [];
        foreach ($open as $position) {
            $mode = $this->positionBookKey($position) === 'live' ? $liveMode : $paperMode;
            if ($mode === $wantMode) {
                $symbols[] = $position->symbol;
            }
        }

        return array_values(array_unique($symbols));
    }

    private function pollIntervalSeconds(
        TradingProfile $live,
        TradingProfile $paper,
        string $liveMode,
        string $paperMode
    ): int {
        $interval = PHP_INT_MAX;
        if ($liveMode === 'poll') {
            $interval = min($interval, max(1, $live->openPositionPollIntervalSeconds));
        }
        if ($paperMode === 'poll') {
            $interval = min($interval, max(1, $paper->openPositionPollIntervalSeconds));
        }

        return $interval === PHP_INT_MAX ? 0 : $interval;
    }

    /**
     * @param array<int, Position> $byId
     * @param array<string, float> $marks
     * @return list<float>
     */
    private function openUnrealizedFromMemory(array $byId, array $marks, string|bool $book): array
    {
        $targetBook = is_bool($book) ? ($book ? 'live' : 'paper') : strtolower(trim($book));
        $out = [];
        foreach ($byId as $position) {
            if ($this->risk->isPositionProtectedFromBookCaps($position)) {
                continue;
            }
            if ($this->positionBookKey($position) !== $targetBook) {
                continue;
            }
            $mark = $marks[$position->symbol] ?? (float) $position->currentPrice;
            if ($mark <= 0.0) {
                $mark = (float) $position->entryPrice;
            }
            $out[] = $this->pnl->leveragedPercent(
                $position->side,
                $position->entryPrice,
                $mark,
                $position->leverage
            );
        }

        return $out;
    }

    /**
     * @param array<string, float> $marks
     * @return array<string, Ticker>
     */
    private function tickersFromMarks(array $marks): array
    {
        $out = [];
        foreach ($marks as $symbol => $price) {
            $out[$symbol] = new Ticker($symbol, $price);
        }

        return $out;
    }

    /**
     * @param array<int, Position> $byId
     * @param array<string, Ticker> $tickers
     */
    private function protectCapsFromMarks(
        array &$byId,
        array $tickers,
        TradingProfile $live,
        TradingProfile $paper
    ): bool {
        $open = array_values($byId);
        $anyTriggered = false;
        foreach ([$live, $paper] as $profile) {
            if (!$profile->enabled) {
                continue;
            }
            if ($this->maybeProtectLossCap($open, $tickers, $profile)
                || $this->maybeProtectMinProfit($open, $tickers, $profile)
            ) {
                $anyTriggered = true;
                foreach ($byId as $id => $pos) {
                    if ($this->positionMatchesProfile($pos, $profile)
                        && !$this->risk->isPositionProtectedFromBookCaps($pos)
                    ) {
                        unset($byId[$id]);
                    }
                }
            }
        }

        return $anyTriggered && $byId === [];
    }

    /**
     * @param list<float> $openUnrealized
     */
    private function monitorMark(
        Position $position,
        float $marketPrice,
        array $openUnrealized,
        bool $persistPrice,
        bool $syncExchange,
        string $label
    ): Position {
        $priorStop = (float) $position->stopLoss;
        $decision = $this->manager->marketExitHit(
            $position->side,
            $marketPrice,
            $priorStop,
            (float) $position->takeProfit
        );

        if ($persistPrice || $decision !== null) {
            echo sprintf(
                '%s %s #%d%s market=%s sl=%s tp=%s decision=%s',
                $position->symbol,
                $position->side,
                $position->id,
                $label,
                Format::price($marketPrice),
                Format::price($priorStop),
                Format::price((float) $position->takeProfit),
                $decision ?? 'HOLD'
            ) . PHP_EOL;
        }

        $updated = $position;
        if ($syncExchange) {
            $updated = $this->manager->syncExchangeState($updated);
        }
        if ($updated->isOpen()) {
            $updated = $this->manager->applyPrice($updated, $marketPrice, false, $persistPrice);
        }

        if ($updated->isOpen() && abs((float) $updated->stopLoss - $priorStop) > 1e-12) {
            $this->logger->event('Profit lock moved stop loss', [
                'position_id' => $updated->id,
                'symbol' => $updated->symbol,
                'from' => $priorStop,
                'to' => (float) $updated->stopLoss,
                'mark' => $marketPrice,
            ]);
            echo sprintf(
                '%s #%d%s PROFIT LOCK SL %s -> %s (mark=%s)',
                $updated->symbol,
                $updated->id,
                $label,
                Format::price($priorStop),
                Format::price((float) $updated->stopLoss),
                Format::price($marketPrice)
            ) . PHP_EOL;
        }

        if ($updated->isOpen()
            && !($this->martingale !== null && $this->martingale->holdsMirroredPaperPosition($updated))
            && $this->risk->shouldHarvestOpenOnProfitCap($updated, $marketPrice, $this->pnl, $openUnrealized)
        ) {
            $gross = $this->pnl->grossLeveragedPercent($updated->side, $updated->entryPrice, $marketPrice, $updated->leverage);
            $fees = $this->pnl->feePercent($updated->side, $updated->entryPrice, $marketPrice, $updated->leverage);
            echo sprintf(
                '%s #%d PROFIT CAP CLOSE%s gross=%s fees=%s',
                $updated->symbol,
                $updated->id,
                $label,
                Format::percent($gross),
                Format::percent($fees)
            ) . PHP_EOL;
            $updated = $this->manager->close($updated, Position::CLOSED, $marketPrice);
            $this->echoClosed($updated);
            $this->notifyClose($updated, '↳ 📤 DAILY PROFIT CAP CLOSE');

            return $updated;
        }

        if (!$updated->isOpen()) {
            $this->echoClosed($updated);
            $this->notifyClose($updated);
        }

        return $updated;
    }

    private function pollOpenPositions(
        float $startedAt,
        int $budgetSeconds,
        TradingProfile $live,
        TradingProfile $paper,
        string $liveMode,
        string $paperMode
    ): void {
        if ($liveMode !== 'poll' && $paperMode !== 'poll') {
            return;
        }

        $interval = $this->pollIntervalSeconds($live, $paper, $liveMode, $paperMode);
        if ($interval <= 0) {
            return;
        }

        $lastMartingalePollAt = microtime(true);

        while (true) {
            if ($this->martingale !== null && (microtime(true) - $lastMartingalePollAt) >= 15.0) {
                $lastMartingalePollAt = microtime(true);
                try {
                    $this->martingale->processActiveCycles();
                } catch (Throwable $exception) {
                    $this->logger->exception('Martingale poll cycle check failed', $exception);
                }
            }

            $open = $this->positions->open();
            $open = $this->positionsForTransport($open, $liveMode, $paperMode);
            if ($open === []) {
                echo 'OPEN POLL: no open positions left.' . PHP_EOL;
                return;
            }

            $elapsed = microtime(true) - $startedAt;
            $remaining = $budgetSeconds - $elapsed;
            if ($remaining < $interval) {
                echo 'OPEN POLL: time budget reached with '
                    . count($open) . ' open position(s) still pending.' . PHP_EOL;
                return;
            }

            echo 'OPEN POLL: waiting ' . $interval . 's for mark prices ('
                . count($open) . ' open)...' . PHP_EOL;
            sleep($interval);

            $open = $this->positionsForTransport($this->positions->open(), $liveMode, $paperMode);
            if ($open === []) {
                echo 'OPEN POLL: no open positions left.' . PHP_EOL;
                return;
            }

            $tickers = $this->fetchTickers($open);
            $halted = false;
            foreach ([$live, $paper] as $profile) {
                if (!$profile->enabled) {
                    continue;
                }
                if ($this->maybeProtectLossCap($open, $tickers, $profile)
                    || $this->maybeProtectMinProfit($open, $tickers, $profile)
                ) {
                    $halted = true;
                }
            }
            if ($halted) {
                $open = $this->positionsForTransport($this->positions->open(), $liveMode, $paperMode);
                if ($open === []) {
                    return;
                }
            }

            $openUnrealizedByBook = [
                'live' => $this->openUnrealizedPercents($open, $tickers, 'live'),
                'paper' => $this->openUnrealizedPercents($open, $tickers, 'paper'),
            ];

            echo 'OPEN POLL: checking ' . count($open) . ' open at ' . AppTime::now() . PHP_EOL;

            foreach ($open as $position) {
                try {
                    $posBook = $this->positionBookKey($position);
                    $bookUnrealized = $openUnrealizedByBook[$posBook];
                    $this->logger->withBook(
                        $posBook,
                        function () use ($position, $tickers, $bookUnrealized): void {
                            $this->monitorOne($position, $tickers, $bookUnrealized, false);
                        }
                    );
                } catch (Throwable $exception) {
                    $this->logger->exception('Open position poll failed', $exception, [
                        'position_id' => $position->id,
                        'symbol' => $position->symbol,
                    ]);
                    echo $position->symbol . ' #' . $position->id . ' POLL ERROR: ' . $exception->getMessage() . PHP_EOL;
                }
            }
        }
    }

    /**
     * @param list<Position> $open
     * @param array<string, mixed> $tickers
     */
    private function maybeProtectLossCap(array $open, array $tickers, TradingProfile $profile): bool
    {
        if ($open === [] || !$this->risk->lossCapCloseEnabled($profile)) {
            return false;
        }

        $bookOpen = array_values(array_filter(
            $open,
            function (Position $position) use ($profile): bool {
                if ($this->risk->isPositionProtectedFromBookCaps($position)) {
                    return false;
                }

                return $this->positionMatchesProfile($position, $profile);
            }
        ));
        if ($bookOpen === []) {
            return false;
        }

        $openNet = [];
        foreach ($bookOpen as $position) {
            $mark = $this->markFor($position, $tickers);
            $openNet[] = $this->pnl->leveragedPercent(
                $position->side,
                $position->entryPrice,
                $mark,
                $position->leverage
            );
        }

        if (!$this->risk->shouldCloseAllOnLossCap($openNet, $profile)) {
            return false;
        }

        $cap = $profile->maxLossPercent;
        $closed = $this->risk->sumClosedLeveragedPercent($profile);
        $dayNet = $closed + array_sum($openNet);
        echo 'DAILY LOSS CAP [' . $profile->mode . ']: day net '
            . Format::number($dayNet, 2) . '% <= -'
            . Format::number($cap, 2) . '%. Closing open positions.' . PHP_EOL;

        foreach ($bookOpen as $position) {
            if (!$position->isOpen()) {
                continue;
            }
            $mark = $this->markFor($position, $tickers);
            try {
                $updated = $this->manager->syncExchangeState($position);
                if ($updated->isOpen()) {
                    $updated = $this->manager->close($updated, Position::CLOSED, $mark);
                }
                $this->echoClosed($updated);
                $this->notifyClose($updated, '↳ 🛑 DAILY LOSS CAP CLOSE');
            } catch (Throwable $exception) {
                $this->logger->exception('Daily loss cap close failed', $exception, [
                    'position_id' => $position->id,
                    'symbol' => $position->symbol,
                    'mode' => $profile->mode,
                ]);
                echo $position->symbol . ' #' . $position->id . ' LOSS CAP CLOSE ERROR: '
                    . $exception->getMessage() . PHP_EOL;
            }
        }

        $this->risk->activateLossHalt($profile);
        echo 'DAILY LOSS CAP [' . $profile->mode . ']: no new entries until ' . AppTime::resetTimeLabel() . '.' . PHP_EOL;

        return true;
    }

    /**
     * @param list<Position> $open
     * @param array<string, mixed> $tickers
     */
    private function maybeProtectMinProfit(array $open, array $tickers, TradingProfile $profile): bool
    {
        if ($open === [] || !$this->risk->minProfitProtectionEnabled($profile)) {
            return false;
        }

        $bookOpen = array_values(array_filter(
            $open,
            function (Position $position) use ($profile): bool {
                if ($this->risk->isPositionProtectedFromBookCaps($position)) {
                    return false;
                }

                return $this->positionMatchesProfile($position, $profile);
            }
        ));
        if ($bookOpen === []) {
            return false;
        }

        $openNet = [];
        $adverse = [];
        foreach ($bookOpen as $position) {
            $mark = $this->markFor($position, $tickers);
            $openNet[] = $this->pnl->leveragedPercent(
                $position->side,
                $position->entryPrice,
                $mark,
                $position->leverage
            );
            $adverse[strtoupper($position->symbol)] = $this->isMarketAdverseToPosition($position, $mark);
        }

        if (!$this->risk->shouldProtectMinProfit($bookOpen, $openNet, $adverse, $profile)) {
            return false;
        }

        $floor = $this->risk->minProfitPercent($profile);
        $closed = $this->risk->sumClosedLeveragedPercent($profile);
        $dayNet = $closed + array_sum($openNet);
        echo 'MIN PROFIT PROTECTION [' . $profile->mode . ']: day net '
            . Format::number($dayNet, 2) . '% <= floor '
            . Format::number($floor, 2) . '% with adverse losing opens. Closing opens.' . PHP_EOL;

        foreach ($bookOpen as $position) {
            if (!$position->isOpen()) {
                continue;
            }
            $mark = $this->markFor($position, $tickers);
            try {
                $updated = $this->manager->syncExchangeState($position);
                if ($updated->isOpen()) {
                    $updated = $this->manager->close($updated, Position::CLOSED, $mark);
                }
                $this->echoClosed($updated);
                $this->notifyClose($updated, '↳ 🛡️ MIN PROFIT PROTECTION CLOSE');
            } catch (Throwable $exception) {
                $this->logger->exception('Min profit protection close failed', $exception, [
                    'position_id' => $position->id,
                    'symbol' => $position->symbol,
                    'mode' => $profile->mode,
                ]);
                echo $position->symbol . ' #' . $position->id . ' MIN PROFIT CLOSE ERROR: '
                    . $exception->getMessage() . PHP_EOL;
            }
        }

        $this->risk->activateMinProfitHalt($profile);
        echo 'MIN PROFIT PROTECTION [' . $profile->mode . ']: no new entries until ' . AppTime::resetTimeLabel() . '.' . PHP_EOL;

        return true;
    }

    /**
     * @param array<string, mixed> $tickers
     */
    private function markFor(Position $position, array $tickers): float
    {
        $ticker = $tickers[$position->symbol] ?? null;
        $mark = $ticker !== null ? (float) $ticker->price : (float) $position->currentPrice;
        if ($mark <= 0.0) {
            $mark = (float) $position->entryPrice;
        }

        return $mark;
    }

    private function isMarketAdverseToPosition(Position $position, float $mark): bool
    {
        $side = strtoupper($position->side);
        $net = $this->pnl->leveragedPercent($side, $position->entryPrice, $mark, $position->leverage);
        if ($net >= 0.0) {
            return false;
        }

        try {
            $candles = $this->market->getCandles($position->symbol, '1m', 5);
            if (count($candles) >= 2) {
                $prev = $candles[count($candles) - 2];
                $last = $candles[count($candles) - 1];
                if ($prev instanceof Candle && $last instanceof Candle) {
                    if ($side === 'LONG') {
                        return $last->close < $prev->close;
                    }

                    return $last->close > $prev->close;
                }
            }
        } catch (Throwable $exception) {
            $this->logger->exception('Min profit adverse candle check failed', $exception, [
                'position_id' => $position->id,
                'symbol' => $position->symbol,
            ]);
        }

        if ($side === 'LONG') {
            return $mark < $position->entryPrice;
        }

        return $mark > $position->entryPrice;
    }

    /**
     * @param array<string, mixed> $tickers
     * @param list<float> $openUnrealized
     */
    private function monitorOne(
        Position $position,
        array $tickers,
        array $openUnrealized,
        bool $useCandles
    ): void {
        $ticker = $tickers[$position->symbol] ?? null;

        if ($ticker === null) {
            $ticker = $this->market->getTicker($position->symbol);
        }

        $marketPrice = (float) $ticker->price;
        $priorStop = (float) $position->stopLoss;
        $decision = $this->manager->marketExitHit(
            $position->side,
            $marketPrice,
            $priorStop,
            (float) $position->takeProfit
        );

        $label = $useCandles ? '' : ' POLL';
        echo sprintf(
            '%s %s #%d%s market=%s sl=%s tp=%s decision=%s',
            $position->symbol,
            $position->side,
            $position->id,
            $label,
            Format::price($marketPrice),
            Format::price($priorStop),
            Format::price((float) $position->takeProfit),
            $decision ?? 'HOLD'
        ) . PHP_EOL;

        $updated = $this->manager->syncExchangeState($position);
        if ($updated->isOpen()) {
            $updated = $this->manager->applyPrice($updated, $marketPrice, false);
        }

        if ($updated->isOpen() && abs((float) $updated->stopLoss - $priorStop) > 1e-12) {
            $this->logger->event('Profit lock moved stop loss', [
                'position_id' => $updated->id,
                'symbol' => $updated->symbol,
                'from' => $priorStop,
                'to' => (float) $updated->stopLoss,
                'mark' => $marketPrice,
            ]);
            echo sprintf(
                '%s #%d%s PROFIT LOCK SL %s -> %s (mark=%s)',
                $updated->symbol,
                $updated->id,
                $label,
                Format::price($priorStop),
                Format::price((float) $updated->stopLoss),
                Format::price($marketPrice)
            ) . PHP_EOL;
        }

        if ($updated->isOpen() && $useCandles) {
            try {
                $candles = $this->market->getCandles($position->symbol, '1m', 300);
                $updated = $this->manager->applyCandles($updated, $candles, null, false);
            } catch (Throwable $exception) {
                $this->logger->exception('Optional candle TP/SL check failed', $exception, [
                    'position_id' => $position->id,
                    'symbol' => $position->symbol,
                ]);
            }
        }

        if ($updated->isOpen()
            && !($this->martingale !== null && $this->martingale->holdsMirroredPaperPosition($updated))
            && $this->risk->shouldHarvestOpenOnProfitCap($updated, $marketPrice, $this->pnl, $openUnrealized)
        ) {
            $gross = $this->pnl->grossLeveragedPercent($updated->side, $updated->entryPrice, $marketPrice, $updated->leverage);
            $fees = $this->pnl->feePercent($updated->side, $updated->entryPrice, $marketPrice, $updated->leverage);
            echo sprintf(
                '%s #%d PROFIT CAP CLOSE%s gross=%s fees=%s',
                $updated->symbol,
                $updated->id,
                $useCandles ? '' : ' (poll)',
                Format::percent($gross),
                Format::percent($fees)
            ) . PHP_EOL;
            $updated = $this->manager->close($updated, Position::CLOSED, $marketPrice);
            $this->echoClosed($updated);
            $this->notifyClose($updated, '↳ 📤 DAILY PROFIT CAP CLOSE');

            return;
        }

        $this->echoClosed($updated);

        if (!$updated->isOpen()) {
            $this->notifyClose($updated);
        }
    }

    private function echoClosed(Position $updated): void
    {
        $leveraged = $this->pnl->leveragedPercent(
            $updated->side,
            $updated->entryPrice,
            $updated->currentPrice,
            $updated->leverage
        );

        echo sprintf(
            '%s %s #%d strategy=%s price=%s pnl=%s profit=%s status=%s closed_at=%s',
            $updated->symbol,
            $updated->side,
            $updated->id,
            $updated->strategySlug ?: 'unknown',
            Format::price($updated->currentPrice),
            Format::percent($leveraged),
            Format::money($this->pnl->money($leveraged, (float) (
                ($updated->marginUsed !== null && $updated->marginUsed > 0)
                    ? $updated->marginUsed
                    : $this->config->get('trading.position_size', 100.0)
            ))),
            $updated->status,
            $updated->closedAt ?? 'null'
        ) . PHP_EOL;
    }

    /**
     * @param list<Position> $open
     * @return array<string, mixed>
     */
    private function fetchTickers(array $open): array
    {
        $symbols = array_values(array_unique(array_map(
            static fn (Position $position): string => $position->symbol,
            $open
        )));

        return $this->fetchTickersBySymbols($symbols);
    }

    /**
     * @param list<string> $symbols
     * @return array<string, mixed>
     */
    private function fetchTickersBySymbols(array $symbols): array
    {
        if ($symbols === []) {
            return [];
        }

        try {
            return $this->market->getTickers($symbols);
        } catch (Throwable $exception) {
            $this->logger->exception('Ticker batch failed', $exception);
            echo 'TICKER BATCH FAILED: ' . $exception->getMessage() . PHP_EOL;

            return [];
        }
    }

    /**
     * @param list<Position> $open
     * @param array<string, mixed> $tickers
     * @return list<float>
     */
    private function openUnrealizedPercents(array $open, array $tickers, string|bool $book = true): array
    {
        $targetBook = is_bool($book) ? ($book ? 'live' : 'paper') : strtolower(trim($book));
        $out = [];

        foreach ($open as $position) {
            if ($this->risk->isPositionProtectedFromBookCaps($position)) {
                continue;
            }
            if ($this->positionBookKey($position) !== $targetBook) {
                continue;
            }
            $ticker = $tickers[$position->symbol] ?? null;
            $mark = $ticker !== null ? (float) $ticker->price : (float) $position->currentPrice;
            if ($mark <= 0.0) {
                $mark = (float) $position->currentPrice;
            }
            $out[] = $this->pnl->leveragedPercent(
                $position->side,
                $position->entryPrice,
                $mark > 0.0 ? $mark : $position->entryPrice,
                $position->leverage
            );
        }

        return $out;
    }

    private function notifyClose(Position $position, ?string $titleOverride = null): void
    {
        if ($position->strategySlug === 'martingale' && $this->martingale !== null) {
            $cycle = $this->martingale->onPositionClosed($position, $titleOverride);
            if ($cycle !== null) {
                $this->updates->create([
                    'position_id' => $position->id,
                    'price' => (float) $position->closePrice,
                    'price_change_percent' => (float) $position->pnlPercent,
                    'leveraged_pnl_percent' => (float) $position->leveragedPnlPercent,
                    'telegram_message_id' => $cycle->telegramMessageId(),
                ]);
                $this->logger->event('Position closed', [
                    'position_id' => $position->id,
                    'symbol' => $position->symbol,
                    'side' => $position->side,
                    'status' => $position->status,
                    'result' => $position->result,
                    'entry_price' => $position->entryPrice,
                    'close_price' => $position->closePrice,
                    'leveraged_pnl_percent' => $position->leveragedPnlPercent,
                    'strategy' => $position->strategySlug,
                    'experiment_key' => $position->experimentKey,
                    'exchange_order_id' => $position->exchangeOrderId,
                    'mode' => $this->positionBookKey($position),
                    'book' => $this->positionBookKey($position),
                ]);

                return;
            }
        }

        $text = $this->formatter->close($position, $titleOverride);
        $telegramId = null;

        try {
            if ($position->telegramMessageId) {
                $message = $this->notifications->replyToMessage($position->telegramMessageId, $text);
            } else {
                $message = $this->notifications->sendMessage($text);
            }
            $telegramId = $message->id;
        } catch (Throwable $exception) {
            $this->logger->exception('Telegram close notice failed', $exception, ['position_id' => $position->id]);
            echo $position->symbol . ' #' . $position->id . ' TELEGRAM CLOSE FAILED: ' . $exception->getMessage() . PHP_EOL;
        }

        $this->updates->create([
            'position_id' => $position->id,
            'price' => (float) $position->closePrice,
            'price_change_percent' => (float) $position->pnlPercent,
            'leveraged_pnl_percent' => (float) $position->leveragedPnlPercent,
            'telegram_message_id' => $telegramId,
        ]);
        $this->logger->event('Position closed', [
            'position_id' => $position->id,
            'symbol' => $position->symbol,
            'side' => $position->side,
            'status' => $position->status,
            'result' => $position->result,
            'entry_price' => $position->entryPrice,
            'close_price' => $position->closePrice,
            'leveraged_pnl_percent' => $position->leveragedPnlPercent,
            'strategy' => $position->strategySlug,
            'experiment_key' => $position->experimentKey,
            'exchange_order_id' => $position->exchangeOrderId,
            'mode' => $this->positionBookKey($position),
            'book' => $this->positionBookKey($position),
        ]);
    }

    private function extraSystemLogs(): bool
    {
        return (bool) $this->config->get('app.extra_system_logs', false);
    }
}