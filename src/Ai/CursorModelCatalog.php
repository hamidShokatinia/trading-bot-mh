<?php

declare(strict_types=1);

namespace TradingBot\Ai;

/**
 * Maps Cursor review models to dashboard strategy-like slugs.
 * These are not candle-scanning strategies — they are a post-signal overlay.
 */
final class CursorModelCatalog
{
    /** @var list<string> */
    public const LABELS = ['auto', 'grok', 'opus', 'gpt56-sol', 'sonnet4'];

    public const SLUG_BY_LABEL = [
        'auto' => 'cursor_auto',
        'grok' => 'cursor_grok',
        'opus' => 'cursor_opus',
        'gpt56-sol' => 'cursor_gpt56_sol',
        'sonnet4' => 'cursor_sonnet4',
    ];

    public const LABEL_BY_SLUG = [
        'cursor_auto' => 'auto',
        'cursor_grok' => 'grok',
        'cursor_opus' => 'opus',
        'cursor_gpt56_sol' => 'gpt56-sol',
        'cursor_sonnet4' => 'sonnet4',
    ];

    public const DISPLAY_NAMES = [
        'cursor_auto' => 'Cursor Auto/Default',
        'cursor_grok' => 'Cursor Grok',
        'cursor_opus' => 'Cursor Opus',
        'cursor_gpt56_sol' => 'Cursor GPT-5.6 Sol',
        'cursor_sonnet4' => 'Cursor Sonnet 4',
    ];

    public const ENV_SUFFIX_BY_LABEL = [
        'auto' => 'AUTO',
        'grok' => 'GROK',
        'opus' => 'OPUS',
        'gpt56-sol' => 'GPT56_SOL',
        'sonnet4' => 'SONNET4',
    ];

    /**
     * Sentinel ids that mean "omit model from create body" (Cursor user/team/system default).
     *
     * @var list<string>
     */
    public const AUTO_DEFAULT_IDS = ['auto', 'default', ''];

    /**
     * @return list<string>
     */
    public static function slugs(): array
    {
        return array_values(self::SLUG_BY_LABEL);
    }

    public static function isCursorSlug(string $slug): bool
    {
        return isset(self::LABEL_BY_SLUG[strtolower(trim($slug))]);
    }

    public static function labelForSlug(string $slug): ?string
    {
        $slug = strtolower(trim($slug));

        return self::LABEL_BY_SLUG[$slug] ?? null;
    }

    public static function slugForLabel(string $label): ?string
    {
        $label = strtolower(trim($label));

        return self::SLUG_BY_LABEL[$label] ?? null;
    }

    public static function displayName(string $slug): string
    {
        $slug = strtolower(trim($slug));

        return self::DISPLAY_NAMES[$slug] ?? $slug;
    }

    /**
     * True when createAgent should omit the model field (Cursor resolves default).
     */
    public static function isAutoDefaultId(string $configuredId): bool
    {
        $id = strtolower(trim($configuredId));

        return in_array($id, self::AUTO_DEFAULT_IDS, true);
    }
}
