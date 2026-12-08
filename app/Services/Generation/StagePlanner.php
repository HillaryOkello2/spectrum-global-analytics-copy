<?php

namespace App\Services\Generation;

use App\Enums\StageKey;
use App\Enums\StageStatus;
use App\Enums\Workflow;
use App\Models\GenerationStage;
use App\Models\GenerationTask;
use Illuminate\Support\Collection;

/**
 * Lays out the steps a document will be written in.
 *
 * Planning happens once, when the task starts, and the rows are the plan: a
 * worker that dies mid-book leaves behind a list of what was finished and
 * what was not, which is the whole basis of resuming instead of paying twice.
 *
 * A book is the exception that shapes the design. Its chapters cannot be
 * planned up front because how many there are, and what each is about, is
 * decided by the blueprint the model writes in stage two. So a book is
 * planned as far as the blueprint, and the blueprint's own completion appends
 * the chapters. Everything else is known from the component alone.
 */
class StagePlanner
{
    /**
     * How many sections the multi-part products are written in.
     *
     * The client's own ranges stop short of the closing sections — in both
     * products the disclosure, and in the white paper the conclusion and
     * annexes, fall outside the last named range. Part C is extended to the
     * end so nothing is silently dropped.
     */
    private const PARTS = 3;

    /**
     * How many chapters one audit reads. Three to five was what the client's
     * run used; more than that and the auditor starts missing things it has
     * read but no longer holds clearly.
     */
    public const CHAPTERS_PER_AUDIT = 4;

    /**
     * Which stages an audit covers.
     *
     * @return array<int, int> Chapter numbers, or empty for the matter audit.
     */
    public function chaptersForAudit(int $group, int $chapters): array
    {
        $first = ($group - 1) * self::CHAPTERS_PER_AUDIT + 1;

        if ($first > $chapters) {
            // The last group is the front and back matter.
            return [];
        }

        return range($first, min($first + self::CHAPTERS_PER_AUDIT - 1, $chapters));
    }

    /**
     * Create the stages for a task that has none.
     *
     * Idempotent: a second call returns what is already there rather than
     * planning the document twice.
     *
     * @return Collection<int, GenerationStage>
     */
    public function plan(GenerationTask $task): Collection
    {
        if ($task->stages()->exists()) {
            return $task->stages()->get();
        }

        $workflow = $task->topic->component->workflow ?? Workflow::Legacy;

        $keys = match ($workflow) {
            // One drafting call, one audit over it, then assembly.
            Workflow::Single => [[StageKey::Draft, 0], [StageKey::Audit, 0]],

            // Three drafting calls over one conversation, each audited: a
            // single audit over eighteen thousand words asks the model to
            // hold more in mind than it reliably can.
            Workflow::Parts => [
                ...array_map(fn (int $part) => [StageKey::Part, $part], range(1, self::PARTS)),
                ...array_map(fn (int $part) => [StageKey::Audit, $part], range(1, self::PARTS)),
            ],

            // As far as the blueprint. Chapters are appended once it exists.
            Workflow::Book => [[StageKey::Intake, 0], [StageKey::Blueprint, 0]],

            // A legacy component has no stages: it is still written in one
            // call by the job that has always written it.
            Workflow::Legacy => [],
        };

        if ($keys === []) {
            return collect();
        }

        $keys[] = [StageKey::Assemble, 0];

        return collect($keys)->map(fn (array $step) => $this->make($task, $step[0], $step[1]));
    }

    /**
     * Append a book's chapters once the blueprint says how many there are.
     *
     * Inserted before assembly, which is already planned, by giving them ids
     * that sort after it — so the order a stage runs in is read from the plan
     * rather than from the id. `nextAfter()` honours that.
     *
     * @return Collection<int, GenerationStage>
     */
    public function planChapters(GenerationTask $task, int $chapters): Collection
    {
        $existing = $task->stages()->ofKind(StageKey::Chapter)->count();

        if ($existing > 0) {
            return $task->stages()->ofKind(StageKey::Chapter)->get();
        }

        $stages = collect(range(1, $chapters))
            ->map(fn (int $number) => $this->make($task, StageKey::Chapter, $number));

        // Front and back matter are written last, with every chapter in hand.
        $stages->push($this->make($task, StageKey::Matter, 0));

        // A book is audited in parts of a few chapters each, with the matter
        // last. The client's first audit plan missed the front and back
        // matter entirely, and its matter ledger alone listed sixteen errors
        // waiting to be corrected.
        $groups = (int) ceil($chapters / self::CHAPTERS_PER_AUDIT) + 1;

        foreach (range(1, $groups) as $group) {
            $stages->push($this->make($task, StageKey::Audit, $group));
        }

        return $stages;
    }

    /**
     * The next stage to run, or null when the document is finished.
     *
     * Order is the order of the plan, not of the ids: a book's chapters are
     * appended after assembly was planned, and assembly must still run last.
     */
    public function nextFor(GenerationTask $task): ?GenerationStage
    {
        $pending = $task->stages()->unfinished()->get();

        if ($pending->isEmpty()) {
            return null;
        }

        // One composite key, not an array of closures: `sortBy` reads an
        // array as a multi-column spec with its own shape, and a pair of
        // bare closures silently sorts by neither — which put assembly
        // before the audit and finished a document that had not been
        // checked.
        return $pending
            ->sortBy(fn (GenerationStage $stage) => $this->rank($stage->key) * 1000 + $stage->sequence)
            ->first();
    }

    private function rank(StageKey $key): int
    {
        return match ($key) {
            StageKey::Intake => 0,
            StageKey::Blueprint => 1,
            StageKey::Draft, StageKey::Part, StageKey::Chapter => 2,
            StageKey::Matter => 3,
            StageKey::Audit => 4,
            StageKey::Polish => 5,
            StageKey::Assemble => 6,
        };
    }

    private function make(GenerationTask $task, StageKey $key, int $sequence): GenerationStage
    {
        return GenerationStage::create([
            'generation_task_id' => $task->id,
            'key' => $key,
            'sequence' => $sequence,
            'status' => StageStatus::Pending,
        ]);
    }
}
