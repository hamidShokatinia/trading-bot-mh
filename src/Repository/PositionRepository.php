<?php

declare(strict_types=1);

namespace TradingBot\Repository;

use PDO;
use PDOException;
use TradingBot\Support\AppTime;
use TradingBot\Trading\Position;

final class PositionRepository implements PositionRepositoryInterface
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function create(array $data): Position
    {
        $hasTpExtras = $this->hasTakeProfitExtraColumns();

        try {
            if ($hasTpExtras) {
                $stmt = $this->pdo->prepare(
                    'INSERT INTO positions (
                        symbol, side, timeframe, strategy_id, confidence, risk_reward, leverage,
                        reasons_json, telegram_message_id, candle_open_time,
                        entry_price, stop_loss, take_profit, take_profit_2, take_profit_3, current_price, status,
                        quantity, position_size, open_fee, exchange_order_id, exchange_symbol, margin_mode, experiment_key,
                        ai_reviewed, ai_decision, ai_adjusted, ai_labels_json, ai_rationale, ai_review_id,
                        created_at
                    ) VALUES (
                        :symbol, :side, :timeframe, :strategy_id, :confidence, :risk_reward, :leverage,
                        :reasons_json, :telegram_message_id, :candle_open_time,
                        :entry_price, :stop_loss, :take_profit, :take_profit_2, :take_profit_3, :current_price, :status,
                        :quantity, :position_size, :open_fee, :exchange_order_id, :exchange_symbol, :margin_mode, :experiment_key,
                        :ai_reviewed, :ai_decision, :ai_adjusted, :ai_labels_json, :ai_rationale, :ai_review_id,
                        :created_at
                    )'
                );
            } else {
                $stmt = $this->pdo->prepare(
                    'INSERT INTO positions (
                        symbol, side, timeframe, strategy_id, confidence, risk_reward, leverage,
                        reasons_json, telegram_message_id, candle_open_time,
                        entry_price, stop_loss, take_profit, current_price, status,
                        quantity, position_size, open_fee, exchange_order_id, exchange_symbol, margin_mode, experiment_key,
                        ai_reviewed, ai_decision, ai_adjusted, ai_labels_json, ai_rationale, ai_review_id,
                        created_at
                    ) VALUES (
                        :symbol, :side, :timeframe, :strategy_id, :confidence, :risk_reward, :leverage,
                        :reasons_json, :telegram_message_id, :candle_open_time,
                        :entry_price, :stop_loss, :take_profit, :current_price, :status,
                        :quantity, :position_size, :open_fee, :exchange_order_id, :exchange_symbol, :margin_mode, :experiment_key,
                        :ai_reviewed, :ai_decision, :ai_adjusted, :ai_labels_json, :ai_rationale, :ai_review_id,
                        :created_at
                    )'
                );
            }
            $params = [
                'symbol' => $data['symbol'],
                'side' => $data['side'],
                'timeframe' => $data['timeframe'],
                'strategy_id' => $data['strategy_id'],
                'confidence' => $data['confidence'],
                'risk_reward' => $data['risk_reward'],
                'leverage' => $data['leverage'],
                'reasons_json' => json_encode($data['reasons'] ?? [], JSON_UNESCAPED_UNICODE),
                'telegram_message_id' => $data['telegram_message_id'] ?? null,
                'candle_open_time' => $data['candle_open_time'],
                'entry_price' => $data['entry_price'],
                'stop_loss' => $data['stop_loss'],
                'take_profit' => $data['take_profit'],
                'current_price' => $data['current_price'],
                'status' => $data['status'] ?? Position::OPEN,
                'quantity' => $data['quantity'] ?? null,
                'position_size' => $data['position_size'] ?? $data['margin_used'] ?? null,
                'open_fee' => $data['open_fee'] ?? null,
                'exchange_order_id' => $data['exchange_order_id'] ?? null,
                'exchange_symbol' => $data['exchange_symbol'] ?? null,
                'margin_mode' => $data['margin_mode'] ?? null,
                'experiment_key' => (string) ($data['experiment_key'] ?? 'live'),
                'ai_reviewed' => !empty($data['ai_reviewed']) ? 1 : 0,
                'ai_decision' => $data['ai_decision'] ?? null,
                'ai_adjusted' => !empty($data['ai_adjusted']) ? 1 : 0,
                'ai_labels_json' => json_encode($data['ai_labels'] ?? [], JSON_UNESCAPED_UNICODE),
                'ai_rationale' => $data['ai_rationale'] ?? null,
                'ai_review_id' => $data['ai_review_id'] ?? null,
                'created_at' => (string) ($data['created_at'] ?? $data['opened_at'] ?? AppTime::now()),
            ];
            if ($hasTpExtras) {
                $params['take_profit_2'] = isset($data['take_profit_2']) && $data['take_profit_2'] !== null && (float) $data['take_profit_2'] > 0
                    ? (float) $data['take_profit_2']
                    : null;
                $params['take_profit_3'] = isset($data['take_profit_3']) && $data['take_profit_3'] !== null && (float) $data['take_profit_3'] > 0
                    ? (float) $data['take_profit_3']
                    : null;
            }
            $stmt->execute($params);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                throw new DuplicatePositionException('Duplicate position for candle.', 0, $exception);
            }

            throw $exception;
        }

        $position = $this->find((int) $this->pdo->lastInsertId());

        if (!$position instanceof Position) {
            throw new \RuntimeException('Failed to load created position.');
        }

        return $position;
    }

    private function hasTakeProfitExtraColumns(): bool
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        try {
            $stmt = $this->pdo->query("SHOW COLUMNS FROM positions LIKE 'take_profit_2'");
            $cached = $stmt !== false && $stmt->fetch(PDO::FETCH_ASSOC) !== false;
        } catch (PDOException) {
            $cached = false;
        }

        return $cached;
    }

    public function open(): array
    {
        $stmt = $this->pdo->query(
            'SELECT p.*, st.slug AS strategy_slug
             FROM positions p
             LEFT JOIN strategies st ON st.id = p.strategy_id
             WHERE p.status = \'OPEN\'
             ORDER BY p.id ASC'
        );
        $rows = $stmt === false ? [] : $stmt->fetchAll();

        return array_map([$this, 'map'], $rows ?: []);
    }

    public function countOpen(): int
    {
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM positions WHERE status = \'OPEN\'');

        return (int) ($stmt === false ? 0 : $stmt->fetchColumn());
    }

    public function countOpenByStrategy(string $strategySlug): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*)
             FROM positions p
             LEFT JOIN strategies st ON st.id = p.strategy_id
             WHERE p.status = \'OPEN\' AND st.slug = :slug'
        );
        $stmt->execute(['slug' => $strategySlug]);

        return (int) $stmt->fetchColumn();
    }

    public function countOpenByExperimentKey(string $experimentKey): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM positions WHERE status = \'OPEN\' AND experiment_key = :experiment_key'
        );
        $stmt->execute(['experiment_key' => $experimentKey]);

        return (int) $stmt->fetchColumn();
    }

    public function hasOpenSymbol(string $symbol, ?string $strategySlug = null, ?string $experimentKey = null): bool
    {
        $symbol = strtoupper($symbol);

        if ($experimentKey !== null && $experimentKey !== '') {
            $stmt = $this->pdo->prepare(
                'SELECT id FROM positions
                 WHERE symbol = :symbol AND status = \'OPEN\' AND experiment_key = :experiment_key
                 LIMIT 1'
            );
            $stmt->execute([
                'symbol' => $symbol,
                'experiment_key' => $experimentKey,
            ]);

            return $stmt->fetch() !== false;
        }

        if ($strategySlug === null) {
            $stmt = $this->pdo->prepare('SELECT id FROM positions WHERE symbol = :symbol AND status = \'OPEN\' LIMIT 1');
            $stmt->execute(['symbol' => $symbol]);

            return $stmt->fetch() !== false;
        }

        $stmt = $this->pdo->prepare(
            'SELECT p.id
             FROM positions p
             LEFT JOIN strategies st ON st.id = p.strategy_id
             WHERE p.symbol = :symbol AND p.status = \'OPEN\' AND st.slug = :slug
             LIMIT 1'
        );
        $stmt->execute([
            'symbol' => $symbol,
            'slug' => $strategySlug,
        ]);

        return $stmt->fetch() !== false;
    }

    public function existsDuplicate(
        string $symbol,
        string $timeframe,
        int $strategyId,
        int $candleOpenTime,
        string $side,
        string $experimentKey = 'live'
    ): bool {
        $stmt = $this->pdo->prepare(
            'SELECT id FROM positions
             WHERE symbol = :symbol AND timeframe = :timeframe AND strategy_id = :strategy_id
               AND candle_open_time = :candle_open_time AND side = :side
               AND experiment_key = :experiment_key
             LIMIT 1'
        );
        $stmt->execute([
            'symbol' => strtoupper($symbol),
            'timeframe' => $timeframe,
            'strategy_id' => $strategyId,
            'candle_open_time' => $candleOpenTime,
            'side' => $side,
            'experiment_key' => $experimentKey,
        ]);

        return $stmt->fetch() !== false;
    }

    public function find(int $id): ?Position
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.*, st.slug AS strategy_slug
             FROM positions p
             LEFT JOIN strategies st ON st.id = p.strategy_id
             WHERE p.id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row ? $this->map($row) : null;
    }

    public function updatePrice(int $positionId, float $price, ?float $pnlPercent, ?float $leveragedPnlPercent): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE positions
             SET current_price = :price, pnl_percent = :pnl, leveraged_pnl_percent = :leveraged
             WHERE id = :id AND status = \'OPEN\''
        );
        $stmt->execute([
            'price' => $price,
            'pnl' => $pnlPercent,
            'leveraged' => $leveragedPnlPercent,
            'id' => $positionId,
        ]);
    }

    public function setTelegramMessageId(int $positionId, int $messageId): void
    {
        $stmt = $this->pdo->prepare('UPDATE positions SET telegram_message_id = :message_id WHERE id = :id');
        $stmt->execute(['message_id' => $messageId, 'id' => $positionId]);
    }

    public function close(
        int $positionId,
        string $status,
        float $closePrice,
        float $pnlPercent,
        float $leveragedPnlPercent,
        string $result,
        string $closedAt,
        array $settlement = []
    ): Position {
        $stmt = $this->pdo->prepare(
            'UPDATE positions
             SET status = :status,
                 current_price = :current_price,
                 close_price = :close_price,
                 pnl_percent = :pnl,
                 leveraged_pnl_percent = :leveraged,
                 result = :result,
                 closed_at = :closed_at,
                 open_fee = COALESCE(:open_fee, open_fee),
                 close_fee = COALESCE(:close_fee, close_fee),
                 funding_fee = COALESCE(:funding_fee, funding_fee),
                 realized_pnl_usdt = COALESCE(:realized_pnl_usdt, realized_pnl_usdt),
                 position_pnl_usdt = COALESCE(:position_pnl_usdt, position_pnl_usdt),
                 quantity = COALESCE(:quantity, quantity),
                 position_size = COALESCE(:position_size, position_size)
             WHERE id = :id AND status = \'OPEN\''
        );
        $stmt->execute([
            'status' => $status,
            'current_price' => $closePrice,
            'close_price' => $closePrice,
            'pnl' => $pnlPercent,
            'leveraged' => $leveragedPnlPercent,
            'result' => $result,
            'closed_at' => $closedAt,
            'open_fee' => $settlement['open_fee'] ?? null,
            'close_fee' => $settlement['close_fee'] ?? null,
            'funding_fee' => $settlement['funding_fee'] ?? null,
            'realized_pnl_usdt' => $settlement['realized_pnl_usdt'] ?? null,
            'position_pnl_usdt' => $settlement['position_pnl_usdt'] ?? null,
            'quantity' => $settlement['quantity'] ?? null,
            'position_size' => $settlement['position_size'] ?? null,
            'id' => $positionId,
        ]);

        if ($stmt->rowCount() < 1) {
            throw new \RuntimeException('Position close update affected 0 rows for #' . $positionId);
        }

        $position = $this->find($positionId);

        if (!$position instanceof Position) {
            throw new \RuntimeException('Failed to load closed position.');
        }

        return $position;
    }

    public function updateStopLoss(int $positionId, float $stopLoss): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE positions SET stop_loss = :stop_loss WHERE id = :id AND status = \'OPEN\''
        );
        $stmt->execute([
            'stop_loss' => $stopLoss,
            'id' => $positionId,
        ]);
    }

    public function updateQuantity(int $positionId, float $quantity): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE positions SET quantity = :quantity WHERE id = :id AND status = \'OPEN\''
        );
        $stmt->execute([
            'quantity' => $quantity,
            'id' => $positionId,
        ]);
    }

    public function updateExchangeSync(
        int $positionId,
        float $entryPrice,
        float $quantity,
        int $leverage,
        ?float $positionSize = null
    ): void {
        $stmt = $this->pdo->prepare(
            'UPDATE positions
             SET entry_price = CASE WHEN :entry_price > 0 THEN :entry_price2 ELSE entry_price END,
                 quantity = :quantity,
                 leverage = CASE WHEN :leverage > 0 THEN :leverage2 ELSE leverage END,
                 position_size = COALESCE(:position_size, position_size)
             WHERE id = :id AND status = \'OPEN\''
        );
        $stmt->execute([
            'entry_price' => $entryPrice,
            'entry_price2' => $entryPrice,
            'quantity' => $quantity,
            'leverage' => $leverage,
            'leverage2' => $leverage,
            'position_size' => $positionSize,
            'id' => $positionId,
        ]);
    }

    public function updateAveragedEntry(
        int $positionId,
        float $entryPrice,
        float $quantity,
        float $positionSize,
        float $takeProfit,
        ?float $openFee = null
    ): void {
        $stmt = $this->pdo->prepare(
            'UPDATE positions
             SET entry_price = :entry_price,
                 quantity = :quantity,
                 position_size = :position_size,
                 take_profit = :take_profit,
                 open_fee = COALESCE(:open_fee, open_fee)
             WHERE id = :id AND status = \'OPEN\''
        );
        $stmt->execute([
            'entry_price' => $entryPrice,
            'quantity' => $quantity,
            'position_size' => $positionSize,
            'take_profit' => $takeProfit,
            'open_fee' => $openFee,
            'id' => $positionId,
        ]);
    }

    public function closedTrades(): array
    {
        $stmt = $this->pdo->query(
            'SELECT p.*, st.slug AS strategy_slug
             FROM positions p
             LEFT JOIN strategies st ON st.id = p.strategy_id
             WHERE p.status IN (\'TP_HIT\', \'SL_HIT\', \'CLOSED\', \'CLOSED_BY_USER\')
             ORDER BY p.closed_at ASC, p.id ASC'
        );
        $rows = $stmt === false ? [] : $stmt->fetchAll();

        return array_map([$this, 'map'], $rows ?: []);
    }

    public function sumLiveClosedLeveragedPercent(): float
    {
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(leveraged_pnl_percent), 0)
             FROM positions
             WHERE status IN ('TP_HIT', 'SL_HIT', 'CLOSED', 'CLOSED_BY_USER')
               AND exchange_order_id IS NOT NULL
               AND exchange_order_id <> ''
               AND experiment_key NOT LIKE 'sim:%'
               AND closed_at >= :since"
        );
        $stmt->execute(['since' => AppTime::startOfDay()]);

        return (float) $stmt->fetchColumn();
    }

    public function sumPaperClosedLeveragedPercent(): float
    {
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(leveraged_pnl_percent), 0)
             FROM positions
             WHERE status IN ('TP_HIT', 'SL_HIT', 'CLOSED', 'CLOSED_BY_USER')
               AND (
                    experiment_key LIKE 'sim:%'
                    OR exchange_order_id IS NULL
                    OR exchange_order_id = ''
               )
               AND closed_at >= :since"
        );
        $stmt->execute(['since' => AppTime::startOfDay()]);

        return (float) $stmt->fetchColumn();
    }

    private function map(array $row): Position
    {
        $reasons = [];
        if (!empty($row['reasons_json'])) {
            $decoded = json_decode((string) $row['reasons_json'], true);
            $reasons = is_array($decoded) ? $decoded : [];
        }

        return new Position(
            (int) $row['id'],
            (string) $row['symbol'],
            (string) $row['side'],
            (string) $row['timeframe'],
            (int) $row['strategy_id'],
            (int) $row['confidence'],
            (float) $row['risk_reward'],
            (int) $row['leverage'],
            $reasons,
            $row['telegram_message_id'] !== null ? (int) $row['telegram_message_id'] : null,
            (int) $row['candle_open_time'],
            (float) $row['entry_price'],
            (float) $row['stop_loss'],
            (float) $row['take_profit'],
            (float) $row['current_price'],
            (string) $row['status'],
            (string) ($row['created_at'] ?? $row['opened_at'] ?? ''),
            $row['closed_at'] !== null ? (string) $row['closed_at'] : null,
            $row['close_price'] !== null ? (float) $row['close_price'] : null,
            $row['pnl_percent'] !== null ? (float) $row['pnl_percent'] : null,
            $row['leveraged_pnl_percent'] !== null ? (float) $row['leveraged_pnl_percent'] : null,
            $row['result'] !== null ? (string) $row['result'] : null,
            null,
            isset($row['strategy_slug']) ? (string) $row['strategy_slug'] : null,
            isset($row['quantity']) && $row['quantity'] !== null ? (float) $row['quantity'] : null,
            isset($row['exchange_order_id']) && $row['exchange_order_id'] !== null ? (string) $row['exchange_order_id'] : null,
            isset($row['exchange_symbol']) && $row['exchange_symbol'] !== null ? (string) $row['exchange_symbol'] : null,
            isset($row['open_fee']) && $row['open_fee'] !== null ? (float) $row['open_fee'] : null,
            isset($row['close_fee']) && $row['close_fee'] !== null ? (float) $row['close_fee'] : null,
            isset($row['funding_fee']) && $row['funding_fee'] !== null ? (float) $row['funding_fee'] : null,
            isset($row['realized_pnl_usdt']) && $row['realized_pnl_usdt'] !== null ? (float) $row['realized_pnl_usdt'] : null,
            isset($row['position_pnl_usdt']) && $row['position_pnl_usdt'] !== null ? (float) $row['position_pnl_usdt'] : null,
            isset($row['margin_mode']) && $row['margin_mode'] !== null ? (string) $row['margin_mode'] : null,
            isset($row['experiment_key']) && $row['experiment_key'] !== null && $row['experiment_key'] !== ''
                ? (string) $row['experiment_key']
                : 'live',
            isset($row['position_size']) && $row['position_size'] !== null
                ? (float) $row['position_size']
                : (isset($row['margin_used']) && $row['margin_used'] !== null ? (float) $row['margin_used'] : null),
            null,
            null,
            [],
            !empty($row['ai_reviewed']),
            isset($row['ai_decision']) && $row['ai_decision'] !== null ? (string) $row['ai_decision'] : null,
            !empty($row['ai_adjusted']),
            self::decodeJsonList($row['ai_labels_json'] ?? null),
            isset($row['ai_rationale']) && $row['ai_rationale'] !== null ? (string) $row['ai_rationale'] : null,
            isset($row['ai_review_id']) && $row['ai_review_id'] !== null ? (int) $row['ai_review_id'] : null,
        );
    }

    /**
     * @return list<mixed>
     */
    private static function decodeJsonList(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : [];
    }
}
