<?php

namespace App\Console\Commands;

use App\Enums\TaskStatus;
use App\Models\GenerationTask;
use App\Services\Generation\GenerationPipeline;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Fail generation tasks no worker is behind any more.
 *
 * `queued`, `generating`, `qa_running` and `revising` all mean the same thing
 * to the rest of the system: this document is being worked on. Clear the
 * queue, kill a worker mid-job, or let a deploy restart one, and the row
 * stays in that state with nothing behind it — indistinguishable from real
 * progress, and counted against `longform.max_concurrent` for ever. Enough of
 * them and the scheduler never starts another document, silently.
 *
 * `topics:reopen` cannot clear these on its own: it works on topics, and a
 * topic whose other task was published or is held at qa_failed is not one to
 * reopen — so its stranded task survives and goes on blocking. This works on
 * the tasks themselves and leaves the topics alone.
 *
 * Failing rather than deleting: `failed` is both honest and the state the
 * rest of the tooling already understands. `generation:retry-failed` resumes
 * them, `topics:reopen` discards them, and the history of the attempt is
 * still there to read.
 *
 * What counts as activity is the task **or any of its stages** changing. A
 * book chapter can take half an hour inside one stage without the task row
 * being written to, and killing that would throw away work being paid for.
 */
class ClearStrandedTasksCommand extends Command
{
    protected $signature = 'generation:clear-stranded
        {--minutes=30 : Minutes with no activity before a task counts as abandoned}
        {--component= : Limit to one component code, e.g. DB}
        {--dry-run : List what would be failed and change nothing}';

    protected $description = 'Fail tasks that look like work in progress but have no worker behind them';

    /**
     * @var array<int, TaskStatus>
     */
    private const IN_FLIGHT = [
        TaskStatus::Queued,
        TaskStatus::Generating,
        TaskStatus::QaRunning,
        TaskStatus::Revising,
    ];

    public function handle(GenerationPipeline $pipeline): int
    {
        $minutes = (int) $this->option('minutes');
        $cutoff = now()->subMinutes($minutes);
        $code = $this->option('component');

        $stranded = GenerationTask::query()
            ->whereIn('status', collect(self::IN_FLIGHT)->map(fn (TaskStatus $s) => $s->value)->all())
            ->when($code, fn ($query) => $query->whereHas(
                'topic.component', fn ($q) => $q->where('code', strtoupper((string) $code))
            ))
            ->with(['stages', 'topic.component'])
            ->get()
            ->filter(fn (GenerationTask $task) => $this->lastActivity($task)->lt($cutoff));

        if ($stranded->isEmpty()) {
            $this->components->info("Nothing has been stranded for {$minutes} minutes or more.");

            return self::SUCCESS;
        }

        $this->table(
            ['Task', 'Component', 'Status', 'Last activity'],
            $stranded->take(25)->map(fn (GenerationTask $task) => [
                $task->id,
                $task->topic?->component?->code ?? '—',
                $task->status->value,
                $this->lastActivity($task)->diffForHumans(),
            ])->all(),
        );

        if ($stranded->count() > 25) {
            $this->line('  … and '.($stranded->count() - 25).' more.');
        }

        $this->newLine();
        $this->components->info($stranded->count().' task(s) have no worker behind them.');

        if ($this->option('dry-run')) {
            $this->components->info('Dry run — nothing was changed.');

            return self::SUCCESS;
        }

        if (! $this->confirm("Mark {$stranded->count()} task(s) failed?", true)) {
            return self::SUCCESS;
        }

        foreach ($stranded as $task) {
            $pipeline->fail($task, sprintf(
                'Abandoned: no worker touched this for over %d minutes, so it was failed to stop it '
                .'counting as work in progress. Nothing it had written was deleted.',
                $minutes,
            ));
        }

        $this->components->info($stranded->count().' task(s) failed. New documents can start again.');
        $this->line('  To write those topics again: php artisan topics:reopen');

        return self::SUCCESS;
    }

    /**
     * The last time anything happened to this task, its stages included.
     */
    private function lastActivity(GenerationTask $task): Carbon
    {
        return $task->stages
            ->pluck('updated_at')
            ->push($task->updated_at)
            ->filter()
            ->max();
    }
}
