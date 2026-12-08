<?php

namespace App\Services\Generation;

use App\Enums\StageKey;
use App\Enums\StageStatus;
use App\Enums\TaskStatus;
use App\Exceptions\LongFormStageException;
use App\Models\GenerationStage;
use App\Models\GenerationTask;
use App\Services\Llm\LongForm\LongFormRunner;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Runs one stage, and nothing else.
 *
 * The rules it enforces are the ones that stop a long-form document becoming
 * expensive in the wrong way:
 *
 * - A stage already `done` is never run again, whatever dispatched it. At $43
 *   a book, an accidental second run of chapter nine is real money.
 * - Spend is checked after every stage against the ceiling copied onto the
 *   task when it was queued, so a document that has gone wrong stops between
 *   stages rather than at the end.
 * - Output is written once. A later audit writes corrections to a separate
 *   column, so the text the model produced is always recoverable.
 */
class StageRunner
{
    /**
     * Where a book chapter's reader text ends and its working notes begin.
     */
    private const LEDGER_MARKER = 'CONTINUITY LEDGER';

    /**
     * How many times a blueprint may be sent back before the book is given
     * up on. A plan that is still wrong on the third attempt is not going to
     * be right on the fourth, and each attempt costs real money.
     */
    private const MAX_BLUEPRINT_ATTEMPTS = 3;

    public function __construct(
        private readonly LongFormRunner $llm,
        private readonly LongFormPromptRenderer $renderer,
        private readonly StageMessages $messages,
        private readonly StagePlanner $planner,
        private readonly GenerationPipeline $pipeline,
        private readonly DocumentFormatter $formatter,
        private readonly AuditFixParser $fixes,
        private readonly FixApplier $applier,
        private readonly QualityChecker $checker,
        private readonly BlueprintApprover $blueprints,
        private readonly LongFormVariableFiller $filler,
    ) {}

    /**
     * @return GenerationStage|null The next stage to run, if any.
     *
     * @throws LongFormStageException
     */
    public function run(GenerationStage $stage): ?GenerationStage
    {
        $stage->refresh();
        $task = $stage->task;

        // Whatever dispatched this, if the work is done it is done.
        if ($stage->isDone()) {
            return $this->planner->nextFor($task);
        }

        $this->begin($stage);

        try {
            match ($stage->key) {
                StageKey::Assemble => $this->assemble($task),
                StageKey::Audit => $this->audit($stage, $task),
                default => $this->generate($stage, $task),
            };
        } catch (LongFormStageException $e) {
            // A retryable failure — rate limited, overloaded, or a blueprint
            // that asked to be written again — leaves the stage where it put
            // itself. Marking it failed here would both lose the revision
            // request it recorded and stop the job releasing itself back to
            // the queue.
            if (! $e->isRetryable()) {
                $stage->update(['status' => StageStatus::Failed, 'error' => $e->getMessage()]);
            }

            throw $e;
        }

        $stage->update(['status' => StageStatus::Done, 'completed_at' => now()]);

        return $this->planner->nextFor($task->refresh());
    }

    private function begin(GenerationStage $stage): void
    {
        $stage->update([
            'status' => StageStatus::Running,
            'attempts' => $stage->attempts + 1,
            'started_at' => $stage->started_at ?? now(),
            'error' => null,
        ]);
    }

    /**
     * One model-backed stage.
     */
    private function generate(GenerationStage $stage, GenerationTask $task): void
    {
        // Allocates the product code before the first prompt is built: the
        // document prints that code as its own reference, so it has to exist
        // before the model is told what to write.
        $product = $this->pipeline->beginGeneration($task);

        // The portal collects a title and a component; the prompts want
        // more. Filled once, before the first render, and stored — so a
        // retry writes the same document rather than a different one.
        $topic = $this->filler->fill($task->topic);

        $prompt = $this->renderer->renderFor(
            $topic,
            $product->code,
            $task->information_cutoff ?? now(),
        );

        $messages = $this->messages->for($stage, $prompt);
        $result = $this->llm->runMessages($messages);

        [$text, $ledger] = $this->splitLedger($result->text);

        $stage->update([
            'prompt_snapshot' => $this->snapshot($messages),
            'output' => $text,
            'ledger' => $ledger,
            'usage' => $result->toArray(),
        ]);

        $this->charge($task, $result->costUsd);

        if ($stage->key === StageKey::Blueprint) {
            $this->approveBlueprint($stage, $task);
        }

        // A book chapter without a ledger leaves every later chapter blind to
        // what it established, and the client's own design depends on it.
        if ($stage->key === StageKey::Chapter && $ledger === null) {
            throw new LongFormStageException(
                "Chapter {$stage->sequence} came back with no continuity ledger. "
                .'Later chapters depend on it; the stage has to be run again.'
            );
        }
    }

