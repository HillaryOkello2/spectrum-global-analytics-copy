<?php

use App\Jobs\DispatchDueTopicsJob;
use App\Models\LlmCallLog;
use Illuminate\Support\Facades\Schedule;

// Queue workers. The host runs no Supervisor, so they are scheduled rather
// than daemonised: each minute starts a worker that drains its queues and
// exits, which also means a deploy's new code is picked up on the next minute
// without a `queue:restart`. `withoutOverlapping` keeps exactly one of each.
//
// Two of them, because one worker serving both would let a 56-page research
// paper hold a payment receipt for ten minutes.
Schedule::command(
    'queue:work --queue='.config('queue.worker_queues.default').' --stop-when-empty --max-time=50 --tries=3'
)->everyMinute()->withoutOverlapping()->name('worker-default');

Schedule::command(
    'queue:work --queue='.config('queue.worker_queues.generation')
        .' --stop-when-empty --max-time=300 --memory=256'
        .' --timeout='.((int) config('llm.timeout') + 120)
)->everyMinute()->withoutOverlapping()->name('worker-generation');

// Generation scheduler tick (§16.2): one daily run evaluates Daily/Weekly/
// Monthly/Quarterly due-ness per Topic; the job fans out to the llm queue.
Schedule::job(new DispatchDueTopicsJob)->dailyAt('00:05');

// The filed long-form topics, worked through one at a time. The daily tick
// above starts one a day, which for a list of six hundred is not a queue but
// a two-year wait. This asks every quarter hour instead: `max_concurrent`
// still allows only one document at once, so the question is almost always
// answered "one is already running" and nothing happens — but the quarter
// hour after a document finishes, the next one starts, with nobody present.
Schedule::job(new DispatchDueTopicsJob(longFormOnly: true))
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->name('longform-start');

// A long-form document is ten to forty model calls over hours. A worker
// killed mid-stage leaves a row that looks exactly like work in progress, so
// nothing else notices; without this a book sits 80% written, and paid for,
// for ever. Finished stages are never re-run.
Schedule::command('longform:resume')->everyTenMinutes()->withoutOverlapping();

// Monthly billing terms: lapse overdue subscriptions (confirmed monthly billing).
Schedule::command('subscriptions:expire')->dailyAt('00:30');

// Expiry notices a week out and on the last day, at an hour someone will read.
Schedule::command('subscriptions:remind')->dailyAt('08:00');

// Daily digest of new articles for subscribers who chose "daily" delivery.
Schedule::command('articles:send-digests')->dailyAt('07:00');

// PGW calls back on success only, so a declined or ignored M-Pesa prompt has to
// be timed out here before it can be retried.
Schedule::command('payments:expire-pending')->everyFiveMinutes();

// LLM liveness (§4.2 of the health contract): a one-token probe per active
// provider, so a revoked key or a dead endpoint shows as `down` within one
// interval instead of waiting for the next generation run to discover it.
// No-ops unless LLM_PROBE_ENABLED is on.
Schedule::command('llm:probe')->everyFiveMinutes()->withoutOverlapping();

// Call history is only needed for the health dashboard's 24-hour window and
// its 7-day latency baseline; LlmCallLog::prunable() keeps 30 days by default.
Schedule::command('model:prune', ['--model' => [LlmCallLog::class]])->daily();

// FIFO release (§6): approved products go live oldest-approval-first, a fixed
// batch per run, rather than the instant a proofreader signs one off.
Schedule::command('products:release')->cron(config('publishing.release_cron'));
