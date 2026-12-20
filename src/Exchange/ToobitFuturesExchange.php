<?php

declare(strict_types=1);

namespace TradingBot\Exchange;

use TradingBot\Support\Logger;
use TradingBot\Trading\Balance;
use TradingBot\Trading\ExchangeInterface;
use TradingBot\Trading\ExchangePosition;
use TradingBot\Trading\Order;
use TradingBot\Trading\OrderRequest;
use TradingBot\Trading\LiveSettlementBuilder;
use TradingBot\Trading\TradeSettlement;
use TradingBot\Trading\ToobitFuturesCostModel;
use RuntimeException;

final class ToobitFuturesExchange implements ExchangeInterface
{
    public function __construct(
        private readonly ToobitPrivateClient $client,
        private readonly Logger $logger,
        private readonly ToobitFuturesCostModel $costs = new ToobitFuturesCostModel(),
        private readonly LiveSettlementBuilder $settlements = new LiveSettlementBuilder(),
    ) {
    }

    public function getBalance(): Balance
    {
        foreach ($this->getAllBalances() as $row) {
            if ($row['asset'] !== 'USDT') {
                continue;
            }

            return new Balance('USDT', (float) $row['available'], (float) $row['total']);
        }

        return new Balance('USDT', 0.0, 0.0);
    }

    /**
     * Fetch all futures asset balances from Toobit (`GET /api/v1/futures/balance`).
     *
     * @param array<string, mixed> $query
     * @return list<array{asset: string, available: float, total: float, raw: array<string, mixed>}>
     */
    public function getAllBalances(array $query = []): array
    {
        $payload = $this->client->get('/api/v1/futures/balance', $query);
        $rows = $this->asList($payload);
        $out = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $asset = strtoupper(trim((string) ($row['asset'] ?? $row['coin'] ?? $row['coinName'] ?? '')));
            if ($asset === '') {
                continue;
            }

            $available = (float) ($row['availableBalance'] ?? $row['available'] ?? $row['availableMargin'] ?? $row['crossWalletBalance'] ?? 0);
            $total = (float) ($row['balance'] ?? $row['walletBalance'] ?? $row['marginBalance'] ?? $available);

            $out[] = [
                'asset' => $asset,
                'available' => $available,
                'total' => $total,
                'raw' => $row,
            ];
        }