    /**
     * Check a book's plan, and build the chapter list from it.
     *
     * Nobody reads this: the client asked for a pipeline with no human in it
     * until proofreading. So this is the only gate between a bad plan and
     * about $40 of chapters written to it — and a plan that is wrong is
     * wrong in every chapter.
     *
     * A failed check asks the model to revise, at most twice. There is no
     * APPROVE message to send: each chapter starts a fresh conversation, so
     * approval is a row in the database rather than something the model is
     * told.
     */
    private function approveBlueprint(GenerationStage $stage, GenerationTask $task): void
    {
        $result = $this->blueprints->check($stage);

        $stage->update(['check_results' => $result['problems']]);

        if (! $result['approved']) {
            $attempts = $stage->attempts;

            if ($attempts >= self::MAX_BLUEPRINT_ATTEMPTS) {
                throw new LongFormStageException(
                    'The blueprint failed its checks after '.$attempts.' attempts: '
                    .implode(' ', $result['problems'])
                );
            }

            // Back to pending with the failures named, so the next run asks
            // for exactly what was wrong.
            $stage->update([
                'status' => StageStatus::Pending,
                'error' => $this->blueprints->revisionRequest($result['problems']),
            ]);

            throw LongFormStageException::unavailable(
                'The blueprint needs revising: '.implode(' ', $result['problems'])
            );
        }

        $stage->update(['auto_approved_at' => now()]);

        $this->planner->planChapters($task, $result['chapters']);
    }

    /**
     * Audit the text written so far, and apply what the audit asks for.
     *
     * This is the replacement for the rewrite. A RED LIGHT verdict today
     * sends the whole document back to be written again; here the auditor
     * returns exact find-and-replace pairs and a script applies them, so one
     * wrong figure costs one corrected sentence rather than a hundred and
     * sixty-five rewritten pages.
     *
     * The audit's own report is stored but never published. It is a working
     * paper, and working papers have reached readers before.
     */
    private function audit(GenerationStage $stage, GenerationTask $task): void
    {
        $targets = $this->auditTargets($stage, $task);

        if ($targets->isEmpty()) {
            // Nothing written for this part. Not a failure — a book whose
            // last audit group covers matter that does not exist.
            return;
        }

        $product = $this->pipeline->beginGeneration($task);

        $prompt = $this->auditPrompt($stage, $task, $product->code, $targets);
        $result = $this->llm->run($prompt);

        $this->charge($task, $result->costUsd);

        $fixes = $this->fixes->parse($result->text);

        if ($fixes === [] && ! $this->fixes->hasFixList($result->text)) {
            // An empty list and an unreadable one mean opposite things: the
            // first is an audit that found nothing, the second is an audit we
            // could not read. Ask once more before treating it as a failure.
            $retry = $this->llm->run(
                $prompt."\n\n---\n\nReturn only the fenced JSON list of fixes from that audit, nothing else."
            );

            $this->charge($task, $retry->costUsd);
            $fixes = $this->fixes->parse($retry->text);
        }

        $applied = $this->applier->apply($stage, $fixes);

        $stage->update([
            'prompt_snapshot' => $prompt,
            'audit_report' => $result->text,
            'usage' => $result->toArray(),
            'check_results' => [
                'fixes_offered' => count($fixes),
                'applied' => $applied->filter->wasApplied()->count(),
                'skipped' => $applied->reject->wasApplied()->map->summary()->values()->all(),
            ],
        ]);
    }

