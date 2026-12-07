<?php

namespace App\Services\Llm\LongForm;

use App\Services\Llm\LongForm\DTOs\LongFormUsage;

/**
 * What a stage cost, in dollars.
 *
 * Four token bands and a per-search charge, because that is how the bill is
 * actually computed. The naive version — input plus output at one rate each —
 * overstates a book's chapters several-fold, since most of their input is a
 * cached prefix charged at a twentieth of the input rate, and understates any
 * stage that searches heavily, because searches are not tokens at all.
 *
 * The prices live in config and are list prices. They change, and a stale
 * number here does not break anything loudly — it quietly misreports every
 * spend guard that depends on it. Confirm them before trusting a total.
 */
class CostCalculator
{
    private const PER_MILLION = 1_000_000;

    private const PER_THOUSAND = 1_000;

    public function forUsage(LongFormUsage $usage): float
    {
        $prices = config('llm.longform.pricing');

        return
            $usage->inputTokens / self::PER_MILLION * (float) $prices['input_per_mtok']
            + $usage->outputTokens / self::PER_MILLION * (float) $prices['output_per_mtok']
            + $usage->cacheReadTokens / self::PER_MILLION * (float) $prices['cache_read_per_mtok']
            + $usage->cacheWriteTokens / self::PER_MILLION * (float) $prices['cache_write_per_mtok']
            + $usage->searches / self::PER_THOUSAND * (float) $prices['search_per_thousand'];
    }
}
