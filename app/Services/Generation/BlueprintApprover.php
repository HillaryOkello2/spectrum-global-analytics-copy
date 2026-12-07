<?php

namespace App\Services\Generation;

use App\Models\GenerationStage;

/**
 * Checks a book's plan before fourteen chapters are built on it.
 *
 * The client asked for a pipeline with no human in it until proofreading, so
 * nobody reads the blueprint. That makes this the only gate between a bad
 * plan and about $40 of chapters written to it — and a plan that is wrong is
 * wrong in every chapter, not in one.
 *
 * What it checks is deliberately structural. Whether the argument is any good
 * is not something a script can judge; whether there are chapters, whether
 * each has a claim and evidence, whether the scenarios' probabilities add up
 * and whether there are sources to work from all are.
 *
 * Invalid JSON counts as a failed check rather than an error. The model was
 * asked for a machine-readable plan; if it did not produce one, the plan
 * cannot be acted on, and the right response is the same either way — ask
 * for it again.
 */
class BlueprintApprover
{
    public const MIN_CHAPTERS = 12;

    public const MAX_CHAPTERS = 16;

    public const MIN_SOURCES = 25;

    /**
     * Probabilities are written by a model and rounded by a human
     * convention; 99% and 101% are the same plan as 100%.
     */
    private const PROBABILITY_TOLERANCE = 1.0;

    /**
     * @return array{approved: bool, problems: array<int, string>, chapters: int, data: ?array<string, mixed>}
     */
    public function check(GenerationStage $blueprint): array
    {
        $data = $this->extract((string) $blueprint->readerText());

        if ($data === null) {
            return [
                'approved' => false,
                'problems' => ['The blueprint did not include a readable BLUEPRINT DATA block.'],
                'chapters' => 0,
                'data' => null,
            ];
        }

        $chapters = is_array($data['chapters'] ?? null) ? $data['chapters'] : [];

        $problems = [
            ...$this->chapterProblems($chapters),
            ...$this->scenarioProblems($data),
            ...$this->sourceProblems($data),
        ];

        return [
            'approved' => $problems === [],
            'problems' => $problems,
            'chapters' => count($chapters),
            'data' => $data,
        ];
    }

    /**
     * What to send back when a check fails. Named rather than described, so
     * the second attempt fixes the thing that was wrong.
     *
     * @param  array<int, string>  $problems
     */
    public function revisionRequest(array $problems): string
    {
        return "REVISE: \n- ".implode("\n- ", $problems);
    }

    /**
     * @param  array<int, mixed>  $chapters
     * @return array<int, string>
     */
    private function chapterProblems(array $chapters): array
    {
        $count = count($chapters);

        if ($count < self::MIN_CHAPTERS || $count > self::MAX_CHAPTERS) {
            return [sprintf(
                'The plan has %d chapters; a book needs between %d and %d.',
                $count, self::MIN_CHAPTERS, self::MAX_CHAPTERS,
            )];
        }

        $problems = [];

        foreach ($chapters as $index => $chapter) {
            $number = $index + 1;

            if (! is_array($chapter)) {
                $problems[] = "Chapter {$number} is not described at all.";

                continue;
            }

            // Each of these is something a chapter cannot be written without.
            foreach (['title', 'claim', 'evidence', 'decision_lens', 'word_target'] as $field) {
                if (blank($chapter[$field] ?? null)) {
                    $problems[] = "Chapter {$number} has no {$field}.";
                }
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    private function scenarioProblems(array $data): array
    {
        $scenarios = is_array($data['scenarios'] ?? null) ? $data['scenarios'] : [];

        if ($scenarios === []) {
            return ['The plan has no scenarios.'];
        }

        $problems = [];
        $total = 0.0;

        foreach ($scenarios as $index => $scenario) {
            $total += (float) ($scenario['probability'] ?? 0);

            if (blank($scenario['test'] ?? null)) {
                // A scenario with no test is a prediction nobody can ever be
                // shown to have got wrong.
                $problems[] = 'Scenario '.($index + 1).' has no test that would confirm or refute it.';
            }
        }

        if (abs($total - 100.0) > self::PROBABILITY_TOLERANCE) {
            $problems[] = sprintf('The scenario probabilities total %.1f%%, not 100%%.', $total);
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    private function sourceProblems(array $data): array
    {
        $sources = is_array($data['sources'] ?? null) ? $data['sources'] : [];

        if (count($sources) < self::MIN_SOURCES) {
            return [sprintf(
                'The plan lists %d sources; a book needs at least %d.',
                count($sources), self::MIN_SOURCES,
            )];
        }

        $incomplete = collect($sources)->filter(
            fn ($source) => ! is_array($source) || blank($source['url'] ?? null) || blank($source['date'] ?? null)
        )->count();

        return $incomplete > 0
            ? ["{$incomplete} source(s) are missing a date or an address."]
            : [];
    }

    /**
     * The machine-readable plan, out of a reply that is mostly prose.
     *
     * @return array<string, mixed>|null
     */
    private function extract(string $text): ?array
    {
        if (preg_match_all('/```(?:json)?\s*(\{.*?\})\s*```/s', $text, $matches) && $matches[1] !== []) {
            foreach (array_reverse($matches[1]) as $candidate) {
                $decoded = json_decode($candidate, true);

                if (is_array($decoded) && isset($decoded['chapters'])) {
                    return $decoded;
                }
            }
        }

        return null;
    }
}
