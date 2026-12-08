<?php

namespace App\Console\Commands;

use App\Enums\TaskStatus;
use App\Models\Topic;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Throw away a topic's failed attempts so the scheduler will write it again.
 *
 * A long-form topic starts once, ever: the scheduler skips any topic that has
 * a generation task or a `last_generated_at`. That is what stops six hundred
 * filed topics starting on the same night. It also means a topic whose only
 * attempt failed is finished for good — and after a run against an unfunded
 * API, or a provider that was later swapped out, every topic in the system
 * can be in that state with nothing written to show for it.
 *
 * This is the way back. It discards the failed attempts and clears the date,
 * which puts the topic back in the queue the scheduler draws from.
 *
 * What it will not touch:
 *
 *   - A topic any of whose tasks reached a human. Once a document is on the
 *     proofreading board, rejected, approved or published, somebody has
 *     spent time on it and it is not this command's to discard.
 *   - A task still running. Deleting one mid-stage would leave a worker
 *     writing into a row that no longer exists.
 *   - Products. A task points at its product, not the other way round, so a
 *     document that was written survives its task being deleted. Any that
 *     are left behind are counted and named, because a topic written twice
 *     is two products for one title.
 */
class ReopenTopicsCommand extends Command
{
    protected $signature = 'topics:reopen
        {component? : One component code, e.g. ES; all long-form products when omitted}
        {--limit= : Reopen at most N topics}
        {--include-qa-failed : Also reopen topics held at qa_failed, discarding the document}
        {--stalled= : Also discard running attempts untouched for this many minutes}
        {--dry-run : List what would be reopened and change nothing}';

    protected $description = 'Discard failed attempts so the scheduler writes those topics again';

    /**
     * Attempts nobody has read: safe to discard.
     *
     * `queued` is here because a task queued with no worker behind it is the
     * state a cancelled run leaves, and it blocks the topic exactly as a
     * failure does.
     *
     * @var array<int, TaskStatus>
     */
    private const DISCARDABLE = [TaskStatus::Failed, TaskStatus::Queued];

    /**
     * A worker may be inside these right now.
     *
     * @var array<int, TaskStatus>
     */
    private const LIVE = [TaskStatus::Generating, TaskStatus::QaRunning, TaskStatus::Revising];

    public function handle(): int
    {
        $discardable = self::DISCARDABLE;

        if ($this->option('include-qa-failed')) {
            $discardable[] = TaskStatus::QaFailed;
        }

        $topics = $this->candidates($discardable);

        if ($topics->isEmpty()) {
            $this->components->info('No topics to reopen.');

            return self::SUCCESS;
        }

        $tasks = $topics->sum(fn (Topic $topic) => $topic->generationTasks->count());
        $products = $topics->sum(
            fn (Topic $topic) => $topic->generationTasks->whereNotNull('product_id')->count()
        );

        $this->table(
            ['Code', 'Topic', 'Attempts', 'Statuses'],
            $topics->take(20)->map(fn (Topic $topic) => [
                $topic->component?->code ?? '—',
                str($topic->title)->limit(44),
                $topic->generationTasks->count(),
                $topic->generationTasks->map(fn ($task) => $task->status->value)->unique()->implode(', '),
            ])->all(),
        );

        if ($topics->count() > 20) {
            $this->line('  … and '.($topics->count() - 20).' more.');
        }

        $this->newLine();
        $this->components->info("{$topics->count()} topic(s), {$tasks} discarded attempt(s).");

        if ($products > 0) {
            $this->components->warn(
                "{$products} of those attempts wrote a document. The documents are kept — "
                .'rewriting the topic will leave two products with the same title.'
            );
        }

        if ($this->option('dry-run')) {
            $this->components->info('Dry run — nothing was changed.');

            return self::SUCCESS;
        }

        if (! $this->confirm("Discard {$tasks} attempt(s) and reopen {$topics->count()} topic(s)?", true)) {
            return self::SUCCESS;
        }

        $reopened = 0;

        foreach ($topics as $topic) {
            DB::transaction(function () use ($topic, &$reopened): void {
                // Stages and audit fixes cascade; the product does not.
                $topic->generationTasks()->delete();
                $topic->update(['last_generated_at' => null]);
                $reopened++;
            });
        }

        $this->components->info("Reopened {$reopened} topic(s).");
        $this->line('  The scheduler starts them oldest first, one at a time,');
        $this->line('  within the limits in config/longform.php.');

        return self::SUCCESS;
    }

    /**
     * The moment before which a running attempt is taken to be abandoned,
     * or null when --stalled was not given.
     */
    private function stalledBefore(): ?CarbonImmutable
    {
        return $this->option('stalled') !== null
            ? CarbonImmutable::now()->subMinutes((int) $this->option('stalled'))
            : null;
    }

    /**
     * @param  array<int, TaskStatus>  $discardable
     * @return Collection<int, Topic>
     */
    private function candidates(array $discardable): Collection
    {
        $code = $this->argument('component');

        return Topic::query()
            ->with(['component', 'generationTasks'])
            ->whereHas('component', fn ($query) => $code !== null
                ? $query->where('code', strtoupper($code))
                : $query->longForm())
            ->whereHas('generationTasks')
            // Nothing a worker might be inside, and nothing a human has seen.
            ->whereDoesntHave('generationTasks', function ($query) use ($discardable): void {
                $query->whereNotIn(
                    'status',
                    collect($discardable)->map(fn (TaskStatus $status) => $status->value)->all(),
                );

                // A `generating` or `qa_running` row usually means a worker is
                // inside it. After a crash, a cleared queue or a deploy it
                // means nobody is — and the row then blocks its topic for ever
                // while looking exactly like work in progress. The cutoff is
                // how long you are willing to believe a worker is still there.
                if (($cutoff = $this->stalledBefore()) !== null) {
                    $query->where(fn ($query) => $query
                        ->whereNotIn('status', collect(self::LIVE)->map(fn (TaskStatus $s) => $s->value)->all())
                        ->orWhere('updated_at', '>=', $cutoff));
                }
            })
            ->orderBy('id')
            ->when($this->option('limit'), fn ($query, $limit) => $query->limit((int) $limit))
            ->get();
    }
}
