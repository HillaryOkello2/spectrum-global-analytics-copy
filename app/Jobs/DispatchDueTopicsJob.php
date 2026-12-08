<?php

namespace App\Jobs;

use App\Enums\TaskStatus;
use App\Models\Component;
use App\Models\GenerationTask;
use App\Models\Topic;
use App\Services\Generation\GenerationPipeline;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Scheduler tick (§16.2), in three passes.
 *
 * 1. Recurring components (daily brief, weekly highlights, monthly focus) get
 *    this edition's topic commissioned from their static topic_prompt — the
 *    unattended path.
 * 2. Existing active legacy topics due per their own frequency are queued for
 *    generation, which is how hand-filed long-form topics have always worked.
 * 3. Long-form topics are started **once each**, oldest first, a few per tick.
 *
 * The tick runs daily; a weekly or monthly component simply isn't due most days.
 */
class DispatchDueTopicsJob implements ShouldQueue
{
    use Queueable;

    /**
     * Statuses that mean a long-form document is still being written and is
     * still spending money. A task past these has finished with the model,
     * whatever a human still has to do with it.
     *
     * @var array<int, TaskStatus>
     */
    private const IN_FLIGHT = [
        TaskStatus::Queued,
        TaskStatus::Generating,
        TaskStatus::QaRunning,
        TaskStatus::Revising,
    ];

    /**
     * @param  bool  $longFormOnly  Run only the third pass.
     *
     * The first two passes are an edition's worth of work and belong to the
     * daily tick: commissioning a daily brief twice would publish it twice.
     * The third starts one filed topic and is a no-op while a document is
     * already running, so it is safe to ask far more often — which is what
     * makes the queue of filed topics work through itself rather than one a
     * day.
     */
    public function __construct(public bool $longFormOnly = false) {}

    public function handle(GenerationPipeline $pipeline): void
    {
        $commissioned = $this->longFormOnly ? 0 : $this->commissionRecurringTopics();
        $dispatched = $this->longFormOnly ? 0 : $this->dispatchDueTopics($pipeline);
        $started = $this->startLongFormTopics($pipeline);

        if ($this->longFormOnly && $started === 0) {
            // The common case, every quarter hour: something is already
            // running. Not worth a line in the log.
            return;
        }

        Log::info('Scheduled generation run completed.', [
            'topics_commissioned' => $commissioned,
            'topics_dispatched' => $dispatched,
            'longform_started' => $started,
        ]);
    }

    /**
     * Dispatching GenerateTopicJob is enough: it creates the topic and queues
     * generation itself, so a commissioned topic is deliberately NOT picked up
     * again by the second pass in the same run.
     */
    private function commissionRecurringTopics(): int
    {
        $commissioned = 0;

        Component::query()
            ->legacyWorkflow()
            ->whereNotNull('generation_frequency')
            ->whereNotNull('topic_prompt')
            ->whereNotNull('prompt_template')
            ->each(function (Component $component) use (&$commissioned): void {
                if (! $this->isEditionDue($component)) {
                    return;
                }

                GenerateTopicJob::dispatch($component);
                $commissioned++;
            });

        return $commissioned;
    }

    /**
     * Due-ness is measured from the last topic this component commissioned, not
     * from when that topic last generated — an edition is "filed" once.
     */
    private function isEditionDue(Component $component): bool
    {
        $latest = $component->autoTopics()->latest('created_at')->first();

        return $component->generation_frequency->isDue($latest?->created_at, now());
    }

    private function dispatchDueTopics(GenerationPipeline $pipeline): int
    {
        $dispatched = 0;

        Topic::query()
            ->active()
            // Manual topics only. An auto topic is commissioned and fired once by
            // the first pass; leaving it in scope here would re-generate every
            // previous edition on the next tick.
            ->where('source', Topic::SOURCE_MANUAL)
            // Long-form topics are started by the pass below, which counts them
            // rather than asking whether they are due.
            ->whereHas('component', fn ($query) => $query->legacyWorkflow())
            ->with('component')
            ->chunkById(100, function ($topics) use ($pipeline, &$dispatched): void {
                foreach ($topics as $topic) {
                    if ($topic->frequency->isDue($topic->last_generated_at, now())) {
                        $pipeline->queueTopic($topic);
                        $dispatched++;
                    }
                }
            });

        return $dispatched;
    }

