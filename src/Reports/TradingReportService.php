<?php

declare(strict_types=1);

namespace TradingBot\Reports;

use TradingBot\Notifications\NotificationService;
use TradingBot\Repository\StrategyRepositoryInterface;
use TradingBot\Support\AppTime;
use TradingBot\Support\CronLock;
use TradingBot\Support\Logger;
use Throwable;

final class TradingReportService
{
    public function __construct(
        private readonly PerformanceReportRepository $repository,
        private readonly TradingReportFormatter $formatter,
        private readonly NotificationService $notifications,
        private readonly Logger $logger,
        private readonly CronLock $lock,
        private readonly ?StrategyRepositoryInterface $strategies = null,
    ) {
    }

    public function run(bool $alreadyLocked = false): void
    {
        if (!$alreadyLocked && !$this->lock->acquire('trading_report', 300)) {
            echo '[' . AppTime::now() . '] Trading report already running' . PHP_EOL;
            return;
        }

        try {
            echo '[' . AppTime::now() . '] Trading report started' . PHP_EOL;
            $this->logger->info('Trading report started');

            $overall = $this->repository->overall();
            $strategies = $this->repository->byStrategy();
            $directions = $this->repository->byStrategyDirection();
            $symbols = $this->repository->bySymbol(10, 5);
            $openPositions = $this->repository->openPositions();
            $enabledSlugs = $this->enabledSlugs();

            $chunks = $this->formatter->buildChunks(
                $overall,
                $strategies,
                $directions,
                $symbols,
                $openPositions,
                $enabledSlugs
            );

            foreach ($chunks as $index => $chunk) {
                try {
                    $message = $this->notifications->sendMessage($chunk);
                    echo 'Telegram chunk ' . ($index + 1) . '/' . count($chunks)
                        . ' sent id=' . $message->id . PHP_EOL;
                } catch (Throwable $exception) {
                    $this->logger->exception('Trading report Telegram chunk failed', $exception, [
                        'chunk' => $index + 1,
                        'chunks' => count($chunks),
                        'length' => strlen($chunk),
                    ]);
                    echo 'TELEGRAM CHUNK FAILED #' . ($index + 1) . ': ' . $exception->getMessage() . PHP_EOL;
                }
            }

            echo 'Trading report completed. positions='
                . (int) ($overall['total_positions'] ?? 0)
                . ' open=' . (int) ($overall['open_positions'] ?? 0)
                . ' chunks=' . count($chunks)
                . PHP_EOL;
            $this->logger->info('Trading report completed', [
                'total_positions' => (int) ($overall['total_positions'] ?? 0),
                'open_positions' => (int) ($overall['open_positions'] ?? 0),
                'chunks' => count($chunks),
            ]);
        } catch (Throwable $exception) {
            $this->logger->exception('Trading report failed', $exception);
            echo 'TRADING REPORT FAILED: ' . $exception->getMessage() . PHP_EOL;
        } finally {
            if (!$alreadyLocked) {
                $this->lock->release('trading_report');
            }
        }
    }

    /**
     * @return list<string>
     */
    private function enabledSlugs(): array
    {
        if ($this->strategies === null) {
            return [];
        }

        return array_values(array_map(
            static fn ($record): string => $record->slug,
            $this->strategies->enabled()
        ));
    }
}