    /**
     * The stages this audit reads.
     *
     * @return Collection<int, GenerationStage>
     */
    private function auditTargets(GenerationStage $stage, GenerationTask $task)
    {
        $written = $task->stages->filter(
            fn (GenerationStage $s) => $s->key->isReaderText() && $s->isDone()
        )->values();

        // A single-draft document is audited whole.
        if ($stage->sequence === 0) {
            return $written;
        }

        $chapters = $written->where('key', StageKey::Chapter);

        if ($chapters->isEmpty()) {
            // Multi-part: one audit per part, by number.
            return $written->where('sequence', $stage->sequence)->values();
        }

        $numbers = $this->planner->chaptersForAudit($stage->sequence, $chapters->count());

        return $numbers === []
            ? $written->where('key', StageKey::Matter)->values()
            : $chapters->whereIn('sequence', $numbers)->values();
    }

    /**
     * What the auditor is given.
     *
     * The blueprint is included on purpose: the client's audit did not
     * receive it, and a table went out with wording the blueprint had
     * specified and the chapter had not followed, with nothing to catch it.
     *
     * @param  Collection<int, GenerationStage>  $targets
     */
    private function auditPrompt(
        GenerationStage $stage,
        GenerationTask $task,
        string $code,
        $targets,
    ): string {
        $component = $task->topic->component;

        $instructions = $this->renderer->render(
            (string) ($component->qa_prompt_template ?? ''),
            $this->renderer->variablesFor($task->topic, $code, $task->information_cutoff ?? now()),
        );

        $blueprint = $task->stages->firstWhere('key', StageKey::Blueprint);

        $sections = [$instructions];

        if ($blueprint?->isDone()) {
            $sections[] = "THE APPROVED BLUEPRINT\n\n".$blueprint->readerText();
        }

        foreach ($task->stages as $earlier) {
            if ($earlier->key === StageKey::Audit && $earlier->isDone() && filled($earlier->audit_report)) {
                $sections[] = "EARLIER AUDIT REPORT (part {$earlier->sequence})\n\n".$earlier->audit_report;
            }
        }

        foreach ($targets as $target) {
            $label = strtoupper($target->key->value).($target->sequence > 0 ? " {$target->sequence}" : '');
            $sections[] = "TEXT UNDER AUDIT — {$label} (target: {$target->key->value}-{$target->sequence})\n\n"
                .$target->readerText();

            if (filled($target->ledger)) {
                $sections[] = "LEDGER FOR {$label}\n\n".$target->ledger;
            }
        }

        return implode("\n\n---\n\n", $sections);
    }

    /**
     * Add a stage's cost to the task, and stop the task if it has spent its
     * ceiling.
     */
    private function charge(GenerationTask $task, float $cost): void
    {
        $spent = round((float) $task->cost_usd + $cost, 4);
        $task->update(['cost_usd' => $spent]);

        $limit = (float) ($task->cost_limit_usd ?? 0);

        // The ceiling guards money. On the subscription transport no money
        // is spent — the figure recorded is what the same tokens would have
        // cost on the API, kept so the two routes can be compared — so
        // enforcing it there would stop a book that is costing nothing. The
        // weekly allowance is the real limit on that route, and the provider
        // reports it as a usage limit when it runs out.
        if (config('llm.longform.transport') === 'claude-code') {
            $limit = 0.0;
        }

        if ($limit > 0 && $spent > $limit) {
            Log::warning('Long-form task stopped at its spend ceiling.', [
                'task' => $task->id, 'spent' => $spent, 'limit' => $limit,
            ]);

            throw new LongFormStageException(sprintf(
                'This document has spent $%.2f of its $%.2f ceiling and has been stopped. '
                .'Raise the limit in config and retry the task to carry on from here.',
                $spent, $limit,
            ));
        }
    }

