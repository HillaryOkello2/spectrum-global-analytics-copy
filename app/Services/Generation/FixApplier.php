<?php

namespace App\Services\Generation;

use App\Enums\StageKey;
use App\Models\AuditFix;
use App\Models\GenerationStage;
use Illuminate\Support\Collection;

/**
 * Applies the audit's corrections to the text, and records what happened to
 * every one of them.
 *
 * This is what replaces the rewrite. Today a RED LIGHT verdict sends the
 * whole document back to be written again — affordable for a daily brief,
 * impossible for a 165-page book, and in both cases it throws away every
 * correct page to fix one wrong figure.
 *
 * The rule that makes it safe: a fix is applied only when its quoted text
 * appears **exactly once** in the target. Zero means the audit quoted
 * something that is not there; two or more means the replacement would land
 * somewhere nobody chose. Either way the fix is recorded as skipped with its
 * reason and shown to the proofreader — because a correction that silently
 * did not happen is a known error shipped as though it had been fixed.
 *
 * Corrections are written to `final_output`. The model's own text stays in
 * `output`, so a proofreader can see what was changed and a wrong fix can be
 * undone without regenerating anything.
 */
class FixApplier
{
    /**
     * @param  array<int, array{target: string, find: string, replace: string, reason: ?string, priority: ?int}>  $fixes
     * @return Collection<int, AuditFix>
     */
    public function apply(GenerationStage $audit, array $fixes): Collection
    {
        $targets = $this->targetsFor($audit);
        $texts = [];
        $records = collect();

        foreach ($fixes as $fix) {
            $target = $targets[$this->normalise($fix['target'])] ?? null;

            if ($target === null) {
                $records->push($this->record($audit, null, $fix, AuditFix::SKIP_UNKNOWN_TARGET));

                continue;
            }

            $key = $target->id;
            $texts[$key] ??= $target->readerText();

            $records->push($this->applyTo($audit, $target, $fix, $texts[$key]));
        }

        // Written once per stage, after every fix for it has been considered.
        foreach ($texts as $stageId => $text) {
            $stage = $targets ? collect($targets)->firstWhere('id', $stageId) : null;

            if ($stage !== null && $text !== $stage->readerText()) {
                $stage->update(['final_output' => $text]);
            }
        }

        return $records;
    }

    /**
     * @param  array{target: string, find: string, replace: string, reason: ?string, priority: ?int}  $fix
     */
    private function applyTo(GenerationStage $audit, GenerationStage $target, array $fix, string &$text): AuditFix
    {
        if ($fix['find'] === $fix['replace']) {
            return $this->record($audit, $target, $fix, AuditFix::SKIP_NO_CHANGE);
        }

        $occurrences = substr_count($text, $fix['find']);

        if ($occurrences === 0) {
            return $this->record($audit, $target, $fix, AuditFix::SKIP_NOT_FOUND);
        }

        if ($occurrences > 1) {
            // Replacing all of them would change passages the audit never
            // read; replacing the first would be a guess.
            return $this->record($audit, $target, $fix, AuditFix::SKIP_AMBIGUOUS);
        }

        $text = str_replace($fix['find'], $fix['replace'], $text);

        return $this->record($audit, $target, $fix, null);
    }

    /**
     * @param  array{target: string, find: string, replace: string, reason: ?string, priority: ?int}  $fix
     */
    private function record(GenerationStage $audit, ?GenerationStage $target, array $fix, ?string $skipReason): AuditFix
    {
        return AuditFix::create([
            'generation_stage_id' => $audit->id,
            'target_stage_id' => $target?->id,
            'target' => $fix['target'],
            'find' => $fix['find'],
            'replace' => $fix['replace'],
            'reason' => $fix['reason'],
            'status' => $skipReason === null ? AuditFix::STATUS_APPLIED : AuditFix::STATUS_SKIPPED,
            'skip_reason' => $skipReason,
            'priority' => $fix['priority'],
        ]);
    }

    /**
     * The stages a fix can name, keyed by the names an audit uses for them.
     *
     * @return array<string, GenerationStage>
     */
    private function targetsFor(GenerationStage $audit): array
    {
        $targets = [];

        foreach ($audit->task->stages as $stage) {
            if (! $stage->key->isReaderText() || ! $stage->isDone()) {
                continue;
            }

            // "chapter-3", "part-2", "matter", "draft" — and the bare number
            // for a book, which is how an audit usually refers to a chapter.
            $targets[$stage->key->value.'-'.$stage->sequence] = $stage;
            $targets[$stage->key->value] ??= $stage;

            if ($stage->key === StageKey::Chapter) {
                $targets[(string) $stage->sequence] = $stage;
            }

            if ($stage->key === StageKey::Part) {
                // Parts are lettered in the prompts and numbered in the plan.
                $targets['part-'.strtolower(chr(64 + $stage->sequence))] = $stage;
            }
        }

        // A single-draft document: let a fix say "document" and mean it.
        if (count($targets) > 0 && ! isset($targets['document'])) {
            $single = collect($targets)->unique('id');
            if ($single->count() === 1) {
                $targets['document'] = $single->first();
            }
        }

        return $targets;
    }

    private function normalise(string $target): string
    {
        return strtolower(trim(str_replace([' ', '_'], '-', $target)));
    }
}
