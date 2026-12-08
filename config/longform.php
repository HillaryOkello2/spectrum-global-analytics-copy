<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Spend ceilings
    |--------------------------------------------------------------------------
    |
    | Long-form documents are bought by the token, and the quantities are not
    | small: one book measured at roughly $43 across about forty model calls,
    | with web search charged on top. A runaway loop, a model that keeps asking
    | to CONTINUE, or a hundred topics filed at once can spend real money
    | before anyone looks at a dashboard.
    |
    | Two independent guards, because they fail differently. The per-task limit
    | stops one document that has gone wrong. The daily cap stops the fleet:
    | however many tasks are running, automatic starts pause once the day's
    | spend is reached and resume the next day.
    |
    | Only the book figure rests on a measurement. The rest are scaled from the
    | word counts and should be revisited after the pilot.
    |
    */

    'cost_limits_usd' => [
        'BS' => (float) env('LONGFORM_LIMIT_BS', 60),
        'WP' => (float) env('LONGFORM_LIMIT_WP', 20),
        'HM' => (float) env('LONGFORM_LIMIT_HM', 20),
        'RP' => (float) env('LONGFORM_LIMIT_RP', 12),
        'ES' => (float) env('LONGFORM_LIMIT_ES', 8),
        'CC' => (float) env('LONGFORM_LIMIT_CC', 8),
    ],

    /*
    | What any component without its own entry gets. Deliberately low: a
    | component that nobody costed should stop early and loudly rather than
    | spend a book's budget unnoticed.
    */
    'default_cost_limit_usd' => (float) env('LONGFORM_LIMIT_DEFAULT', 8),

    /*
    | The fleet cap. Roughly one book a day at the measured price. Reaching it
    | pauses automatic starts only — a task already running finishes, because
    | abandoning a part-written book wastes everything already paid for.
    */
    'daily_budget_usd' => (float) env('LONGFORM_DAILY_USD', 60),

    /*
    |--------------------------------------------------------------------------
    | Automatic starts
    |--------------------------------------------------------------------------
    |
    | The portal files topics; it never calls the queue endpoint. So the
    | scheduler is what starts a document, and for these six that must happen
    | exactly once per topic.
    |
    | The legacy products are recurring by nature — a Daily Brief is due again
    | tomorrow. A book is not: it is written once. `Frequency::isDue(null)` is
    | true and the stored cadence defaults to monthly, so without this guard
    | every long-form topic would start at the next 00:05 tick and start again
    | a month later, for as long as the topic stays active.
    |
    | `max_starts_per_run` keeps one tick from committing the whole budget at
    | once: topics start oldest first, a few at a time, and the rest wait for
    | the next tick.
    |
    */

    'max_starts_per_run' => (int) env('LONGFORM_MAX_STARTS_PER_RUN', 3),

    /*
    |--------------------------------------------------------------------------
    | Documents a day
    |--------------------------------------------------------------------------
    |
    | The pace. `max_concurrent` says how many may be written at once, which
    | on its own is not a limit on anything: one at a time, around the clock,
    | is still thirty-odd documents a week, and on the subscription transport
    | the daily spend guard is skipped because no money is spent.
    |
    | This is the guard that remains. Counted as documents started since
    | midnight, so a list of six hundred is worked through at a pace somebody
    | chose rather than as fast as the allowance permits.
    |
    | 0 means no limit.
    |
    */

    'max_starts_per_day' => (int) env('LONGFORM_MAX_STARTS_PER_DAY', 3),

    /*
    | How many long-form tasks may be unfinished at once. A book holds a queue
    | worker for roughly a hundred minutes; several at once starve the Daily
    | Brief and multiply the cost of a bad prompt before anyone can read the
    | first result.
    */
    'max_concurrent' => (int) env('LONGFORM_MAX_CONCURRENT', 1),

];