    /**
     * Build the finished document from the stages, with no model involved.
     */
    private function assemble(GenerationTask $task): void
    {
        $parts = $task->stages()
            ->get()
            ->filter(fn (GenerationStage $stage) => $stage->key->isReaderText() && $stage->isDone())
            // Composite key for the same reason as StagePlanner::nextFor:
            // an array of closures is not a multi-key sort.
            ->sortBy(fn (GenerationStage $s) => ($s->key === StageKey::Matter ? 1000000 : 0) + $s->sequence)
            ->map(fn (GenerationStage $stage) => $this->formatter->split($stage->readerText()))
            ->values();

        // The abstract the prompt asked the model to write, rather than one
        // guessed from the body by an extractor looking for an "Executive
        // Summary" heading that four of these six products do not have.
        $abstract = $parts->pluck('abstract')->filter()->first();

        $body = $parts->pluck('body')
            ->filter(fn (string $text) => trim($text) !== '')
            ->implode("\n\n");

        if (trim($body) === '') {
            throw new LongFormStageException('Nothing was written: no stage produced any reader text.');
        }

        $problems = $this->checker->check($body, $task->topic->component);
        $unresolved = $this->checker->unresolvedMarkers($body);

        if ($problems !== []) {
            // Not a failure. The document goes to a proofreader either way —
            // a human reading it is the last gate — but it goes with the
            // list of what a script could already tell was wrong.
            Log::warning('Quality checks failed on an assembled document.', [
                'task' => $task->id, 'problems' => $problems,
            ]);
        }

        $this->pipeline->completeLongForm($task, $body, $abstract, $this->report($problems, $unresolved, $task));
    }

    /**
     * What the proofreader is shown alongside the document.
     *
     * Three things they cannot see by reading it: what the script found
     * wrong, which of the audit's corrections did not land, and which
     * unverified claims the model never resolved. A skipped fix in
     * particular is invisible in the finished text — the error is still
     * there and nothing says so.
     *
     * @param  array<int, string>  $problems
     * @param  array<int, string>  $unresolved
     */
    private function report(array $problems, array $unresolved, GenerationTask $task): string
    {
        $skipped = $task->stages
            ->flatMap(fn (GenerationStage $stage) => $stage->fixes()->skipped()->get())
            ->map->summary()
            ->all();

        $sections = [];

        if ($problems !== []) {
            $sections[] = "CHECKS THAT FAILED\n- ".implode("\n- ", $problems);
        }

        if ($skipped !== []) {
            $sections[] = "CORRECTIONS THAT COULD NOT BE APPLIED\n- ".implode("\n- ", $skipped);
        }

        if ($unresolved !== []) {
            $sections[] = "UNRESOLVED MARKERS, WHICH MUST BE CLEARED BEFORE APPROVAL\n- "
                .implode("\n- ", $unresolved);
        }

        return $sections === []
            ? 'Every script check passed and every correction was applied.'
            : implode("\n\n", $sections);
    }

    /**
     * Split a chapter into the part a reader sees and the part the next
     * chapter is given.
     *
     * @return array{0: string, 1: string|null}
     */
    private function splitLedger(string $text): array
    {
        $position = stripos($text, self::LEDGER_MARKER);

        if ($position === false) {
            return [$text, null];
        }

        return [
            rtrim(substr($text, 0, $position)),
            trim(substr($text, $position + strlen(self::LEDGER_MARKER))),
        ];
    }

    /**
     * Exactly what was sent, kept so a document questioned months later can
     * be explained without a prompt template that has changed twice since.
     *
     * @param  array<int, array{role: string, content: mixed}>  $messages
     */
    private function snapshot(array $messages): string
    {
        return collect($messages)
            ->map(fn (array $m) => strtoupper($m['role']).":\n".(is_string($m['content'])
                ? $m['content']
                : json_encode($m['content'])))
            ->implode("\n\n");
    }

    /**
     * Resume a task that a killed worker left mid-stage.
     */
    public function resumable(GenerationTask $task, int $afterSeconds): ?GenerationStage
    {
        $stranded = $task->stages()
            ->get()
            ->first(fn (GenerationStage $stage) => $stage->isStranded($afterSeconds));

        if ($stranded !== null) {
            // Back to pending rather than straight into a run: the job that
            // picks it up owns the locking.
            $stranded->update(['status' => StageStatus::Pending]);
        }

        return $stranded ?? ($task->status === TaskStatus::Generating
            ? $this->planner->nextFor($task)
            : null);
    }
}
