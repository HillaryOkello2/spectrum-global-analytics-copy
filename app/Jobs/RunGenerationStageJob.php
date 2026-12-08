<?php

namespace App\Jobs;

use App\Enums\StageStatus;
use App\Exceptions\LongFormStageException;
use App\Models\GenerationStage;
use App\Services\Generation\GenerationPipeline;
use App\Services\Generation\StageRunner;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One stage of a long-form document, on the component's own queue.
 *
 * Stage-sized jobs are what let a daily brief run between two book chapters
 * instead of waiting two hours behind one. They are also what makes the work
 * resumable: each finishes by saving its output and dispatching the next, so
 * a worker killed between two chapters loses nothing.
 *
 * Running twice must cost once. The row is locked and re-read inside a
 * transaction before any work starts, so a duplicate dispatch — a retry, a
 * second worker, a hand-run command — finds the stage already `done` and
 * returns without calling the model.
 */
class RunGenerationStageJob implements ShouldQueue
{
    use Queueable;

    /**
     * One. Retrying a stage from the outside would re-enter a half-written
     * document with no idea what it already paid for; the runner decides
     * what is worth another attempt and releases the job itself.
     */
    public int $tries = 1;

    public int $timeout;

    /**
     * How long this stage may keep asking to be run again.
     *
     * `$tries` is one on purpose, and the queue counts a release as an
     * attempt — so without this, the first pause for the subscription
     * allowance came back as "attempted too many times" and failed the whole
     * document. A book pauses every four or five chapters, so that is not an
     * edge case; it is the second half of every book.
     *
     * Judging by the clock instead is only safe because `handle()` below
     * fails anything that is not a deliberate release: a genuine crash ends
     * the document on its first attempt, as it did before.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours((int) config('llm.longform.resume_window_hours', 48));
    }

    public function __construct(public GenerationStage $stage)
    {
        $this->onQueue($stage->task->topic->component->queue_name);

        // Above the model's own ceiling, so a worker never kills a call it is
        // still paying for.
        $this->timeout = (int) config('llm.longform.timeout') + 300;
    }

    public function handle(StageRunner $runner): void
    {
        $stage = $this->claim();

        if ($stage === null) {
            return;
        }

        try {
            $next = $runner->run($stage);
        } catch (LongFormStageException $e) {
            if ($e->isRetryable()) {
                // Rate limited or overloaded. Put it back without spending an
                // attempt: the work is fine, the provider is busy.
                $this->release($e->retryAfter ?? 120);

                return;
            }

            $this->fail($e);

            return;
        } catch (Throwable $e) {
            // Not a release, so not something to come back to. Without this
            // the retry window above would hand a real crash back every few
            // minutes for two days.
            $this->fail($e);

            return;
        }

        if ($next !== null) {
            // After commit, so a worker cannot pick the next stage up while
            // this one's output is still uncommitted.
            DB::afterCommit(fn () => self::dispatch($next));
        }
    }

    /**
     * Take the stage, or discover someone else already has.
     */
    private function claim(): ?GenerationStage
    {
        return DB::transaction(function (): ?GenerationStage {
            $stage = GenerationStage::whereKey($this->stage->id)->lockForUpdate()->first();

            if ($stage === null || $stage->status === StageStatus::Done) {
                return null;
            }

            if ($stage->status === StageStatus::Running) {
                // Another worker is on it. Not an error — a duplicate
                // dispatch — and the resume command picks it up if that
                // worker turns out to be dead.
                return null;
            }

            $stage->update(['status' => StageStatus::Running, 'started_at' => $stage->started_at ?? now()]);

            return $stage;
        });
    }

    /**
     * A failed stage fails the whole document, with the stage named.
     */
    public function failed(?Throwable $exception): void
    {
        app(GenerationPipeline::class)->fail(
            $this->stage->task->refresh(),
            sprintf(
                '%s stage %d: %s',
                $this->stage->key->value,
                $this->stage->sequence,
                $exception?->getMessage() ?? 'Unknown failure.',
            ),
        );
    }
}
