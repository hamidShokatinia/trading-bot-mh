<?php

declare(strict_types=1);

namespace TradingBot\Risk;

use TradingBot\Indicators\ATR;
use TradingBot\Indicators\Series;
use TradingBot\Repository\PositionRepositoryInterface;
use TradingBot\Strategies\Martingale\MartingaleConfig;
use TradingBot\Support\Config;
use TradingBot\Support\DailyProfitHalt;
use TradingBot\Trading\PnLCalculator;
use TradingBot\Trading\Position;
use TradingBot\Trading\ToobitFuturesCostModel;
use TradingBot\Trading\TradingProfile;
use TradingBot\Trading\TradingProfileResolver;
use RuntimeException;

final class RiskManager
{
    private readonly TradingProfileResolver $profiles;

    public function __construct(
        private readonly Config $config,
        private readonly PositionRepositoryInterface $positions,
        private readonly PositionSizer $sizer,
        private readonly ?DailyProfitHalt $minProfitHalt = null,
        private readonly ?DailyProfitHalt $lossHalt = null,
        private readonly ?PnLCalculator $pnl = null,
        private readonly ?DailyProfitHalt $minProfitHaltPaper = null,
        private readonly ?DailyProfitHalt $lossHaltPaper = null,
    ) {
        $this->profiles = new TradingProfileResolver($config);
    }

    public function preferredMode(): string
    {
        $live = $this->liveEnabled();
        $paper = $this->paperEnabled();
        if ($live) {
            return TradingProfile::LIVE;
        }
        if ($paper) {
            return TradingProfile::PAPER;
        }

        $mode = strtolower(trim((string) $this->config->get('trading.mode', 'paper')));

        return $mode === 'live' ? TradingProfile::LIVE : TradingProfile::PAPER;
    }

    public function liveEnabled(): bool
    {
        return $this->profiles->liveEnabled();
    }

    public function paperEnabled(): bool
    {
        return $this->profiles->paperEnabled();
    }

    public function profile(string $mode): TradingProfile
    {
        return $this->profiles->profile($mode);
    }

    /**
     * @return list<TradingProfile>
     */
    public function activeProfiles(): array
    {
        return $this->profiles->activeProfiles();
    }

    public function isPaperMode(): bool
    {
        return !$this->isLiveMode();
    }

    public function isLiveMode(): bool
    {
        return $this->liveEnabled();
    }

    /** Daily profit/loss caps apply per trading book when that book is enabled. */
    public function dailyCapsEnforced(?TradingProfile $profile = null): bool
    {
        $profile ??= $this->profiles->live();

        return $profile->mode === TradingProfile::LIVE ? $this->liveEnabled() : $this->paperEnabled();
    }

    public function canOpen(
        string $symbol,
        ?string $strategySlug = null,
        ?string $experimentKey = null,
        ?TradingProfile $profile = null,
        ?string $side = null
    ): bool {
        return $this->canOpenBlockReason($symbol, $strategySlug, $experimentKey, $profile, $side) === null;
    }