    /**
     * Start long-form topics that have never been started.
     *
     * Frequency does not apply here, and must not: a book is written once, not
     * every month. `Frequency::isDue(null)` returns true and the stored cadence
     * defaults to monthly, so running these through the pass above would start
     * every filed topic at the next tick and start it again a month later. At
     * the client's measured cost that is about $4,300 a month for a hundred
     * book topics, charged again every month, for as long as the topics stay
     * active.
     *
     * So the test is history, not cadence: a topic is started only if nothing
     * has ever been generated from it. `last_generated_at` is checked as well
     * as the task rows, because it is stamped at queue time and survives a task
     * being deleted.
     *
     * Two further brakes. Only a few topics start per tick, so one tick cannot
     * commit the whole budget; and no more than `max_concurrent` long-form
     * documents are unfinished at once, because a book holds a queue worker for
     * roughly a hundred minutes and several at once starve the Daily Brief.
     */
    private function startLongFormTopics(GenerationPipeline $pipeline): int
    {
        $inFlight = GenerationTask::query()
            ->whereIn('status', self::IN_FLIGHT)
            ->whereHas('topic.component', fn ($query) => $query->longForm())
            ->count();

        $capacity = min(
            (int) config('longform.max_concurrent') - $inFlight,
            (int) config('longform.max_starts_per_run'),
        );

        // The pace, counted since midnight. Without it the only limits are
        // one document at a time and the provider's own allowance, which
        // together still work through a six-hundred-topic list faster than
        // anyone can read the output.
        $perDay = (int) config('longform.max_starts_per_day');

        if ($perDay > 0) {
            $capacity = min($capacity, $perDay - $this->startedToday());
        }

        if ($capacity < 1) {
            return 0;
        }

        // Like the per-task ceiling in StageRunner::charge(), this guards
        // money. On the subscription transport the figure recorded is only
        // what the same tokens would have cost on the API, so enforcing it
        // would stop a queue that is costing nothing. The allowance is the
        // real limit there.
        $budget = config('llm.longform.transport') === 'claude-code'
            ? 0.0
            : (float) config('longform.daily_budget_usd');

        if ($budget > 0 && $this->spentToday() >= $budget) {
            // The fleet cap. A document already running finishes — abandoning
            // a part-written book wastes everything already paid for — but
            // nothing new starts until tomorrow.
            Log::warning('Long-form starts paused: the daily budget is spent.', [
                'spent' => $this->spentToday(),
                'budget' => $budget,
            ]);

            return 0;
        }

        $topics = Topic::query()
            ->active()
            ->where('source', Topic::SOURCE_MANUAL)
            ->whereNull('last_generated_at')
            ->whereDoesntHave('generationTasks')
            ->whereHas('component', fn ($query) => $query->longForm())
            ->with('component')
            // Oldest first, so a queue of a hundred filed topics is worked
            // through in the order staff filed them.
            ->orderBy('id')
            ->limit($capacity)
            ->get();

        foreach ($topics as $topic) {
            $pipeline->queueTopic($topic);
        }

        return $topics->count();
    }

    /**
     * What long-form generation has cost since midnight.
     *
     * Counted from the tasks themselves rather than the call log, because a
     * task knows its own total the moment a stage finishes, and the cap has
     * to act before the next document starts rather than after the day's
     * logs are summed.
     */
    /**
     * Long-form documents started since midnight, however they finished.
     */
    private function startedToday(): int
    {
        return GenerationTask::query()
            ->whereDate('queued_at', today())
            ->whereHas('topic.component', fn ($query) => $query->longForm())
            ->count();
    }

    private function spentToday(): float
    {
        return (float) GenerationTask::query()
            ->whereDate('queued_at', today())
            ->whereHas('topic.component', fn ($query) => $query->longForm())
            ->sum('cost_usd');
    }
}
