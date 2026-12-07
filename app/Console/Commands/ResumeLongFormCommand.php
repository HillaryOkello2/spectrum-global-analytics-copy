<?php

namespace App\Console\Commands;

use App\Enums\TaskStatus;
use App\Jobs\RunGenerationStageJob;
use App\Models\GenerationTask;
use App\Services\Generation\StageRunner;
use Illuminate\Console\Command;

/**
 * Picks up long-form documents that stopped halfway.
 *
 * A stage left `running` by a killed worker looks exactly like one in
 * progress, so nothing else can tell them apart. Without this, a book
 * interrupted by a restart, a memory limit or a usage limit — all three
 * happened in the client's own test run — sits at 80% written and finished
 * for ever, with the money already spent.
 *
 * Safe to run on a schedule. A stage a live worker holds is left alone, and
 * a stage that has already finished is never re-run.
 */
class ResumeLongFormCommand extends Command
{
    protected $signature = 'longform:resume
        {--stalled= : Minutes with no progress before a stage counts as abandoned}
        {--dry-run : List what would be resumed and change nothing}';

    protected $description = 'Resume long-form documents whose worker died mid-stage';

    public function handle(StageRunner $runner): int
    {
        // Defaults to the job timeout: a stage cannot legitimately still be
        // running after the worker that holds it would have been killed.
        $seconds = $this->option('stalled') !== null
            ? (int) $this->option('stalled') * 60
            : (int) config('llm.longform.timeout') + 300;

        $tasks = GenerationTask::query()
            ->whereIn('status', [TaskStatus::Queued, TaskStatus::Generating, TaskStatus::QaRunning])
            ->whereHas('stages')
            ->with(['stages', 'topic.component'])
            ->get();

        if ($tasks->isEmpty()) {
            $this->components->info('No long-form documents are in progress.');

            return self::SUCCESS;
        }

        $rows = [];
        $resumed = 0;

        foreach ($tasks as $task) {
            $stage = $runner->resumable($task, $seconds);

            if ($stage === null) {
                continue;
            }

            $rows[] = [
                $task->id,
                $task->topic?->component?->code ?? '—',
                $stage->key->value.($stage->sequence > 0 ? " {$stage->sequence}" : ''),
                $stage->attempts,
                $stage->started_at?->diffForHumans() ?? 'never started',
                '$'.number_format((float) $task->cost_usd, 2).' spent',
            ];

            if (! $this->option('dry-run')) {
                RunGenerationStageJob::dispatch($stage);
                $resumed++;
            }
        }

        if ($rows === []) {
            $this->components->info('Every document in progress has a worker on it.');

            return self::SUCCESS;
        }

        $this->table(['Task', 'Product', 'Resumes at', 'Attempts', 'Last change', 'Already spent'], $rows);

        if ($this->option('dry-run')) {
            $this->components->info('Dry run — nothing was dispatched.');

            return self::SUCCESS;
        }

        $this->components->info("Resumed {$resumed} document(s). Finished stages are not re-run or re-billed.");

        return self::SUCCESS;
    }
}
