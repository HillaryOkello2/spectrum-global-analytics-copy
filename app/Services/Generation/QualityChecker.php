<?php

namespace App\Services\Generation;

use App\Models\Component;

/**
 * The checks a script can make, made by a script.
 *
 * Everything here was previously asked of the model in the prompt, and the
 * client's test run shows how that goes: chapters were told to carry three to
 * nine tables and came back with between zero and three. A rule a model is
 * asked to follow is a rule it follows most of the time; a rule a script
 * checks is a rule.
 *
 * None of these fail a document on their own. They produce a list of what is
 * wrong, which becomes a targeted fix request — never a full rewrite.
 */
class QualityChecker
{
    /**
     * The brand. The client's own prompt library was written for a different
     * company and the conversion is textual, so a stray original name is a
     * live risk on every document.
     */
    private const WRONG_BRAND = 'Saturn Global Analytics';

    /**
     * Markers the model is told to write when it could not confirm
     * something. They are legitimate in a draft and unacceptable in a
     * delivered document, so they are cleared automatically and then counted.
     */
    public const UNRESOLVED_MARKERS = ['[UNVERIFIED]', '[VERIFY]', '[VERIFY LAW]'];

    /**
     * Markers that are meant to survive. A crisis simulation is fiction on
     * purpose and says so; stripping these would make invented figures read
     * as real ones.
     */
    public const PERMANENT_MARKERS = [
        '[SIMULATED]', '[ANALYST JUDGMENT]', '[ANALYST CALCULATION]', '[ANALYST ESTIMATE]',
    ];

    public function __construct(private readonly DocumentFormatter $formatter) {}

    /**
     * @return array<int, string> Everything wrong with the document, in plain words.
     */
    public function check(string $body, Component $component): array
    {
        $rules = $component->quality_rules ?? [];

        return array_values(array_filter([
            ...$this->lengthProblems($body, $rules),
            ...$this->tableProblems($body, $rules),
            ...$this->missingSections($body, $rules),
            ...$this->brandProblems($body),
            ...$this->leakProblems($body),
            ...$this->citationProblems($body),
            ...$this->repetitionProblems($body),
        ]));
    }

    /**
     * Markers the model left behind that have to be resolved before anyone
     * can approve the document.
     *
     * @return array<int, string>
     */
    public function unresolvedMarkers(string $body): array
    {
        $found = [];

        foreach (self::UNRESOLVED_MARKERS as $marker) {
            $count = substr_count($body, $marker);

            if ($count > 0) {
                $found[] = "{$count} × {$marker}";
            }
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<int, string>
     */
    private function lengthProblems(string $body, array $rules): array
    {
        $words = str_word_count(strip_tags($body));
        $min = (int) ($rules['min_words'] ?? 0);
        $max = (int) ($rules['max_words'] ?? 0);

        if ($min > 0 && $words < $min) {
            return ["The document is {$words} words; this product calls for at least {$min}."];
        }

        if ($max > 0 && $words > $max) {
            return ["The document is {$words} words; this product allows at most {$max}."];
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<int, string>
     */
    private function tableProblems(string $body, array $rules): array
    {
        $required = (int) ($rules['min_tables'] ?? 0);

        if ($required < 1) {
            return [];
        }

        $tables = $this->countTables($body);

        return $tables < $required
            ? ["The document has {$tables} tables; this product calls for at least {$required}."]
            : [];
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<int, string>
     */
    private function missingSections(string $body, array $rules): array
    {
        $problems = [];

        foreach ((array) ($rules['must_contain'] ?? []) as $phrase) {
            if (stripos($body, (string) $phrase) === false) {
                $problems[] = "The document does not mention \"{$phrase}\", which this product requires.";
            }
        }

        return $problems;
    }

    /**
     * @return array<int, string>
     */
    private function brandProblems(string $body): array
    {
        return stripos($body, self::WRONG_BRAND) !== false
            ? ['The document names '.self::WRONG_BRAND.'. Every mention must read Spectrum Global Analytics.']
            : [];
    }

    /**
     * @return array<int, string>
     */
    private function leakProblems(string $body): array
    {
        $leaked = $this->formatter->processWordsIn($body);

        return $leaked === []
            ? []
            : ['Working-paper text reached the document: '.implode(', ', $leaked).'.'];
    }

    /**
     * Every [n] marker should have a numbered source behind it.
     *
     * @return array<int, string>
     */
    private function citationProblems(string $body): array
    {
        preg_match_all('/\[(\d{1,3})\]/', $body, $matches);

        $cited = array_unique($matches[1] ?? []);

        if ($cited === []) {
            return [];
        }

        $orphans = array_filter(
            $cited,
            fn (string $n) => ! preg_match('/^\s*(?:\[)?'.$n.'(?:\])?[.)]\s+\S/m', $body),
        );

        return $orphans === []
            ? []
            : ['Citation markers with no matching source: ['.implode('], [', $orphans).'].'];
    }

    /**
     * A paragraph repeated across chapters is the usual sign that the model
     * lost track of what it had already written.
     *
     * @return array<int, string>
     */
    private function repetitionProblems(string $body): array
    {
        $paragraphs = collect(preg_split('/\n{2,}/', $body) ?: [])
            ->map(fn (string $p) => trim($p))
            // Long enough that a repeat cannot be a heading or a table row.
            ->filter(fn (string $p) => str_word_count($p) >= 40);

        $repeated = $paragraphs->duplicates();

        return $repeated->isEmpty()
            ? []
            : [$repeated->count().' paragraph(s) appear more than once in the document.'];
    }

    private function countTables(string $body): int
    {
        // A Markdown table is a header row followed by a divider row.
        preg_match_all('/^\s*\|.+\|\s*\n\s*\|[\s:|-]+\|\s*$/m', $body, $matches);

        return count($matches[0] ?? []);
    }
}