    /**
     * @return array{reason: string, context: array<string, mixed>}|null
     */
    public function canOpenBlockReason(
        string $symbol,
        ?string $strategySlug = null,
        ?string $experimentKey = null,
        ?TradingProfile $profile = null,
        ?string $side = null
    ): ?array {
        $experimentKey = $experimentKey !== null && trim($experimentKey) !== '' ? trim($experimentKey) : null;
        $profile ??= $this->profileFromExperimentKey($experimentKey);
        $bookOpen = $this->openPositionsInBook($profile);
        $openSummary = array_map(
            static fn (Position $position): array => [
                'id' => $position->id,
                'symbol' => $position->symbol,
                'strategy' => $position->strategySlug,
                'experiment_key' => $position->experimentKey,
            ],
            $bookOpen
        );

        $ignoreBookDailyCaps = $strategySlug === 'martingale'
            && MartingaleConfig::forBook($this->config, $profile->mode)->ignoresBookDailyCaps();

        if (!$ignoreBookDailyCaps && $this->dailyCapsEnforced($profile)) {
            if ($this->minProfitHaltActive($profile)) {
                return [
                    'reason' => 'min_profit_halt',
                    'context' => [
                        'mode' => $profile->mode,
                        'open_count' => count($bookOpen),
                        'day_closed_pnl_pct' => $this->sumClosedLeveragedPercent($profile),
                        'open_positions' => $openSummary,
                    ],
                ];
            }

            if ($this->lossHaltActive($profile)) {
                return [
                    'reason' => 'loss_halt',
                    'context' => [
                        'mode' => $profile->mode,
                        'open_count' => count($bookOpen),
                        'day_closed_pnl_pct' => $this->sumClosedLeveragedPercent($profile),
                        'open_positions' => $openSummary,
                    ],
                ];
            }

            if ($this->profitCapReached($profile)) {
                return [
                    'reason' => 'daily_profit_cap',
                    'context' => [
                        'mode' => $profile->mode,
                        'max_profit_percent' => $profile->maxProfitPercent,
                        'day_closed_pnl_pct' => $this->sumClosedLeveragedPercent($profile),
                        'open_count' => count($bookOpen),
                        'open_positions' => $openSummary,
                    ],
                ];
            }

            if ($this->lossCapReachedWithOpen($this->storedOpenUnrealizedPercents($profile), $profile)) {
                return [
                    'reason' => 'daily_loss_cap',
                    'context' => [
                        'mode' => $profile->mode,
                        'max_loss_percent' => $profile->maxLossPercent,
                        'day_pnl_pct' => $this->dayLeveragedPercent(
                            $this->storedOpenUnrealizedPercents($profile),
                            $profile
                        ),
                        'open_count' => count($bookOpen),
                        'open_positions' => $openSummary,
                    ],
                ];
            }
        }

        $max = $profile->maxOpenPositions;
        if ($strategySlug !== null) {
            $strategyMax = $this->config->get('strategies.' . $strategySlug . '.max_open_positions');
            if ($strategyMax !== null && $strategyMax !== '' && is_numeric($strategyMax)) {
                $max = (int) $strategyMax;
            }
        }
        $onePerSymbol = $profile->onePositionPerSymbol;
        $symbolUpper = strtoupper($symbol);

        $blacklisted = (array) $this->config->get('trading.blacklisted_symbols', ['VETUSDT']);
        if (in_array($symbolUpper, array_map('strtoupper', $blacklisted), true)) {
            return [
                'reason' => 'symbol_blacklisted',
                'context' => [
                    'mode' => $profile->mode,
                    'symbol' => $symbolUpper,
                ],
            ];
        }

        if ($side !== null) {
            $sideUpper = strtoupper(trim($side));
            $maxSameSide = $profile->maxSameSidePositions ?? (int) $this->config->get('trading.max_same_side_positions', 2);
            if ($maxSameSide > 0) {
                $sameSideCount = 0;
                foreach ($bookOpen as $position) {
                    if (strtoupper(trim($position->side)) === $sideUpper) {
                        $sameSideCount++;
                    }
                }
                if ($sameSideCount >= $maxSameSide) {
                    return [
                        'reason' => 'max_same_side_positions',
                        'context' => [
                            'mode' => $profile->mode,
                            'side' => $sideUpper,
                            'max_same_side_positions' => $maxSameSide,
                            'current_same_side_count' => $sameSideCount,
                            'open_positions' => $openSummary,
                        ],
                    ];
                }
            }
        }

        $cooldownMinutes = (int) $this->config->get('trading.symbol_loss_cooldown_minutes', 15);
        if ($cooldownMinutes > 0) {
            $closed = $this->positions->closedTrades();
            $now = time();
            for ($i = count($closed) - 1; $i >= 0; $i--) {
                $pos = $closed[$i];
                if (strtoupper($pos->symbol) === $symbolUpper) {
                    if ($pos->status === Position::SL_HIT) {
                        $closedUnix = \TradingBot\Support\AppTime::toUnix($pos->closedAt);
                        if ($closedUnix > 0 && ($now - $closedUnix) < ($cooldownMinutes * 60)) {
                            return [
                                'reason' => 'symbol_loss_cooldown',
                                'context' => [
                                    'mode' => $profile->mode,
                                    'symbol' => $symbolUpper,
                                    'cooldown_minutes' => $cooldownMinutes,
                                    'last_sl_closed_at' => $pos->closedAt,
                                    'elapsed_seconds' => $now - $closedUnix,
                                ],
                            ];
                        }
                    }
                    break;
                }
            }
        }

        if ($onePerSymbol) {
            foreach ($bookOpen as $position) {
                if (strtoupper($position->symbol) === $symbolUpper) {
                    if (
                        $experimentKey !== null
                        && self::isCursorExperimentKey($experimentKey)
                        && self::isCursorExperimentKey($position->experimentKey)
                    ) {
                        continue;
                    }

                    return [
                        'reason' => 'one_position_per_symbol',
                        'context' => [
                            'mode' => $profile->mode,
                            'symbol' => $symbolUpper,
                            'blocking_strategy' => $position->strategySlug,
                            'blocking_experiment_key' => $position->experimentKey,
                            'position_id' => $position->id,
                            'open_positions' => $openSummary,
                        ],
                    ];
                }
            }
        }

        if ($strategySlug !== null) {
            if ($experimentKey !== null) {
                $openForKey = array_values(array_filter(
                    $bookOpen,
                    static fn (Position $position): bool => $position->experimentKey === $experimentKey
                ));
                if (count($openForKey) >= $max) {
                    return [
                        'reason' => 'max_open_for_experiment_key',
                        'context' => [
                            'mode' => $profile->mode,
                            'max_open_positions' => $max,
                            'open_for_key' => count($openForKey),
                            'experiment_key' => $experimentKey,
                            'open_positions' => $openSummary,
                        ],
                    ];
                }

                foreach ($openForKey as $position) {
                    if (strtoupper($position->symbol) === $symbolUpper) {
                        return [
                            'reason' => 'symbol_already_open_for_experiment_key',
                            'context' => [
                                'mode' => $profile->mode,
                                'symbol' => $symbolUpper,
                                'experiment_key' => $experimentKey,
                                'position_id' => $position->id,
                                'open_positions' => $openSummary,
                            ],
                        ];
                    }
                }
            }

            $openForStrategy = array_values(array_filter(
                $bookOpen,
                static fn (Position $position): bool => $position->strategySlug === $strategySlug
            ));
            if (count($openForStrategy) >= $max) {
                return [
                    'reason' => 'max_open_for_strategy',
                    'context' => [
                        'mode' => $profile->mode,
                        'strategy' => $strategySlug,
                        'max_open_positions' => $max,
                        'open_for_strategy' => count($openForStrategy),
                        'open_positions' => $openSummary,
                    ],
                ];
            }

            foreach ($openForStrategy as $position) {
                if (strtoupper($position->symbol) === $symbolUpper) {
                    return [
                        'reason' => 'symbol_already_open_for_strategy',
                        'context' => [
                            'mode' => $profile->mode,
                            'symbol' => $symbolUpper,
                            'strategy' => $strategySlug,
                            'position_id' => $position->id,
                            'open_positions' => $openSummary,
                        ],
                    ];
                }
            }

            if ($onePerSymbol) {
                foreach ($bookOpen as $position) {
                    if (strtoupper($position->symbol) === $symbolUpper) {
                        return [
                            'reason' => 'one_position_per_symbol',
                            'context' => [
                                'mode' => $profile->mode,
                                'symbol' => $symbolUpper,
                                'blocking_strategy' => $position->strategySlug,
                                'position_id' => $position->id,
                                'open_positions' => $openSummary,
                            ],
                        ];
                    }
                }
            }

            return null;
        }

        if (count($bookOpen) >= $max) {
            return [
                'reason' => 'max_open_positions',
                'context' => [
                    'mode' => $profile->mode,
                    'max_open_positions' => $max,
                    'open_count' => count($bookOpen),
                    'open_positions' => $openSummary,
                ],
            ];
        }

        if ($onePerSymbol) {
            foreach ($bookOpen as $position) {
                if (strtoupper($position->symbol) === $symbolUpper) {
                    return [
                        'reason' => 'one_position_per_symbol',
                        'context' => [
                            'mode' => $profile->mode,
                            'symbol' => $symbolUpper,
                            'blocking_strategy' => $position->strategySlug,
                            'position_id' => $position->id,
                            'open_positions' => $openSummary,
                        ],
                    ];
                }
            }
        }

        return null;
    }

