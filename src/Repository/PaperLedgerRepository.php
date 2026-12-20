<?php

declare(strict_types=1);

namespace TradingBot\Repository;

use PDO;
use TradingBot\Support\AppTime;
use TradingBot\Trading\Fill;
use TradingBot\Trading\Order;
use TradingBot\Trading\Portfolio;
use TradingBot\Trading\Trade;

final class PaperLedgerRepository implements PaperLedgerRepositoryInterface
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function saveOrder(Order $order): Order
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO orders (
                client_order_id, exchange_order_id, strategy, symbol, side, type, status,
                quantity, filled_quantity, requested_price, fill_price, stop_price,
                stop_loss, take_profit, leverage, mode, reject_reason, metadata_json, created_at, updated_at
             ) VALUES (
                :client_order_id, :exchange_order_id, :strategy, :symbol, :side, :type, :status,
                :quantity, :filled_quantity, :requested_price, :fill_price, :stop_price,
                :stop_loss, :take_profit, :leverage, :mode, :reject_reason, :metadata_json, :created_at, :updated_at
             )
             ON DUPLICATE KEY UPDATE
                status = VALUES(status),
                filled_quantity = VALUES(filled_quantity),
                fill_price = VALUES(fill_price),
                reject_reason = VALUES(reject_reason),
                metadata_json = VALUES(metadata_json),
                updated_at = VALUES(updated_at)'
        );
        $stmt->execute([
            'client_order_id' => $order->id,
            'exchange_order_id' => $order->metadata['exchange_order_id'] ?? null,
            'strategy' => $order->strategy,
            'symbol' => $order->symbol,
            'side' => $order->side,
            'type' => $order->type,
            'status' => $order->status,
            'quantity' => $order->quantity,
            'filled_quantity' => $order->filledQuantity ?? 0,
            'requested_price' => $order->requestedPrice,
            'fill_price' => $order->fillPrice,
            'stop_price' => $order->stopPrice,
            'stop_loss' => $order->stopLoss,
            'take_profit' => $order->takeProfit,
            'leverage' => $order->leverage,
            'mode' => $order->mode,
            'reject_reason' => $order->rejectReason,
            'metadata_json' => json_encode($this->sanitizeMetadata($order->metadata), JSON_UNESCAPED_SLASHES),
            'created_at' => $order->createdAt ?? AppTime::now(),
            'updated_at' => $order->updatedAt ?? AppTime::now(),
        ]);

        return $order;
    }

    public function findOrder(string $clientOrderId): ?Order
    {
        $stmt = $this->pdo->prepare('SELECT * FROM orders WHERE client_order_id = :id LIMIT 1');
        $stmt->execute(['id' => $clientOrderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return $this->mapOrder($row);
    }

    public function openOrders(?string $symbol = null): array
    {
        $sql = "SELECT * FROM orders WHERE status IN ('NEW','PARTIAL')";
        $params = [];
        if ($symbol !== null) {
            $sql .= ' AND symbol = :symbol';
            $params['symbol'] = strtoupper($symbol);
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $out = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $out[] = $this->mapOrder($row);
        }

        return $out;
    }

    public function saveFill(Fill $fill, string $clientOrderId): void
    {
        $orderPk = $this->orderPk($clientOrderId);
        $stmt = $this->pdo->prepare(
            'INSERT INTO fills (
                fill_id, order_id, client_order_id, symbol, side, quantity, fill_price,
                fee, slippage, liquidity, mode, metadata_json, filled_at
             ) VALUES (
                :fill_id, :order_id, :client_order_id, :symbol, :side, :quantity, :fill_price,
                :fee, :slippage, :liquidity, :mode, :metadata_json, :filled_at
             )
             ON DUPLICATE KEY UPDATE fee = VALUES(fee)'
        );
        $stmt->execute([
            'fill_id' => $fill->id,
            'order_id' => $orderPk ?? 0,
            'client_order_id' => $clientOrderId,
            'symbol' => $fill->symbol,
            'side' => $fill->side,
            'quantity' => $fill->quantity,
            'fill_price' => $fill->fillPrice,
            'fee' => $fill->fee,
            'slippage' => $fill->slippage,
            'liquidity' => $fill->liquidity,
            'mode' => (string) ($fill->metadata['mode'] ?? 'paper'),
            'metadata_json' => json_encode($fill->metadata, JSON_UNESCAPED_SLASHES),
            'filled_at' => $fill->filledAt,
        ]);
    }

    public function saveTrade(Trade $trade): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO trades (
                trade_id, strategy, symbol, side, quantity, requested_price, fill_price,
                fees, slippage, funding, gross_pnl, net_pnl, order_id, position_id, mode,
                opened_at, closed_at, metadata_json
             ) VALUES (
                :trade_id, :strategy, :symbol, :side, :quantity, :requested_price, :fill_price,
                :fees, :slippage, :funding, :gross_pnl, :net_pnl, :order_id, :position_id, :mode,
                :opened_at, :closed_at, :metadata_json
             )
             ON DUPLICATE KEY UPDATE net_pnl = VALUES(net_pnl)'
        );
        $stmt->execute([
            'trade_id' => $trade->id,
            'strategy' => $trade->strategy,
            'symbol' => $trade->symbol,
            'side' => $trade->side,
            'quantity' => $trade->quantity,
            'requested_price' => $trade->requestedPrice,
            'fill_price' => $trade->fillPrice,
            'fees' => $trade->fees,
            'slippage' => $trade->slippage,
            'funding' => $trade->funding,
            'gross_pnl' => $trade->grossPnl,
            'net_pnl' => $trade->netPnl,
            'order_id' => $trade->orderId !== null ? $this->orderPk($trade->orderId) : null,
            'position_id' => $trade->positionId,
            'mode' => $trade->mode,
            'opened_at' => $trade->openedAt,
            'closed_at' => $trade->closedAt,
            'metadata_json' => json_encode($trade->metadata, JSON_UNESCAPED_SLASHES),
        ]);
    }

    public function saveFundingPayment(array $row): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO funding_payments (
                symbol, position_id, strategy, funding_rate, mark_price, quantity, payment, mode, settled_at
             ) VALUES (
                :symbol, :position_id, :strategy, :funding_rate, :mark_price, :quantity, :payment, :mode, :settled_at
             )'
        );
        $stmt->execute([
            'symbol' => $row['symbol'],
            'position_id' => $row['position_id'] ?? null,
            'strategy' => $row['strategy'] ?? null,
            'funding_rate' => $row['funding_rate'],
            'mark_price' => $row['mark_price'],
            'quantity' => $row['quantity'],
            'payment' => $row['payment'],
            'mode' => $row['mode'] ?? 'paper',
            'settled_at' => $row['settled_at'] ?? AppTime::now(),
        ]);
    }

    public function saveRiskEvent(string $eventType, string $reason, array $context = []): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO risk_events (event_type, reason, strategy, symbol, mode, order_id, context_json)
             VALUES (:event_type, :reason, :strategy, :symbol, :mode, :order_id, :context_json)'
        );
        $stmt->execute([
            'event_type' => $eventType,
            'reason' => $reason,
            'strategy' => $context['strategy'] ?? null,
            'symbol' => $context['symbol'] ?? null,
            'mode' => $context['mode'] ?? 'paper',
            'order_id' => $context['order_id'] ?? null,
            'context_json' => json_encode($context, JSON_UNESCAPED_SLASHES),
        ]);
    }

    public function getPortfolio(string $mode = 'paper'): Portfolio
    {
        $stmt = $this->pdo->prepare('SELECT * FROM balances WHERE mode = :mode LIMIT 1');
        $stmt->execute(['mode' => $mode]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return new Portfolio(0.0, 0.0, 0.0, 0.0, mode: $mode);
        }

        $snap = $this->pdo->prepare(
            'SELECT * FROM equity_snapshots WHERE mode = :mode ORDER BY id DESC LIMIT 1'
        );
        $snap->execute(['mode' => $mode]);
        $s = $snap->fetch(PDO::FETCH_ASSOC) ?: [];

        return new Portfolio(
            cash: (float) $row['available'],
            equity: (float) ($s['equity'] ?? $row['total']),
            peakEquity: (float) ($s['peak_equity'] ?? $row['total']),
            startingDayEquity: (float) ($s['equity'] ?? $row['total']),
            currency: (string) $row['currency'],
            unrealizedPnl: (float) ($s['unrealized_pnl'] ?? 0),
            realizedPnlToday: (float) ($s['realized_pnl_today'] ?? 0),
            totalExposure: (float) ($s['total_exposure'] ?? 0),
            openTrades: (int) ($s['open_trades'] ?? 0),
            mode: $mode,
            updatedAt: (string) ($row['updated_at'] ?? null),
        );
    }

    public function savePortfolio(Portfolio $portfolio): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO balances (mode, currency, available, total)
             VALUES (:mode, :currency, :available, :total)
             ON DUPLICATE KEY UPDATE available = VALUES(available), total = VALUES(total)'
        );
        $stmt->execute([
            'mode' => $portfolio->mode,
            'currency' => $portfolio->currency,
            'available' => $portfolio->cash,
            'total' => $portfolio->equity,
        ]);
    }

    public function saveEquitySnapshot(Portfolio $portfolio): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO equity_snapshots (
                mode, cash, equity, peak_equity, unrealized_pnl, realized_pnl_today,
                total_exposure, open_trades, drawdown, snapshot_at
             ) VALUES (
                :mode, :cash, :equity, :peak_equity, :unrealized_pnl, :realized_pnl_today,
                :total_exposure, :open_trades, :drawdown, :snapshot_at
             )'
        );
        $stmt->execute([
            'mode' => $portfolio->mode,
            'cash' => $portfolio->cash,
            'equity' => $portfolio->equity,
            'peak_equity' => $portfolio->peakEquity,
            'unrealized_pnl' => $portfolio->unrealizedPnl,
            'realized_pnl_today' => $portfolio->realizedPnlToday,
            'total_exposure' => $portfolio->totalExposure,
            'open_trades' => $portfolio->openTrades,
            'drawdown' => $portfolio->drawdown(),
            'snapshot_at' => AppTime::now(),
        ]);
    }

    public function saveMarketSnapshot(array $row): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO market_snapshots (
                symbol, timeframe, mark_price, funding_rate, bid, ask, payload_json, snapshot_at
             ) VALUES (
                :symbol, :timeframe, :mark_price, :funding_rate, :bid, :ask, :payload_json, :snapshot_at
             )'
        );
        $stmt->execute([
            'symbol' => $row['symbol'],
            'timeframe' => $row['timeframe'] ?? null,
            'mark_price' => $row['mark_price'] ?? null,
            'funding_rate' => $row['funding_rate'] ?? null,
            'bid' => $row['bid'] ?? null,
            'ask' => $row['ask'] ?? null,
            'payload_json' => json_encode($row, JSON_UNESCAPED_SLASHES),
            'snapshot_at' => $row['snapshot_at'] ?? AppTime::now(),
        ]);
    }

    public function saveStrategyConfiguration(string $slug, bool $enabled, array $config = []): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO strategy_configurations (strategy_slug, enabled, configuration_json)
             VALUES (:slug, :enabled, :config)
             ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), configuration_json = VALUES(configuration_json)'
        );
        $stmt->execute([
            'slug' => $slug,
            'enabled' => $enabled ? 1 : 0,
            'config' => json_encode($config, JSON_UNESCAPED_SLASHES),
        ]);
    }

    private function orderPk(string $clientOrderId): ?int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM orders WHERE client_order_id = :id LIMIT 1');
        $stmt->execute(['id' => $clientOrderId]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** @param array<string, mixed> $row */
    private function mapOrder(array $row): Order
    {
        $meta = [];
        if (!empty($row['metadata_json'])) {
            $decoded = json_decode((string) $row['metadata_json'], true);
            if (is_array($decoded)) {
                $meta = $decoded;
            }
        }

        return new Order(
            id: (string) $row['client_order_id'],
            symbol: (string) $row['symbol'],
            side: (string) $row['side'],
            type: (string) $row['type'],
            status: (string) $row['status'],
            quantity: (float) $row['quantity'],
            price: isset($row['requested_price']) ? (float) $row['requested_price'] : null,
            filledQuantity: (float) $row['filled_quantity'],
            metadata: $meta,
            requestedPrice: isset($row['requested_price']) ? (float) $row['requested_price'] : null,
            fillPrice: isset($row['fill_price']) ? (float) $row['fill_price'] : null,
            stopPrice: isset($row['stop_price']) ? (float) $row['stop_price'] : null,
            stopLoss: isset($row['stop_loss']) ? (float) $row['stop_loss'] : null,
            takeProfit: isset($row['take_profit']) ? (float) $row['take_profit'] : null,
            leverage: (int) $row['leverage'],
            strategy: $row['strategy'] !== null ? (string) $row['strategy'] : null,
            rejectReason: $row['reject_reason'] !== null ? (string) $row['reject_reason'] : null,
            createdAt: (string) $row['created_at'],
            updatedAt: (string) $row['updated_at'],
            mode: (string) $row['mode'],
        );
    }

    /** @param array<string, mixed> $metadata */
    private function sanitizeMetadata(array $metadata): array
    {
        $out = [];
        foreach ($metadata as $key => $value) {
            if ($value instanceof Fill) {
                $out[$key] = [
                    'id' => $value->id,
                    'quantity' => $value->quantity,
                    'fill_price' => $value->fillPrice,
                    'fee' => $value->fee,
                    'slippage' => $value->slippage,
                ];
                continue;
            }
            if (is_array($value)) {
                $out[$key] = $this->sanitizeMetadata($value);
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $out[$key] = $value;
            }
        }

        return $out;
    }
}
