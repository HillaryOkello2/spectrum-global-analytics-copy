<?php

namespace App\Services\Generation;

/**
 * Pulls the corrections out of an audit report.
 *
 * The audit writes prose for a human and, at the end, a fenced JSON list of
 * exact find-and-replace pairs for a script. The client's test run produced
 * 397 of them for one book. This reads that list.
 *
 * It is written to be forgiving about the wrapper and strict about the
 * contents. Models fence JSON in several ways and sometimes write a sentence
 * after it, none of which should cost a book its corrections; but a fix
 * missing its `find` or `replace` is not a fix, and inventing a default for
 * either would silently edit a document in a way nobody asked for.
 */
class AuditFixParser
{
    /**
     * @return array<int, array{target: string, find: string, replace: string, reason: ?string, priority: ?int}>
     */
    public function parse(string $report): array
    {
        $json = $this->extractJson($report);

        if ($json === null) {
            return [];
        }

        $decoded = json_decode($json, true);

        if (! is_array($decoded)) {
            return [];
        }

        $fixes = [];

        foreach ($decoded as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $find = $entry['find'] ?? null;
            $replace = $entry['replace'] ?? null;

            // A fix without both halves cannot be applied, and guessing one
            // would edit the document in a way the audit never asked for.
            if (! is_string($find) || $find === '' || ! is_string($replace)) {
                continue;
            }

            $fixes[] = [
                'target' => (string) ($entry['target'] ?? 'document'),
                'find' => $find,
                'replace' => $replace,
                'reason' => isset($entry['reason']) ? (string) $entry['reason'] : null,
                'priority' => isset($entry['priority']) ? (int) $entry['priority'] : null,
            ];
        }

        return $fixes;
    }

    /**
     * Whether the report carried a fix list at all.
     *
     * An empty list and a missing list mean opposite things: the first is an
     * audit that found nothing to correct, the second is an audit whose
     * output we failed to read. The caller asks once more for the JSON before
     * treating the second as a failure.
     */
    public function hasFixList(string $report): bool
    {
        return $this->extractJson($report) !== null;
    }

    /**
     * The last JSON array in the report.
     *
     * The last, because the audit's prose quotes the format it is about to
     * use, and an earlier example would otherwise be read as the real list.
     */
    private function extractJson(string $report): ?string
    {
        // A fenced block, with or without a language tag.
        if (preg_match_all('/```(?:json)?\s*(\[.*?\])\s*```/s', $report, $matches) && $matches[1] !== []) {
            return end($matches[1]);
        }

        // Unfenced: the last bracketed array that parses.
        if (preg_match_all('/\[\s*\{.*?\}\s*\]/s', $report, $matches) && $matches[0] !== []) {
            foreach (array_reverse($matches[0]) as $candidate) {
                if (is_array(json_decode($candidate, true))) {
                    return $candidate;
                }
            }
        }

        return null;
    }
}