    public static function isCursorExperimentKey(string $experimentKey): bool
    {
        return str_contains($experimentKey, ':cursor:');
    }

    private function profileFromExperimentKey(?string $experimentKey): TradingProfile
    {
        $key = strtolower(trim((string) $experimentKey));
        if (str_starts_with($key, 'sim:')) {
            return $this->profiles->paper();
        }

        if ($this->liveEnabled()) {
            return $this->profiles->live();
        }

        if ($this->paperEnabled()) {
            return $this->profiles->paper();
        }

        return $this->profiles->profile($this->preferredMode());
    }

    /**
     * @return list<Position>
     */
    public function openPositionsInBook(TradingProfile $profile): array
    {
        $out = [];
        foreach ($this->positions->open() as $position) {
            $key = strtolower(trim((string) $position->experimentKey));
            $isExchangeLive = $position->isExchangeLive();

            if ($profile->isPaper()) {
                if ($isExchangeLive) {
                    continue;
                }

                $out[] = $position;
                continue;
            }

            if ($isExchangeLive || str_starts_with($key, 'live:')) {
                $out[] = $position;
            }
        }

        return $out;
    }

    public function hasOpenPositionsInBook(?TradingProfile $profile = null): bool
    {
        $profile ??= $this->profiles->live();

        return $this->openPositionsInBook($profile) !== [];
    }

