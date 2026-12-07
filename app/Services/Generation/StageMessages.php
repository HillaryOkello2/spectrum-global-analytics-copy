<?php

namespace App\Services\Generation;

use App\Enums\StageKey;
use App\Models\GenerationStage;
use Illuminate\Support\Collection;

/**
 * What each kind of stage actually says to the model.
 *
 * Two shapes, and the difference matters more than it looks.
 *
 * A **part** resumes a conversation: the white paper's section B only makes
 * sense after section A, and the model is shown its own earlier output and
 * asked to continue. The conversation is rebuilt from the saved stages every
 * time rather than held open, which means a part written after a crash is
 * identical to one written straight through — the client's own recovery
 * instruction, and the only version that can be resumed at all.
 *
 * A **chapter** does the opposite: every chapter starts a new conversation,
 * carrying the approved blueprint and the earlier chapters' ledgers but not
 * their text. One conversation for a whole book reached 968,596 tokens in the
 * client's test run and was compacted during chapter 13, after which the
 * closing matter no longer had the earlier chapters to work from. A summary
 * written on purpose beats a summary imposed by a context limit.
 */
class StageMessages
{
    /**
     * The model's sign that a part is finished and it is ready for the next.
     */
    private const NEXT_PART = 'CONTINUE';

    /**
     * How much of the previous chapter the next one is shown, in words. The
     * ledger carries the substance; this only stops a chapter opening in a
     * voice that does not follow from the sentence before it.
     */
    private const TAIL_WORDS = 1000;

    /**
     * @return array<int, array{role: string, content: mixed}>
     */
    public function for(GenerationStage $stage, string $prompt): array
    {
        return match ($stage->key) {
            StageKey::Draft, StageKey::Intake => [$this->user($prompt)],
            StageKey::Part => $this->forPart($stage, $prompt),
            StageKey::Blueprint => $this->forBlueprint($stage, $prompt),
            StageKey::Chapter => $this->forChapter($stage, $prompt),
            StageKey::Matter => $this->forMatter($stage, $prompt),
            default => [$this->user($prompt)],
        };
    }

    /**
     * Part A opens the conversation; B and C are shown the parts already
     * written and asked to continue.
     *
     * @return array<int, array{role: string, content: mixed}>
     */
    private function forPart(GenerationStage $stage, string $prompt): array
    {
        $messages = [$this->user($prompt)];

        foreach ($this->earlier($stage, StageKey::Part) as $part) {
            $messages[] = $this->assistant($part->readerText());
            $messages[] = $this->user(self::NEXT_PART);
        }

        return $messages;
    }

    /**
     * The blueprint answers the intake, in the same conversation.
     *
     * @return array<int, array{role: string, content: mixed}>
     */
    private function forBlueprint(GenerationStage $stage, string $prompt): array
    {
        $intake = $stage->task->stages()->ofKind(StageKey::Intake)->first();

        if ($intake === null || trim((string) $intake->output) === '') {
            return [$this->user($prompt)];
        }

        return [
            $this->user($prompt),
            $this->assistant($intake->output),
            $this->user('START'),
        ];
    }

    /**
     * A fresh conversation: the prompt, the approved blueprint, every earlier
     * ledger in order, the tail of the chapter before, and the instruction.
     *
     * @return array<int, array{role: string, content: mixed}>
     */
    private function forChapter(GenerationStage $stage, string $prompt): array
    {
        $earlier = $this->earlier($stage, StageKey::Chapter);

        $context = [$prompt, $this->blueprintOf($stage)];

        foreach ($earlier as $chapter) {
            if (filled($chapter->ledger)) {
                $context[] = "CONTINUITY LEDGER — CHAPTER {$chapter->sequence}\n\n{$chapter->ledger}";
            }
        }

        if (($previous = $earlier->last()) !== null) {
            $context[] = "The closing passage of chapter {$previous->sequence}, for continuity of voice:\n\n"
                .$this->tail($previous->readerText());
        }

        $context[] = "WRITE CH {$stage->sequence}";

        return [$this->user($this->join($context))];
    }

    /**
     * Front and back matter, written last, with every chapter in hand.
     *
     * @return array<int, array{role: string, content: mixed}>
     */
    private function forMatter(GenerationStage $stage, string $prompt): array
    {
        $chapters = $this->earlier($stage, StageKey::Chapter);

        $context = [$prompt, $this->blueprintOf($stage)];

        foreach ($chapters as $chapter) {
            $context[] = "CHAPTER {$chapter->sequence}\n\n".$chapter->readerText();
        }

        $context[] = 'MATTER';

        return [$this->user($this->join($context))];
    }

    private function blueprintOf(GenerationStage $stage): string
    {
        $blueprint = $stage->task->stages()->ofKind(StageKey::Blueprint)->first();

        return "THE APPROVED BLUEPRINT\n\n".(string) ($blueprint?->readerText() ?? '');
    }

    /**
     * Finished stages of one kind that come before this one.
     *
     * @return Collection<int, GenerationStage>
     */
    private function earlier(GenerationStage $stage, StageKey $key)
    {
        return $stage->task->stages()
            ->ofKind($key)
            ->where('sequence', '<', $stage->sequence)
            ->orderBy('sequence')
            ->get()
            ->filter(fn (GenerationStage $s) => $s->isDone())
            ->values();
    }

    private function tail(string $text): string
    {
        $words = preg_split('/\s+/', trim($text)) ?: [];

        return count($words) <= self::TAIL_WORDS
            ? $text
            : '…'.implode(' ', array_slice($words, -self::TAIL_WORDS));
    }

    /**
     * @param  array<int, string>  $parts
     */
    private function join(array $parts): string
    {
        return implode("\n\n---\n\n", array_filter($parts, fn (string $p) => trim($p) !== ''));
    }

    /**
     * @return array{role: string, content: string}
     */
    private function user(string $content): array
    {
        return ['role' => 'user', 'content' => $content];
    }

    /**
     * @return array{role: string, content: string}
     */
    private function assistant(string $content): array
    {
        return ['role' => 'assistant', 'content' => $content];
    }
}
