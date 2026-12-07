<?php

namespace App\Enums;

/**
 * How a component's document gets written.
 *
 * `legacy` is everything the pipeline has done until now: one prompt, one
 * model call, one QA prompt, and a full rewrite when the audit says RED. The
 * Daily Brief, Weekly Highlights and Monthly Focus stay on it.
 *
 * The other three are the long-form workflows for the six client products.
 * They differ only in how many model calls the body takes:
 *
 * - `single` — one drafting call (ES, CC, RP)
 * - `parts`  — three drafting calls over one conversation (WP, HM)
 * - `book`   — intake, blueprint, then a fresh conversation per chapter (BS)
 *
 * Every long-form workflow then audits, applies exact fixes and assembles,
 * instead of rewriting the document whole: a 165-page book cannot be rewritten
 * because one table is wrong.
 *
 * The distinction exists so the new behaviour can be added without touching
 * the three products that work today. Anything that reads `legacy` must keep
 * behaving exactly as it did.
 */
enum Workflow: string
{
    case Legacy = 'legacy';
    case Single = 'single';
    case Parts = 'parts';
    case Book = 'book';

    /**
     * Whether this component uses the staged pipeline.
     *
     * The one question almost every caller actually has. Written as "not
     * legacy" rather than a list, so a workflow added later is long-form by
     * default and cannot silently fall back to the one-shot path.
     */
    public function isLongForm(): bool
    {
        return $this !== self::Legacy;
    }

    /**
     * What a reader is told this is, in the admin UI.
     */
    public function label(): string
    {
        return match ($this) {
            self::Legacy => 'Single call, full rewrite on failure',
            self::Single => 'One drafting stage, then audit and fixes',
            self::Parts => 'Three drafting stages, then audit and fixes',
            self::Book => 'Blueprint, chapter by chapter, then audit and fixes',
        };
    }
}