        return $out;
    }

    public function setMarginType(string $symbol, string $marginType = 'ISOLATED'): void
    {
        $futuresSymbol = ToobitSymbol::toFutures($symbol);
        $marginType = strtoupper($marginType) === 'CROSS' ? 'CROSS' : 'ISOLATED';

        try {
            $this->client->post('/api/v1/futures/marginType', [
                'symbol' => $futuresSymbol,
                'marginType' => $marginType,
            ]);
            $this->logger->info('Toobit margin type set', [
                'symbol' => $futuresSymbol,
                'marginType' => $marginType,
            ]);
        } catch (\Throwable $exception) {
            $message = strtolower($exception->getMessage());
            if (str_contains($message, 'no need to change')
                || str_contains($message, 'already')
                || str_contains($message, 'not modified')) {
                return;
            }

            $this->logger->warning('Toobit margin type set failed', [
                'symbol' => $futuresSymbol,
                'marginType' => $marginType,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    public function createOrder(OrderRequest $request): Order
    {
        $symbol = ToobitSymbol::toFutures($request->symbol);
        $side = $this->mapSide($request->side, $request->metadata['action'] ?? 'OPEN');
        $clientOrderId = (string) ($request->metadata['client_order_id'] ?? ('tb' . bin2hex(random_bytes(12))));

        if (($request->metadata['set_margin_type'] ?? true) === true) {
            $this->setMarginType($request->symbol, (string) ($request->metadata['margin_type'] ?? 'ISOLATED'));
        }

        if (($request->metadata['set_leverage'] ?? true) && $request->leverage > 0) {
            $this->setLeverage($symbol, $request->leverage);
        }

        $params = [
            'symbol' => $symbol,
            'side' => $side,
            'type' => 'LIMIT',
            'priceType' => 'MARKET',
            'newClientOrderId' => $clientOrderId,
            'leverage' => (string) max(1, $request->leverage),
        ];

        $qty = (float) $request->quantity;
        $valueQty = isset($request->metadata['value_quantity']) ? (float) $request->metadata['value_quantity'] : 0.0;
        $action = strtoupper((string) ($request->metadata['action'] ?? 'OPEN'));
        $sizeBy = strtolower((string) ($request->metadata['size_by'] ?? ''));
        $preferValueQuantity = $sizeBy === 'value_quantity'
            || ($action === 'OPEN' && $valueQty > 0);

        if ($preferValueQuantity && $valueQty > 0) {
            $params['valueQuantity'] = (string) max(1, (int) ceil($valueQty - 1e-9));
        } elseif ($qty > 0) {
            $params['quantity'] = $this->formatDecimal($qty);
        } elseif ($valueQty > 0) {
            $params['valueQuantity'] = (string) max(1, (int) ceil($valueQty - 1e-9));
        } else {
            throw new RuntimeException('Toobit order requires quantity or valueQuantity.');
        }

        if (isset($request->metadata['take_profit']) && (float) $request->metadata['take_profit'] > 0) {
            $params['takeProfit'] = $this->formatDecimal((float) $request->metadata['take_profit']);
            $params['tpTriggerBy'] = 'CONTRACT_PRICE';
            $params['tpOrderType'] = 'MARKET';
        }

        if (isset($request->metadata['stop_loss']) && (float) $request->metadata['stop_loss'] > 0) {
            $params['stopLoss'] = $this->formatDecimal((float) $request->metadata['stop_loss']);
            $params['slTriggerBy'] = 'CONTRACT_PRICE';
            $params['slOrderType'] = 'MARKET';
        }

        $this->logger->info('Toobit futures order', [
            'symbol' => $symbol,
            'side' => $side,
            'client_order_id' => $clientOrderId,
            'quantity' => $params['quantity'] ?? null,
            'valueQuantity' => $params['valueQuantity'] ?? null,
        ]);

        $payload = $this->client->post('/api/v1/futures/order', $params);
        $orderId = (string) ($payload['orderId'] ?? $clientOrderId);
        $order = $this->mapOrderPayload($payload, $symbol, $side, $qty, $request->price, $clientOrderId);

        return $this->enrichFilledOrder($order, $orderId, $request->symbol, strtoupper($request->side), (string) ($request->metadata['action'] ?? 'OPEN'));
    }

    public function cancelOrder(string $orderId): void
    {
        $this->client->post('/api/v1/futures/order/cancel', [
            'orderId' => $orderId,
        ]);
    }

    public function getOrder(string $orderId): Order
    {
        $payload = $this->client->get('/api/v1/futures/order', [
            'orderId' => $orderId,
        ]);

        $symbol = (string) ($payload['symbol'] ?? '');

        return $this->mapOrderPayload($payload, $symbol, (string) ($payload['side'] ?? ''), 0.0, null, null);
    }

    public function getPosition(string $symbol, ?string $side = null): ExchangePosition
    {
        $futuresSymbol = ToobitSymbol::toFutures($symbol);
        $targetSide = $side !== null && $side !== '' ? (strtoupper(trim($side)) === 'SHORT' ? 'SHORT' : 'LONG') : null;
        $payload = $this->client->get('/api/v1/futures/positions', [
            'symbol' => $futuresSymbol,
        ]);
        $rows = $this->asList($payload);

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $mapped = $this->mapPositionRow($row, $futuresSymbol);
            if ($mapped === null) {
                continue;
            }

            if ($targetSide !== null && $mapped->side !== $targetSide) {
                continue;
            }

            return $mapped;
        }

        return new ExchangePosition(ToobitSymbol::toSpot($futuresSymbol), 'FLAT', 0.0, 0.0, 1);
    }

    /**
     * Fetch all currently open futures positions from Toobit (`GET /api/v1/futures/positions`).
     *
     * @return list<ExchangePosition>
     */
    public function getOpenPositions(): array
    {
        $payload = $this->client->get('/api/v1/futures/positions');
        $rows = $this->asList($payload);
        $out = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $mapped = $this->mapPositionRow($row);
            if ($mapped !== null) {
                $out[] = $mapped;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapPositionRow(array $row, ?string $expectedFuturesSymbol = null): ?ExchangePosition
    {
        $rowSymbol = strtoupper(trim((string) ($row['symbol'] ?? '')));
        $qty = abs((float) ($row['position'] ?? $row['positionAmt'] ?? $row['availPosition'] ?? $row['available'] ?? 0));

        if ($qty <= 0.0) {
            return null;
        }

        if ($expectedFuturesSymbol !== null && $rowSymbol !== '' && $rowSymbol !== $expectedFuturesSymbol) {
            return null;
        }

        $futuresSymbol = $rowSymbol !== '' ? $rowSymbol : ($expectedFuturesSymbol ?? '');
        if ($futuresSymbol === '') {
            return null;
        }

        $sideRaw = strtoupper((string) ($row['side'] ?? $row['positionSide'] ?? ''));
        $signedPos = (float) ($row['position'] ?? $row['positionAmt'] ?? 0);
        $side = str_contains($sideRaw, 'SHORT') || $signedPos < 0.0
            ? 'SHORT'
            : 'LONG';

        $margin = (float) ($row['isolatedMargin'] ?? $row['positionMargin'] ?? $row['margin'] ?? $row['im'] ?? 0);
        $positionValue = (float) ($row['positionValue'] ?? $row['notionalValue'] ?? $row['value'] ?? 0);
        $stopLoss = (float) ($row['stopLoss'] ?? $row['slPrice'] ?? 0);
        $takeProfit = (float) ($row['takeProfit'] ?? $row['tpPrice'] ?? 0);
        $markPrice = (float) ($row['markPrice'] ?? $row['indexPrice'] ?? 0);
        $unrealizedRaw = $row['unrealizedPnL'] ?? $row['unrealizedPnl'] ?? $row['unrealizedProfit'] ?? $row['unRealizedProfit'] ?? null;

        return new ExchangePosition(
            ToobitSymbol::toSpot($futuresSymbol),
            $side,
            $qty,
            (float) ($row['avgPrice'] ?? $row['entryPrice'] ?? 0),
            max(1, (int) ($row['leverage'] ?? 1)),
            is_numeric($unrealizedRaw) ? (float) $unrealizedRaw : null,
            [
                'exchange_symbol' => $futuresSymbol,
                'margin_type' => (string) ($row['marginType'] ?? ''),
                'margin' => $margin > 0.0 ? $margin : null,
                'position_value' => $positionValue > 0.0 ? $positionValue : null,
                'mark_price' => $markPrice > 0.0 ? $markPrice : null,
                'stop_loss' => $stopLoss > 0.0 ? $stopLoss : null,
                'take_profit' => $takeProfit > 0.0 ? $takeProfit : null,
                'realized_pnl' => isset($row['realizedPnL']) ? (float) $row['realizedPnL'] : null,
                'raw' => $row,
            ]
        );
    }

    public function setTradingStop(
        string $symbol,
        string $side,
        float $takeProfit,
        float $stopLoss,
        ?float $quantity = null,
        ?float $markPrice = null,
        ?float $tickSize = null,
    ): bool {
        $side = strtoupper($side) === 'SHORT' ? 'SHORT' : 'LONG';
        $tick = $tickSize !== null && $tickSize > 0.0 ? $tickSize : null;
        $stopLoss = ToobitTradingStop::roundPrice($stopLoss, $tick);
        $takeProfit = ToobitTradingStop::roundPrice($takeProfit, $tick);

        if ($markPrice !== null && $markPrice > 0.0
            && !ToobitTradingStop::isValid($side, $stopLoss, $takeProfit, $markPrice)
        ) {
            return false;
        }

        $params = [
            'symbol' => ToobitSymbol::toFutures($symbol),
            'side' => $side,
            'tpTriggerBy' => 'CONTRACT_PRICE',
            'slTriggerBy' => 'CONTRACT_PRICE',
            'stopType' => 'FIXED_STOP',
        ];

        if ($takeProfit > 0.0) {
            $params['takeProfit'] = $this->formatDecimal($takeProfit);
        }
        if ($stopLoss > 0.0) {
            $params['stopLoss'] = $this->formatDecimal($stopLoss);
        }
        if (!isset($params['takeProfit']) && !isset($params['stopLoss'])) {
            return false;
        }

        if ($quantity !== null && $quantity > 0) {
            $size = $this->formatDecimal($quantity);
            if (isset($params['takeProfit'])) {
                $params['tpSize'] = $size;
            }
            if (isset($params['stopLoss'])) {
                $params['slSize'] = $size;
            }
        }

        $this->client->post('/api/v1/futures/position/trading-stop', $params);

        return true;
    }

    public function settleClosedPosition(
        string $symbol,
        string $side,
        int $openedAtUnix,
        ?float $fallbackExit = null,
        ?float $fallbackQty = null,
        float $margin = 100.0,
        int $leverage = 10,
        ?float $entryPrice = null
    ): ?TradeSettlement {
        $futuresSymbol = ToobitSymbol::toFutures($symbol);
        $side = strtoupper($side) === 'SHORT' ? 'SHORT' : 'LONG';
        $startMs = max(0, ($openedAtUnix - 120) * 1000);
        $endMs = (time() + 120) * 1000;

        // 1. Query historyPositions with only supported parameters (symbol and side).
        // Sending unsupported parameters (startTime, endTime, limit) causes Toobit API to fail with HTTP 400.
        $payload = [];
        try {
            $payload = $this->client->get('/api/v1/futures/historyPositions', [
                'symbol' => $futuresSymbol,
                'side' => $side,
            ]);
        } catch (\Throwable $exception) {
            $this->logger->warning('Toobit historyPositions with side failed, trying symbol only', [
                'symbol' => $futuresSymbol,
                'error' => $exception->getMessage(),
            ]);
            try {
                $payload = $this->client->get('/api/v1/futures/historyPositions', [
                    'symbol' => $futuresSymbol,
                ]);
            } catch (\Throwable $ex2) {
                $this->logger->warning('Toobit historyPositions failed', [
                    'symbol' => $futuresSymbol,
                    'error' => $ex2->getMessage(),
                ]);
                $payload = [];
            }
        }

        $best = null;
        $bestScore = -1;

        foreach ($this->asList($payload) as $row) {
            if (!is_array($row)) {
                continue;
            }

            $rowSide = strtoupper((string) ($row['side'] ?? $row['positionSide'] ?? ''));
            if ($rowSide === 'BUY') {
                $rowSide = 'LONG';
            } elseif ($rowSide === 'SELL') {
                $rowSide = 'SHORT';
            }
            if ($rowSide !== '' && $rowSide !== $side) {
                continue;
            }

            $openTime = (int) ($row['openTime'] ?? $row['createdTime'] ?? 0);
            $closeTime = (int) ($row['closeTime'] ?? $row['updatedTime'] ?? 0);
            $score = 0;
            if ($openTime > 0) {
                $delta = abs($openTime - ($openedAtUnix * 1000));
                $score = max(0, 1_000_000 - $delta);
            }
            if ($closeTime > 0) {
                $score += 10;
            }
            $openPx = (float) ($row['openAvgPrice'] ?? $row['avgOpenPrice'] ?? 0);
            if ($entryPrice !== null && $entryPrice > 0 && $openPx > 0) {
                $rel = abs($openPx - $entryPrice) / $entryPrice;
                if ($rel > 0.02) {
                    $score -= 500_000;
                } else {
                    $score += (int) ((1.0 - $rel) * 200_000);
                }
            }
            $closeValue = (float) ($row['closeValue'] ?? $row['closeNotional'] ?? 0);
            $expectedNotional = $margin * max(1, $leverage);
            if ($closeValue > 0 && $expectedNotional > 0) {
                $ratio = $closeValue / $expectedNotional;
                if ($ratio > 0.3 && $ratio < 3.0) {
                    $score += 100_000;
                }
            }

            if ($score >= $bestScore) {
                $bestScore = $score;
                $best = $row;
            }
        }

        if (is_array($best)) {
            $fundingFee = $this->sumFundingFee(
                $futuresSymbol,
                (int) ($best['openTime'] ?? $best['createdTime'] ?? $startMs),
                (int) ($best['closeTime'] ?? $best['updatedTime'] ?? $endMs)
            );

            return $this->settlements->fromHistoryRow(
                $best,
                $side,
                $fallbackExit,
                $fallbackQty,
                $margin,
                $leverage,
                $entryPrice,
                $fundingFee
            );
        }

        // 2. Fallback to userTrades: retrieves actual execution fill prices and realized PnL
        $tradeSettlement = $this->settleFromUserTrades(
            $futuresSymbol,
            $side,
            $startMs,
            $endMs,
            $margin,
            $leverage,
            $entryPrice
        );

        if ($tradeSettlement !== null) {
            return $tradeSettlement;
        }

        // 3. Fallback to estimation when fallbackExit is provided
        if ($fallbackExit === null || $fallbackExit <= 0) {
            return null;
        }

        $entry = ($entryPrice !== null && $entryPrice > 0) ? $entryPrice : 0.0;
        $qty = (float) ($fallbackQty ?? 0);
        return $this->estimateSettlement($side, $entry, $fallbackExit, $qty, $leverage, $margin, 0.0);
    }

    private function settleFromUserTrades(
        string $futuresSymbol,
        string $side,
        int $startMs,
        int $endMs,
        float $margin,
        int $leverage,
        ?float $entryPrice
    ): ?TradeSettlement {
        try {
            $payload = $this->client->get('/api/v1/futures/userTrades', [
                'symbol' => $futuresSymbol,
                'startTime' => (string) $startMs,
                'endTime' => (string) $endMs,
                'limit' => '50',
            ]);
            $trades = $this->asList($payload);
        } catch (\Throwable $exception) {
            $this->logger->warning('Toobit userTrades fallback failed', [
                'symbol' => $futuresSymbol,
                'error' => $exception->getMessage(),
            ]);
            return null;
        }

        if ($trades === []) {
            return null;
        }

        // Closing trade side is opposite of position side:
        // SHORT position closes via BUY. LONG position closes via SELL.
        $closingSide = $side === 'SHORT' ? 'BUY' : 'SELL';
        $matching = [];
        foreach ($trades as $trade) {
            if (!is_array($trade)) {
                continue;
            }
            $tradeSide = strtoupper((string) ($trade['side'] ?? ''));
            $isBuyer = !empty($trade['buyer']) || !empty($trade['isBuyer']);
            if ($closingSide === 'BUY' && ($tradeSide === 'BUY' || ($tradeSide === '' && $isBuyer))) {
                $matching[] = $trade;
            } elseif ($closingSide === 'SELL' && ($tradeSide === 'SELL' || ($tradeSide === '' && !$isBuyer))) {
                $matching[] = $trade;
            }
        }

        if ($matching === []) {
            return null;
        }

        $totalQty = 0.0;
        $totalNotional = 0.0;
        $totalRealizedPnl = 0.0;
        $totalFee = 0.0;
        $hasRealizedPnl = false;

        foreach ($matching as $trade) {
            $price = (float) ($trade['price'] ?? 0);
            $qty = (float) ($trade['qty'] ?? $trade['quantity'] ?? 0);
            $fee = (float) ($trade['commission'] ?? $trade['fee'] ?? 0);
            if ($price > 0 && $qty > 0) {
                $totalQty += $qty;
                $totalNotional += ($price * $qty);
            }
            $totalFee += abs($fee);
            if (isset($trade['realizedPnl']) && is_numeric($trade['realizedPnl'])) {
                $totalRealizedPnl += (float) $trade['realizedPnl'];
                $hasRealizedPnl = true;
            }
        }

        $avgClosePrice = $totalQty > 0 ? ($totalNotional / $totalQty) : 0.0;
        if ($avgClosePrice <= 0.0) {
            return null;
        }

        $entry = ($entryPrice !== null && $entryPrice > 0) ? $entryPrice : 0.0;
        $expectedNotional = max(1.0, $margin * max(1, $leverage));
        $coinQty = $entry > 0 ? ($expectedNotional / $entry) : $totalQty;
        if ($totalQty > 0 && $entry > 0) {
            $ratio = ($totalQty * $entry) / $expectedNotional;
            if ($ratio > 0.4 && $ratio < 2.5) {
                $coinQty = $totalQty;
            } else {
                foreach ([0.001, 0.01, 0.1, 0.0001, 10.0, 100.0] as $mult) {
                    $scaledRatio = ($totalQty * $mult * $entry) / $expectedNotional;
                    if ($scaledRatio > 0.4 && $scaledRatio < 2.5) {
                        $coinQty = $totalQty * $mult;
                        break;
                    }
                }
            }
        }

        $openFee = $this->costs->openFeeUsdt($expectedNotional);
        $closeFee = $totalFee > 0 ? -$totalFee : $this->costs->closeFeeUsdt($avgClosePrice * $coinQty);
        $fundingFee = $this->sumFundingFee($futuresSymbol, $startMs, $endMs);

        if ($hasRealizedPnl && abs($totalRealizedPnl) > 1e-8) {
            $positionPnl = $totalRealizedPnl + ($fundingFee > 0 ? -$fundingFee : $fundingFee);
            $grossPnl = $totalRealizedPnl + abs($closeFee);
        } else {
            $grossPnl = $entry > 0 ? $this->costs->realizedPnlUsdt($side, $entry, $avgClosePrice, $coinQty) : 0.0;
            $positionPnl = $this->costs->positionPnlUsdt($grossPnl, $openFee, $closeFee, $fundingFee);
        }

        return new TradeSettlement(
            closePrice: $avgClosePrice,
            realizedPnlUsdt: $grossPnl,
            openFee: $openFee,
            closeFee: $closeFee,
            fundingFee: $fundingFee > 0 ? -$fundingFee : $fundingFee,
            positionPnlUsdt: $positionPnl,
            quantity: $coinQty,
            raw: ['userTrades' => $matching]
        );
    }

    private function estimateSettlement(
        string $side,
        float $entry,
        float $exit,
        float $quantity,
        int $leverage,
        float $margin,
        float $fundingFee
    ): TradeSettlement {
        $expectedNotional = max(1.0, $margin * max(1, $leverage));
        if ($entry > 0) {
            $ratio = ($quantity * $entry) / $expectedNotional;
            if ($quantity <= 0 || $ratio < 0.4 || $ratio > 2.5) {
                $quantity = $expectedNotional / $entry;
            }
        }

        $openNotional = abs($entry * $quantity);
        $closeNotional = abs($exit * $quantity);
        $realized = $entry > 0
            ? $this->costs->realizedPnlUsdt($side, $entry, $exit, $quantity)
            : 0.0;
        $openFee = $this->costs->openFeeUsdt($openNotional > 0 ? $openNotional : $expectedNotional);
        $closeFee = $this->costs->closeFeeUsdt($closeNotional > 0 ? $closeNotional : $expectedNotional);
        $positionPnl = $this->costs->positionPnlUsdt($realized, $openFee, $closeFee, $fundingFee);

        return new TradeSettlement($exit, $realized, $openFee, $closeFee, $fundingFee, $positionPnl, $quantity);
    }

    private function sumFundingFee(string $futuresSymbol, int $startMs, int $endMs): float
    {
        if ($startMs <= 0 || $endMs <= 0 || $endMs < $startMs) {
            return 0.0;
        }

        try {
            $payload = $this->client->get('/api/v1/futures/balanceFlow', [
                'symbol' => $futuresSymbol,
                'startTime' => (string) $startMs,
                'endTime' => (string) $endMs,
                'limit' => '200',
            ]);
        } catch (\Throwable) {
            return 0.0;
        }

        $total = 0.0;
        foreach ($this->asList($payload) as $row) {
            if (!is_array($row)) {
                continue;
            }

            $flow = strtoupper((string) ($row['flowType'] ?? $row['flowName'] ?? ''));
            if (!str_contains($flow, 'FUNDING')) {
                continue;
            }

            $total += (float) ($row['change'] ?? 0);
        }

        return $total;
    }

    private function enrichFilledOrder(Order $order, string $orderId, string $spotSymbol, string $side, string $action): Order
    {
        $filledQty = (float) ($order->filledQuantity ?? 0);
        $price = (float) ($order->price ?? 0);

        for ($i = 0; $i < 4; $i++) {
            if ($filledQty > 0 && $price > 0) {
                break;
            }

            usleep(250000);

            try {
                $fresh = $this->getOrder($orderId);
                $filledQty = max($filledQty, (float) ($fresh->filledQuantity ?? 0), (float) $fresh->quantity);
                if ($fresh->price !== null && $fresh->price > 0) {
                    $price = (float) $fresh->price;
                }
                $order = $fresh;
            } catch (\Throwable) {
            }
        }

        if (($filledQty <= 0 || $price <= 0) && strtoupper($action) !== 'CLOSE') {
            try {
                $position = $this->getPosition($spotSymbol);
                if ($position->quantity > 0 && ($position->side === $side || $position->side === 'FLAT' || $side === '')) {
                    $filledQty = max($filledQty, $position->quantity);
                    if ($position->entryPrice > 0) {
                        $price = $position->entryPrice;
                    }
                }
            } catch (\Throwable) {
            }
        }

        return new Order(
            $order->id,
            $order->symbol,
            $order->side,
            $order->type,
            $order->status,
            $filledQty > 0 ? $filledQty : $order->quantity,
            $price > 0 ? $price : $order->price,
            $filledQty > 0 ? $filledQty : $order->filledQuantity,
            array_merge($order->metadata, [
                'resolved_quantity' => $filledQty,
                'resolved_price' => $price,
            ])
        );
    }

    private function mapOrderPayload(
        array $payload,
        string $symbol,
        string $side,
        float $fallbackQty,
        ?float $fallbackPrice,
        ?string $clientOrderId
    ): Order {
        $executed = (float) ($payload['executedQty'] ?? $payload['executeQty'] ?? 0);
        $orig = (float) ($payload['origQty'] ?? 0);
        $avg = isset($payload['avgPrice']) && is_numeric($payload['avgPrice']) ? (float) $payload['avgPrice'] : null;

        return new Order(
            (string) ($payload['orderId'] ?? $clientOrderId ?? ''),
            ToobitSymbol::toSpot($symbol !== '' ? $symbol : (string) ($payload['symbol'] ?? '')),
            (string) ($payload['side'] ?? $side),
            (string) ($payload['type'] ?? 'LIMIT'),
            (string) ($payload['status'] ?? 'NEW'),
            $orig > 0 ? $orig : $fallbackQty,
            $avg !== null && $avg > 0 ? $avg : $fallbackPrice,
            $executed > 0 ? $executed : null,
            [
                'exchange_symbol' => $symbol !== '' ? $symbol : (string) ($payload['symbol'] ?? ''),
                'client_order_id' => $clientOrderId,
                'raw' => $payload,
            ]
        );
    }

    private function setLeverage(string $futuresSymbol, int $leverage): void
    {
        try {
            $this->client->post('/api/v1/futures/leverage', [
                'symbol' => $futuresSymbol,
                'leverage' => (string) $leverage,
            ]);
        } catch (\Throwable $exception) {
            $this->logger->warning('Toobit leverage set failed', [
                'symbol' => $futuresSymbol,
                'leverage' => $leverage,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function mapSide(string $side, string $action): string
    {
        $side = strtoupper(trim($side));
        $action = strtoupper(trim($action));
        $isClose = $action === 'CLOSE';

        if ($side === 'BUY' || $side === 'LONG' || $side === 'BUY_OPEN') {
            return $isClose ? 'SELL_CLOSE' : 'BUY_OPEN';
        }

        if ($side === 'SELL' || $side === 'SHORT' || $side === 'SELL_OPEN') {
            return $isClose ? 'BUY_CLOSE' : 'SELL_OPEN';
        }

        if (in_array($side, ['BUY_OPEN', 'SELL_OPEN', 'BUY_CLOSE', 'SELL_CLOSE'], true)) {
            return $side;
        }

        throw new RuntimeException('Unsupported Toobit order side: ' . $side);
    }

    private function asList(array $payload): array
    {
        foreach (['data', 'result', 'positions', 'list'] as $key) {
            if (isset($payload[$key]) && is_array($payload[$key])) {
                $payload = $payload[$key];
                break;
            }
        }

        if ($payload === []) {
            return [];
        }

        return array_is_list($payload) ? $payload : [$payload];
    }

    private function formatDecimal(float $value, int $maxDecimals = 8): string
    {
        $formatted = number_format($value, $maxDecimals, '.', '');

        if (str_contains($formatted, '.')) {
            $formatted = rtrim(rtrim($formatted, '0'), '.');
        }

        return $formatted === '' || $formatted === '-0' ? '0' : $formatted;
    }
}
