<?php

declare(strict_types=1);

namespace TradingBot\Ai;

use TradingBot\Signals\SignalEngine;
use TradingBot\Support\AppTime;
use TradingBot\Support\Logger;
use TradingBot\Trading\TradingProfile;

/**
 * Opens one position per Cursor model as soon as that model responds.
 * Does not wait for sibling models.
 */
final class CursorPositionCheckFiller
{
    public function __construct(
        private readonly CursorPositionChecker $checker,
        private readonly SignalEngine $engine,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @return int opened count
     */
    public function process(TradingProfile $profile): int
    {
        if (!$this->checker->isEnabled($profile)) {
            return 0;
        }

        $book = $profile->mode === 'live' ? 'live' : 'paper';
        $repo = $this->checker->repository();
        $fileLogger = $this->checker->fileLogger();
        $failMode = $this->checker->failMode();
        $pending = $repo->listPending($book);
        $opened = 0;
        $now = AppTime::now();

        foreach ($pending as $row) {
            $id = (int) $row['id'];
            $fingerprint = (string) $row['fingerprint'];
            $expiresAt = (string) $row['expires_at'];

            if ($expiresAt !== '' && $expiresAt <= $now) {
                $opened += $this->handleExpire($id, $fingerprint, $row, $profile, $failMode);
                continue;
            }

            $poll = $this->checker->pollCheck($row);
            $models = $poll['models'];
            $row['models'] = $models;

            $opened += $this->openReadyModels($id, $fingerprint, $row, $models, $profile);
            $models = is_array($row['models']) ? $row['models'] : $models;

            if ($this->allModelsResolved($models)) {
                $this->finalizeCheck($id, $fingerprint, $models, $repo, $fileLogger);
            } else {
                $fileLogger->write($fingerprint, 'summary.json', [
                    'check_id' => $id,
                    'fingerprint' => $fingerprint,
                    'status' => 'PENDING',
                    'models' => $models,
                    'updated_at' => AppTime::now(),
                ]);
            }
        }

        return $opened;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $models
     */
    private function openReadyModels(
        int $id,
        string $fingerprint,
        array &$row,
        array &$models,
        TradingProfile $profile
    ): int {
        $repo = $this->checker->repository();
        $fileLogger = $this->checker->fileLogger();
        $opened = 0;
        $changed = false;

        $targetSide = strtoupper((string) ($row['side'] ?? ''));
        // In Live mode: require strong majority consensus to safeguard real capital.
        // In Paper mode: execute each AI model separately so performance per model can be tracked individually.
        $isLiveBook = $profile->mode === 'live';
        $requireConsensus = $isLiveBook && (bool) $this->checker->config()->get('cursor_position_check.require_majority_consensus', true);

        if ($requireConsensus) {
            $consensus = $this->evaluateFleetConsensus($models, $targetSide);
            if (!$consensus['reached']) {
                if ($this->allModelsResolved($models)) {
                    foreach ($models as $lbl => &$st) {
                        if (is_array($st) && empty($st['opened_position_id']) && empty($st['open_skipped'])) {
                            $st['open_skipped'] = 'majority_consensus_not_reached (' . $consensus['approvals'] . ' approvals)';
                            $changed = true;
                        }
                    }
                    unset($st);
                    if ($changed) {
                        $row['models'] = $models;
                    }
                }
                return 0;
            }
        }

        foreach ($models as $label => $state) {
            $label = (string) $label;
            if (!is_array($state)) {
                continue;
            }

            if (!empty($state['opened_position_id']) || !empty($state['open_skipped'])) {
                continue;
            }

            if (!$this->modelHasUsableEstimate($state)) {
                if ($this->modelIsTerminalFailure($state)) {
                    $state['open_skipped'] = 'estimate_failed';
                    $models[$label] = $state;
                    $changed = true;
                }
                continue;
            }

            $estimate = is_array($state['estimate'] ?? null) ? $state['estimate'] : [];
            $decision = strtoupper((string) ($estimate['decision'] ?? ''));
            if ($decision === 'REJECT') {
                $state['open_skipped'] = 'rejected';
                $models[$label] = $state;
                $changed = true;
                continue;
            }
            if ($decision === 'WAIT') {
                $state['open_skipped'] = 'wait';
                $models[$label] = $state;
                $changed = true;
                continue;
            }
            if ($decision !== 'APPROVE') {
                $state['open_skipped'] = 'no_approve';
                $models[$label] = $state;
                $changed = true;
                continue;
            }

            $estSide = strtoupper((string) ($estimate['side'] ?? ''));
            if (!in_array($estSide, ['LONG', 'SHORT'], true)) {
                $state['open_skipped'] = 'invalid_side';
                $models[$label] = $state;
                $changed = true;
                continue;
            }

            $payload = $this->checker->buildOpenPayload($row, $label);
            $position = $this->engine->openFromCursorCheck($payload, $profile);

            if ($position === null) {
                $state['open_skipped'] = 'open_returned_null';
                $state['open_error'] = 'open_returned_null';
                $models[$label] = $state;
                $changed = true;
                $this->logger->event('Cursor model open skipped', [
                    'label' => 'cursor_position_check',
                    'model' => $label,
                    'fingerprint' => $fingerprint,
                    'check_id' => $id,
                    'reason' => 'open_returned_null',
                ]);
                continue;
            }

            $state['opened_position_id'] = $position->id;
            $state['opened_at'] = AppTime::now();
            $models[$label] = $state;
            $changed = true;
            $opened++;

            $this->logger->event('Cursor model position opened', [
                'label' => 'cursor_position_check',
                'model' => $label,
                'fingerprint' => $fingerprint,
                'check_id' => $id,
                'position_id' => $position->id,
                'symbol' => $row['symbol'] ?? '',
                'experiment_key' => $payload['experiment_key'] ?? '',
            ]);
        }

        if ($changed) {
            $row['models'] = $models;
            $status = $this->allModelsResolved($models) ? 'READY' : 'PENDING';
            $repo->updateModels($id, $models, $status);
            $fileLogger->write($fingerprint, 'summary.json', [
                'check_id' => $id,
                'fingerprint' => $fingerprint,
                'status' => $status,
                'models' => $models,
                'updated_at' => AppTime::now(),
            ]);
        }

        return $opened;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function handleExpire(
        int $id,
        string $fingerprint,
        array $row,
        TradingProfile $profile,
        string $failMode
    ): int {
        $repo = $this->checker->repository();
        $fileLogger = $this->checker->fileLogger();
        $models = is_array($row['models'] ?? null) ? $row['models'] : [];
        $opened = 0;

        foreach ($models as $label => $state) {
            $label = (string) $label;
            if (!is_array($state)) {
                continue;
            }
            if (!empty($state['opened_position_id']) || !empty($state['open_skipped'])) {
                continue;
            }

            if ($failMode === 'pass') {
                $payload = $this->checker->buildOpenPayload($row, $label);
                $position = $this->engine->openFromCursorCheck($payload, $profile);
                if ($position !== null) {
                    $state['opened_position_id'] = $position->id;
                    $state['opened_at'] = AppTime::now();
                    $state['open_note'] = 'pass_on_expire';
                    $models[$label] = $state;
                    $opened++;
                    $this->logger->event('Cursor model pass-on-expire opened', [
                        'label' => 'cursor_position_check',
                        'model' => $label,
                        'fingerprint' => $fingerprint,
                        'position_id' => $position->id,
                    ]);
                    continue;
                }
            }

            $state['open_skipped'] = 'expired';
            $models[$label] = $state;
        }

        $anyOpened = $this->firstOpenedPositionId($models);
        if ($anyOpened !== null) {
            $repo->updateModels($id, $models, 'OPENED');
            $repo->markOpened($id, $anyOpened);
        } else {
            $repo->updateModels($id, $models, 'EXPIRED');
            $repo->markExpired($id);
        }

        $fileLogger->write($fingerprint, 'summary.json', [
            'check_id' => $id,
            'fingerprint' => $fingerprint,
            'status' => $anyOpened !== null ? 'OPENED' : 'EXPIRED',
            'reason' => 'expired',
            'fail_mode' => $failMode,
            'models' => $models,
            'position_id' => $anyOpened,
            'updated_at' => AppTime::now(),
        ]);
        $this->logger->event('Cursor position check ' . ($anyOpened !== null ? 'opened' : 'expired'), [
            'label' => 'cursor_position_check',
            'fingerprint' => $fingerprint,
            'check_id' => $id,
            'fail_mode' => $failMode,
            'reason' => 'expired',
            'opened_count' => $opened,
        ]);

        return $opened;
    }

    /**
     * @param array<string, mixed> $models
     */
    private function finalizeCheck(
        int $id,
        string $fingerprint,
        array $models,
        CursorPositionCheckRepositoryInterface $repo,
        CursorPositionCheckLogger $fileLogger
    ): void {
        $anyOpened = $this->firstOpenedPositionId($models);
        if ($anyOpened !== null) {
            $repo->markOpened($id, $anyOpened);
            $status = 'OPENED';
        } else {
            $repo->markFailed($id, 'no_model_opened');
            $status = 'FAILED';
        }

        $fileLogger->write($fingerprint, 'summary.json', [
            'check_id' => $id,
            'fingerprint' => $fingerprint,
            'status' => $status,
            'models' => $models,
            'position_id' => $anyOpened,
            'updated_at' => AppTime::now(),
        ]);
    }

    /**
     * @param array<string, mixed> $models
     */
    private function allModelsResolved(array $models): bool
    {
        if ($models === []) {
            return true;
        }
        foreach ($models as $state) {
            if (!is_array($state)) {
                return false;
            }
            if (!empty($state['opened_position_id']) || !empty($state['open_skipped'])) {
                continue;
            }
            if ($this->modelIsTerminalFailure($state)) {
                continue;
            }
            if (!$this->modelHasUsableEstimate($state)) {
                return false;
            }
            // Has estimate but not yet opened/skipped — still in progress this cycle.
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $state
     */
    private function modelHasUsableEstimate(array $state): bool
    {
        if ($this->modelIsTerminalFailure($state)) {
            return false;
        }
        $estimate = $state['estimate'] ?? null;
        if (!is_array($estimate)) {
            return false;
        }
        if (isset($estimate['error']) && ($estimate['decision'] ?? null) === null) {
            return false;
        }
        $decision = strtoupper((string) ($estimate['decision'] ?? ''));

        return in_array($decision, ['APPROVE', 'REJECT', 'WAIT'], true);
    }

    /**
     * @param array<string, mixed> $state
     */
    private function modelIsTerminalFailure(array $state): bool
    {
        $status = strtoupper((string) ($state['status'] ?? ''));

        return in_array($status, ['CREATE_FAILED', 'MISSING_IDS'], true);
    }

    /**
     * @param array<string, mixed> $models
     */
    private function firstOpenedPositionId(array $models): ?int
    {
        foreach ($models as $state) {
            if (!is_array($state)) {
                continue;
            }
            $id = (int) ($state['opened_position_id'] ?? 0);
            if ($id > 0) {
                return $id;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $models
     * @return array{reached: bool, approvals: int, avg_confidence: float, active_models: int}
     */
    public function evaluateFleetConsensus(array $models, string $targetSide): array
    {
        $approvals = 0;
        $totalConfidence = 0.0;
        $activeModels = 0;
        $targetSide = strtoupper(trim($targetSide));

        foreach ($models as $label => $state) {
            if (!is_array($state) || !$this->modelHasUsableEstimate($state)) {
                continue;
            }
            $activeModels++;
            $estimate = is_array($state['estimate'] ?? null) ? $state['estimate'] : [];
            $decision = strtoupper((string) ($estimate['decision'] ?? ''));
            $side = strtoupper((string) ($estimate['side'] ?? ''));
            $confidence = (float) ($estimate['confidence'] ?? 0);

            if ($decision === 'APPROVE' && ($targetSide === '' || $side === $targetSide)) {
                $approvals++;
                $totalConfidence += $confidence;
            }
        }

        $avgConfidence = $approvals > 0 ? ($totalConfidence / $approvals) : 0.0;
        // Strong majority: at least 3 models approve with average confidence >= 75%
        $reached = $approvals >= 3 && ($avgConfidence >= 75.0 || $avgConfidence === 0.0);

        return [
            'reached' => $reached,
            'approvals' => $approvals,
            'avg_confidence' => round($avgConfidence, 1),
            'active_models' => $activeModels,
        ];
    }
}