    public static function leverageFromConfidence(int $confidence, int $min = 5, int $max = 20): int
    {
        $min = max(1, $min);
        $max = max($min, $max);
        $ratio = max(0.0, min(1.0, ($confidence - 70) / 25.0));
        $lev = (int) round($min + $ratio * ($max - $min));

        return max($min, min($max, $lev));
    }

    public static function maxLeverageForSymbol(string $symbol): int
    {
        $symbol = strtoupper(trim($symbol));
        // High-beta memecoins and ultra-volatile microcaps: cap leverage to 10x
        $highBeta = [
            'VETUSDT', 'SANDUSDT', 'THETAUSDT', 'TIAUSDT', 'SEIUSDT',
            'WIFUSDT', 'ENAUSDT', 'JUPUSDT', 'IMXUSDT', 'GRTUSDT',
            'ALGOUSDT', 'MANAUSDT', 'AXSUSDT', 'FTMUSDT', 'PEPEUSDT',
            'BONKUSDT', 'WLDUSDT', 'SHIBUSDT',
        ];
        if (in_array($symbol, $highBeta, true)) {
            return 10;
        }

        // Majors can handle up to 20x
        $majors = ['BTCUSDT', 'ETHUSDT', 'SOLUSDT', 'XAUUSDT'];
        if (in_array($symbol, $majors, true)) {
            return 20;
        }

        // Midcaps default cap: 14x
        return 14;
    }

    public function plan(string $side, float $entry, array $candles, ?int $leverage = null, array $overrides = []): TradePlan
    {
        $atrPeriod = (int) ($overrides['atr_period'] ?? $this->config->get('indicators.atr_period', 14));
        $multiplier = (float) ($overrides['atr_sl_multiplier'] ?? $this->config->get('trading.atr_sl_multiplier', 1.5));
        $reward = (float) ($overrides['risk_reward'] ?? $this->config->get('trading.risk_reward', 2.0));
        $minLeverage = (int) ($overrides['min_leverage'] ?? $this->config->get('trading.min_leverage', 5));
        $maxLeverageCfg = (int) ($overrides['max_leverage'] ?? $this->config->get('trading.max_leverage', 20));

        if ($leverage === null) {
            if (isset($overrides['confidence']) && is_numeric($overrides['confidence'])) {
                $leverage = self::leverageFromConfidence((int) $overrides['confidence'], $minLeverage, $maxLeverageCfg);
            } else {
                $leverage = (int) ($overrides['default_leverage'] ?? $this->config->get('trading.default_leverage', 10));
                $leverage = max($minLeverage, min($maxLeverageCfg, $leverage));
            }
        }
        if (isset($overrides['symbol']) && is_string($overrides['symbol']) && $overrides['symbol'] !== '') {
            $coinCap = self::maxLeverageForSymbol((string) $overrides['symbol']);
            $leverage = min($leverage, $coinCap);
        }
        if ($maxLeverageCfg > 0) {
            $leverage = min($leverage, $maxLeverageCfg);
        }
        $leverage = max(1, $leverage);
        $atr = ATR::last(Series::highs($candles), Series::lows($candles), Series::closes($candles), $atrPeriod);

        if ($atr === null || $atr <= 0 || $entry <= 0) {
            throw new RuntimeException('Unable to build ATR risk plan.');
        }

        $side = strtoupper($side);
        if ($side !== 'LONG' && $side !== 'SHORT') {
            throw new RuntimeException('Invalid trade side.');
        }

        $distance = $atr * $multiplier;
        $structuralStop = isset($overrides['stop_loss']) && is_numeric($overrides['stop_loss']);

        if ($structuralStop) {
            $stopLoss = (float) $overrides['stop_loss'];
            $distance = abs($entry - $stopLoss);
            if ($distance <= 0) {
                throw new RuntimeException('Invalid structural stop loss.');
            }
            $minDistance = $this->minFeeAwareStopDistance($entry, $reward, $overrides);
            if ($distance + 1e-12 < $minDistance) {
                throw new RuntimeException('Stop distance too tight versus round-trip fees.');
            }
            if (isset($overrides['take_profit']) && is_numeric($overrides['take_profit'])) {
                $takeProfit = (float) $overrides['take_profit'];
                $reward = $distance > 0 ? abs($takeProfit - $entry) / $distance : $reward;
            } elseif ($side === 'LONG') {
                $takeProfit = $entry + ($distance * $reward);
            } else {
                $takeProfit = $entry - ($distance * $reward);
            }
        } else {
            $distance = max($distance, $this->minFeeAwareStopDistance($entry, $reward, $overrides));
            if ($side === 'LONG') {
                $stopLoss = $entry - $distance;
                $takeProfit = $entry + ($distance * $reward);
            } else {
                $stopLoss = $entry + $distance;
                $takeProfit = $entry - ($distance * $reward);
            }
        }

        if ($stopLoss <= 0 || $takeProfit <= 0) {
            throw new RuntimeException('Invalid stop loss or take profit.');
        }

        $breakEvenPrice = ToobitFuturesCostModel::standard()->breakEvenPrice($side, $entry);
        if ($breakEvenPrice > 0.0) {
            $minBuffer = max($breakEvenPrice * 0.001, 1e-12);
            if ($side === 'LONG' && $takeProfit <= $breakEvenPrice) {
                $takeProfit = $breakEvenPrice + $minBuffer;
                $reward = $distance > 0.0 ? abs($takeProfit - $entry) / $distance : $reward;
            } elseif ($side === 'SHORT' && $takeProfit >= $breakEvenPrice) {
                $takeProfit = max($breakEvenPrice * 0.5, $breakEvenPrice - $minBuffer);
                $reward = $distance > 0.0 ? abs($takeProfit - $entry) / $distance : $reward;
            }
        }

        $sizingMode = strtolower((string) ($overrides['sizing_mode'] ?? $this->config->get('trading.sizing_mode', 'fixed_margin')));
        $margin = (float) ($overrides['position_size'] ?? $this->config->get('trading.position_size', 100.0));
        $equity = (float) ($overrides['equity'] ?? $this->config->get(
            'trading.paper.virtual_equity',
            $this->config->get(
                'trading.paper.initial_balance',
                $this->config->get('trading.initial_balance', 1000.0)
            )
        ));
        $maxExposure = (float) $this->config->get('trading.max_symbol_exposure', 0.10);
        $maxAllowedMargin = $equity > 0 ? ($equity * $maxExposure) : 100.0;
        $maxAllowedMargin = min(100.0, $maxAllowedMargin);
        $margin = min($margin, $maxAllowedMargin);
        $margin = min(100.0, max(1.0, $margin));
        $quantity = $this->sizer->quantityForSize($margin, $entry, $leverage);

        if ($sizingMode === 'risk_percent') {
            $equity = (float) ($overrides['equity'] ?? $this->config->get(
                'trading.paper.virtual_equity',
                $this->config->get(
                    'trading.paper.initial_balance',
                    $this->config->get('trading.initial_balance', 1000.0)
                )
            ));
            $riskPercent = (float) ($overrides['risk_per_trade_percent'] ?? $this->config->get(
                'trading.risk_per_trade_percent',
                $this->config->get('trading.max_risk_percent', 1.0)
            ));
            $quantity = $this->sizer->quantity($equity, $riskPercent, $entry, $stopLoss);
            $notional = $quantity * $entry;
            $margin = $this->sizer->marginForNotional($notional, $leverage);
            if ($margin > 100.0) {
                $margin = 100.0;
                $quantity = $this->sizer->quantityForSize($margin, $entry, $leverage);
            }
        }

        return new TradePlan($side, $entry, $stopLoss, $takeProfit, $reward, $leverage, $distance, $atr, $quantity, $margin);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function minFeeAwareStopDistance(float $entry, float $riskReward, array $overrides = []): float
    {
        if ($entry <= 0 || $riskReward <= 0) {
            return 0.0;
        }

        $taker = ToobitFuturesCostModel::TAKER_FEE_RATE;
        $coverage = (float) ($overrides['min_fee_reward_coverage']
            ?? $this->config->get('trading.min_fee_reward_coverage', 2.0));

        if ($taker <= 0 || $coverage <= 0) {
            return 0.0;
        }

        return $entry * $coverage * 2.0 * $taker / $riskReward;
    }

    public function profitCapReached(?TradingProfile $profile = null): bool
    {
        $profile ??= $this->profiles->live();
        $cap = $profile->maxProfitPercent;
        if ($cap <= 0.0) {
            return false;
        }

        return $this->sumClosedLeveragedPercent($profile) + 1e-12 >= $cap;
    }

    public function lossCapReached(?TradingProfile $profile = null): bool
    {
        return $this->lossCapReachedWithOpen([], $profile);
    }

    public function lossCapReachedWithOpen(array $openUnrealizedPercents = [], ?TradingProfile $profile = null): bool
    {
        $profile ??= $this->profiles->live();
        $cap = $profile->maxLossPercent;
        if ($cap <= 0.0) {
            return false;
        }

        return $this->dayLeveragedPercent($openUnrealizedPercents, $profile) - 1e-12 <= -$cap;
    }

    public function lossHaltActive(?TradingProfile $profile = null): bool
    {
        $profile ??= $this->profiles->live();
        $halt = $this->lossHaltFor($profile);

        // Once loss-cap protection trips, keep blocking new entries for the trading day
        // even if closed-only PnL is no longer <= -cap after forced closes.
        return $halt?->isActive() ?? false;
    }

    public function activateLossHalt(?TradingProfile $profile = null): void
    {
        $profile ??= $this->profiles->live();
        $this->lossHaltFor($profile)?->activate();
    }

    public function lossCapCloseEnabled(?TradingProfile $profile = null): bool
    {
        $profile ??= $this->profiles->live();
        if (!$profile->lossCapCloseEnabled) {
            return false;
        }

        return $profile->maxLossPercent > 0.0;
    }

    /**
     * @param list<float> $openNetPercents
     */
    public function shouldCloseAllOnLossCap(array $openNetPercents, ?TradingProfile $profile = null): bool
    {
        $profile ??= $this->profiles->live();
        if (!$this->lossCapCloseEnabled($profile) || $this->lossHaltActive($profile)) {
            return false;
        }

        return $this->lossCapReachedWithOpen($openNetPercents, $profile);
    }

    /**
     * @return list<float>
     */
    public function storedOpenUnrealizedPercents(?TradingProfile $profile = null): array
    {
        $profile ??= $this->profiles->live();
        if ($this->pnl === null) {
            return [];
        }

        $out = [];
        foreach ($this->openPositionsInBook($profile) as $position) {
            if ($this->isPositionProtectedFromBookCaps($position)) {
                continue;
            }
            $mark = (float) $position->currentPrice;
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
     * @param list<float> $openUnrealizedPercents
     */
    public function dayLiveLeveragedPercent(array $openUnrealizedPercents = []): float
    {
        return $this->dayLeveragedPercent($openUnrealizedPercents, $this->profiles->live());
    }

    /**
     * @param list<float> $openUnrealizedPercents
     */
    public function dayLeveragedPercent(array $openUnrealizedPercents = [], ?TradingProfile $profile = null): float
    {
        $profile ??= $this->profiles->live();
        $openSum = 0.0;
        foreach ($openUnrealizedPercents as $percent) {
            $openSum += (float) $percent;
        }

        return $this->sumClosedLeveragedPercent($profile) + $openSum;
    }

    /**
     * @param list<float> $openUnrealizedPercents
     */
    public function profitCapReachedWithOpen(array $openUnrealizedPercents = [], ?TradingProfile $profile = null): bool
    {
        $profile ??= $this->profiles->live();
        $cap = $profile->maxProfitPercent;
        if ($cap <= 0.0) {
            return false;
        }

        return $this->dayLeveragedPercent($openUnrealizedPercents, $profile) + 1e-12 >= $cap;
    }

    public function minProfitPercent(?TradingProfile $profile = null): float
    {
        $profile ??= $this->profiles->live();

        return $profile->minProfitPercent;
    }

    public function minProfitProtectionEnabled(?TradingProfile $profile = null): bool
    {
        $profile ??= $this->profiles->live();
        if (!$profile->minProfitProtectionEnabled) {
            return false;
        }

        return $this->minProfitPercent($profile) > 0.0;
    }

    public function minProfitHaltActive(?TradingProfile $profile = null): bool
    {
        $profile ??= $this->profiles->live();
        $halt = $this->minProfitHaltFor($profile);
        if (!($halt?->isActive() ?? false)) {
            return false;
        }

        $floor = $this->minProfitPercent($profile);
        if ($floor <= 0.0) {
            $halt->clear();

            return false;
        }

        if ($this->sumClosedLeveragedPercent($profile) + 1e-12 >= $floor) {
            return true;
        }

        $halt->clear();

        return false;
    }

    public function activateMinProfitHalt(?TradingProfile $profile = null): void
    {
        $profile ??= $this->profiles->live();
        $this->minProfitHaltFor($profile)?->activate();
    }

    /**
     * @param list<Position> $open
     * @param list<float> $openNetPercents net leveraged % per open (fees included)
     * @param array<string, bool> $adverseBySymbol uppercase symbol => adverse move
     */
    public function shouldProtectMinProfit(
        array $open,
        array $openNetPercents,
        array $adverseBySymbol,
        ?TradingProfile $profile = null
    ): bool {
        $profile ??= $this->profiles->live();
        if (!$this->minProfitProtectionEnabled($profile) || $this->minProfitHaltActive($profile) || $open === []) {
            return false;
        }

        $floor = $this->minProfitPercent($profile);
        $closed = $this->sumClosedLeveragedPercent($profile);
        if ($closed + 1e-12 < $floor) {
            return false;
        }

        $openSum = 0.0;
        foreach ($openNetPercents as $percent) {
            $openSum += (float) $percent;
        }
        if ($closed + $openSum - 1e-12 > $floor) {
            return false;
        }

        foreach ($open as $index => $position) {
            $net = (float) ($openNetPercents[$index] ?? 0.0);
            if ($net >= 0.0) {
                continue;
            }
            if ($adverseBySymbol[strtoupper($position->symbol)] ?? false) {
                return true;
            }
        }

        return false;
    }

    public function profitCapCloseEnabled(?TradingProfile $profile = null): bool
    {
        $profile ??= $this->profiles->live();
        if (!$profile->profitCapCloseEnabled) {
            return false;
        }

        return $profile->maxProfitPercent > 0.0;
    }

    public function openCoversFeesForHarvest(
        string $side,
        float $entry,
        float $mark,
        int $leverage,
        PnLCalculator $pnl,
        ?TradingProfile $profile = null
    ): bool {
        $profile ??= $this->profiles->live();
        if ($entry <= 0.0 || $mark <= 0.0 || $leverage <= 0) {
            return false;
        }

        $ratio = $profile->profitCapCloseFeeCoverRatio;
        if ($ratio <= 0.0) {
            return false;
        }

        $gross = $pnl->grossLeveragedPercent($side, $entry, $mark, $leverage);
        $fees = $pnl->feePercent($side, $entry, $mark, $leverage);

        return $gross + 1e-12 >= $fees * $ratio;
    }

    public function isPositionProtectedFromBookCaps(Position $position): bool
    {
        if ($position->strategySlug !== 'martingale') {
            return false;
        }

        $mode = $position->isExchangeLive() ? TradingProfile::LIVE : TradingProfile::PAPER;

        return MartingaleConfig::forBook($this->config, $mode)->ignoresBookDailyCaps();
    }

    public function shouldHarvestOpenOnProfitCap(
        Position $position,
        float $mark,
        PnLCalculator $pnl,
        array $openUnrealizedPercents = [],
        ?TradingProfile $profile = null
    ): bool {
        if ($this->isPositionProtectedFromBookCaps($position)) {
            return false;
        }

        $profile ??= $position->isExchangeLive() ? $this->profiles->live() : $this->profiles->paper();
        if (!$this->profitCapCloseEnabled($profile)) {
            return false;
        }

        if (!$position->isOpen()) {
            return false;
        }

        if ($profile->isLive() && !$position->isExchangeLive()) {
            return false;
        }
        if ($profile->isPaper() && $position->isExchangeLive()) {
            return false;
        }

        if (!$this->profitCapReachedWithOpen($openUnrealizedPercents, $profile)) {
            return false;
        }

        return $this->openCoversFeesForHarvest(
            $position->side,
            $position->entryPrice,
            $mark > 0.0 ? $mark : (float) $position->currentPrice,
            $position->leverage,
            $pnl,
            $profile
        );
    }

    public function sumClosedLeveragedPercent(TradingProfile $profile): float
    {
        return $profile->mode === TradingProfile::PAPER
            ? $this->positions->sumPaperClosedLeveragedPercent()
            : $this->positions->sumLiveClosedLeveragedPercent();
    }

    /** True when any enabled book has hit daily profit/loss caps (or related day halt). */
    public function shouldMuteInfoWarningLogs(): bool
    {
        $profiles = $this->activeProfiles();
        if ($profiles === []) {
            return false;
        }

        foreach ($profiles as $profile) {
            if ($this->profitCapReached($profile)) {
                return true;
            }
            if ($this->minProfitHaltActive($profile) || $this->lossHaltActive($profile)) {
                return true;
            }
            if ($this->lossCapReachedWithOpen($this->storedOpenUnrealizedPercents($profile), $profile)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Portfolio-level validation for the shared Order Manager pipeline.
     *
     * @return array{reason: string, context: array<string, mixed>}|null
     */
    public function validateOrder(\TradingBot\Trading\Order $order, \TradingBot\Trading\Portfolio $portfolio): ?array
    {
        $maxLeverage = (int) $this->config->get('trading.max_leverage', 20);
        if ($maxLeverage > 0 && $order->leverage > $maxLeverage) {
            return [
                'reason' => 'max_leverage',
                'context' => [
                    'leverage' => $order->leverage,
                    'max_leverage' => $maxLeverage,
                ],
            ];
        }

        $maxSimultaneous = (int) $this->config->get('trading.max_simultaneous_trades', 20);
        if ($maxSimultaneous > 0 && $portfolio->openTrades >= $maxSimultaneous) {
            return [
                'reason' => 'max_simultaneous_trades',
                'context' => [
                    'open_trades' => $portfolio->openTrades,
                    'max_simultaneous_trades' => $maxSimultaneous,
                ],
            ];
        }

        $maxDailyLoss = (float) $this->config->get('trading.max_daily_loss', 0.015);
        if ($maxDailyLoss > 0.0 && $portfolio->dailyLossFraction() >= $maxDailyLoss) {
            return [
                'reason' => 'max_daily_loss',
                'context' => [
                    'daily_loss_fraction' => $portfolio->dailyLossFraction(),
                    'max_daily_loss' => $maxDailyLoss,
                    'equity' => $portfolio->equity,
                    'starting_day_equity' => $portfolio->startingDayEquity,
                ],
            ];
        }

        $maxDrawdown = (float) $this->config->get('trading.max_drawdown', 0.05);
        if ($maxDrawdown > 0.0 && $portfolio->drawdown() >= $maxDrawdown) {
            return [
                'reason' => 'max_drawdown',
                'context' => [
                    'drawdown' => $portfolio->drawdown(),
                    'max_drawdown' => $maxDrawdown,
                    'equity' => $portfolio->equity,
                    'peak_equity' => $portfolio->peakEquity,
                ],
            ];
        }

        $price = (float) ($order->requestedPrice ?? $order->price ?? 0.0);
        $notional = $price > 0.0 ? $price * $order->quantity : 0.0;
        $equity = max($portfolio->equity, 0.0001);

        if ($notional > 0.0) {
            $maxTotal = (float) $this->config->get('trading.max_total_exposure', 0.50);
            $projectedTotal = ($portfolio->totalExposure + $notional) / $equity;
            if ($maxTotal > 0.0 && $projectedTotal > $maxTotal) {
                return [
                    'reason' => 'max_total_exposure',
                    'context' => [
                        'projected_total_exposure' => $projectedTotal,
                        'max_total_exposure' => $maxTotal,
                        'order_notional' => $notional,
                        'equity' => $equity,
                    ],
                ];
            }

            $symbol = strtoupper($order->symbol);
            $maxSymbol = (float) $this->config->get('trading.max_symbol_exposure', 0.10);
            $symbolNotional = ($portfolio->symbolExposure[$symbol] ?? 0.0) + $notional;
            if ($maxSymbol > 0.0 && ($symbolNotional / $equity) > $maxSymbol) {
                return [
                    'reason' => 'max_symbol_exposure',
                    'context' => [
                        'symbol' => $symbol,
                        'projected_symbol_exposure' => $symbolNotional / $equity,
                        'max_symbol_exposure' => $maxSymbol,
                    ],
                ];
            }

            $strategy = (string) ($order->strategy ?? '');
            $maxStrategy = (float) $this->config->get('trading.max_strategy_exposure', 0.20);
            if ($strategy !== '') {
                $strategyNotional = ($portfolio->strategyExposure[$strategy] ?? 0.0) + $notional;
                if ($maxStrategy > 0.0 && ($strategyNotional / $equity) > $maxStrategy) {
                    return [
                        'reason' => 'max_strategy_exposure',
                        'context' => [
                            'strategy' => $strategy,
                            'projected_strategy_exposure' => $strategyNotional / $equity,
                            'max_strategy_exposure' => $maxStrategy,
                        ],
                    ];
                }
            }
        }

        return null;
    }

    private function minProfitHaltFor(TradingProfile $profile): ?DailyProfitHalt
    {
        return $profile->mode === TradingProfile::PAPER ? $this->minProfitHaltPaper : $this->minProfitHalt;
    }

    private function lossHaltFor(TradingProfile $profile): ?DailyProfitHalt
    {
        return $profile->mode === TradingProfile::PAPER ? $this->lossHaltPaper : $this->lossHalt;
    }
}
