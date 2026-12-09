<?php

namespace App\Services\Generation;

/**
 * The rules that keep the existing portal working unchanged.
 *
 * Every one of these was measured against the real frontend parser and PDF
 * component on a finished 165-page book, and each exists because leaving it
 * out broke something visible to a subscriber. They are applied by script
 * after the model has finished, never asked of the model — a rule the model
 * is asked to follow is a rule it follows most of the time.
 */
class DocumentFormatter
{
    /**
     * Longest address shown in the text. The full one is kept on the stage
     * row; a longer one runs off the side of the PDF page.
     */
    private const MAX_VISIBLE_URL = 70;

    /**
     * Words that belong to the machinery, not the document. Finding one in
     * reader text means a working paper leaked — which happened in the
     * client's own test run, where "Blueprint" and audit notes reached the
     * reader.
     */
    public const PROCESS_WORDS = [
        'CONTINUITY LEDGER',
        'AUDIT REPORT (NOT FOR PUBLICATION)',
        'Awaiting your command',
        'WRITE CH',
        'STAGE 0 READY',
        'BLUEPRINT DATA',
    ];

    /**
     * Split a reply into the parts that have different destinations.
     *
     * The prompts ask the model to append a public abstract and, after it,
     * an audit report headed "NOT FOR PUBLICATION". Both arrive inside the
     * same text as the document. The abstract belongs on the product, the
     * audit report belongs nowhere a subscriber can reach, and neither
     * belongs in the body — the first live run published the audit report's
     * heading straight into the essay.
     *
     * @return array{body: string, abstract: ?string, auditReport: ?string}
     */
    public function split(string $markdown): array
    {
        $auditReport = null;
        $abstract = null;

        // Everything from the audit heading to the end is the working paper.
        if (preg_match('/^#{0,6}\s*AUDIT REPORT \(NOT FOR PUBLICATION\).*$/mi', $markdown, $m, PREG_OFFSET_CAPTURE)) {
            $at = $m[0][1];
            $auditReport = trim(substr($markdown, $at));
            $markdown = rtrim(substr($markdown, 0, $at));
        }

        // The abstract runs from its own heading to the next heading.
        if (preg_match('/^#{0,6}\s*PUBLIC ABSTRACT[^\n]*$/mi', $markdown, $m, PREG_OFFSET_CAPTURE)) {
            $at = $m[0][1];
            $after = substr($markdown, $at + strlen($m[0][0]));
            $end = preg_match('/^#{1,6}\s+\S/m', $after, $next, PREG_OFFSET_CAPTURE)
                ? $next[0][1]
                : strlen($after);

            $abstract = trim(substr($after, 0, $end)) ?: null;
            $markdown = rtrim(substr($markdown, 0, $at))."\n\n".ltrim(substr($after, $end));
        }

        return [
            // All three are stored, so all three have to be storable.
            'body' => $this->format($markdown),
            'abstract' => $abstract === null ? null : $this->storable($abstract),
            'auditReport' => $auditReport === null ? null : $this->storable($auditReport),
        ];
    }

    public function format(string $markdown): string
    {
        $text = $this->stripCover($markdown);
        $text = $this->unnumberHeadings($text);
        $text = $this->removeMatterHeadings($text);
        $text = $this->flattenLinks($text);

        return $this->storable(trim($this->collapseBlankLines($text)));
    }

    /**
     * Text the database will accept.
     *
     * One broken byte sequence anywhere in a hundred thousand words makes
     * the entire insert fail, so the document is lost at the last step
     * rather than the bad character being dropped. Where the break came
     * from matters less than that it never reaches the insert: a model can
     * emit a truncated character mid-stream just as a careless substr can
     * make one.
     *
     * Dropping the broken bytes is deliberate: the alternative is losing
     * the document.
     */
    public function storable(string $text): string
    {
        return mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }

    /**
     * Drop the document's own title block.
     *
     * The portal prints its own cover from the product record, so a leading
     * `#` title appears twice — once from the portal and once from the body.
     */
    public function stripCover(string $markdown): string
    {
        $lines = preg_split('/\R/', $markdown) ?: [];
        $out = [];
        $seenContent = false;

        foreach ($lines as $line) {
            if (! $seenContent && preg_match('/^#\s+\S/', $line)) {
                // The first level-one heading is the title the portal already
                // prints. Everything after it stands.
                $seenContent = true;

                continue;
            }

            if (trim($line) !== '') {
                $seenContent = true;
            }

            $out[] = $line;
        }

        return implode("\n", $out);
    }

    /**
     * Take the numbers off section headings.
     *
     * `## 1. Overall Assessment` makes the portal's parser insert a
     * "PART I: ABSTRACT PAPER" banner that belongs to a different document
     * shape entirely. `## Overall Assessment` does not.
     *
     * Chapter headings keep their word — "Chapter Three: …" is prose, not a
     * number the parser reads.
     */
    public function unnumberHeadings(string $markdown): string
    {
        return preg_replace_callback(
            '/^(#{2,6})\s+(\d+(?:\.\d+)*)[.)]?\s+(.+)$/m',
            fn (array $m) => $m[1].' '.$m[3],
            $markdown,
        ) ?? $markdown;
    }

    /**
     * Remove the structural headings that have no content of their own.
     *
     * In the test run these rendered as empty sections in the contents list.
     * The ordering they implied is applied by the assembler instead.
     */
    public function removeMatterHeadings(string $markdown): string
    {
        return preg_replace('/^#\s+(Front|Back)\s+Matter\s*$/mi', '', $markdown) ?? $markdown;
    }

    /**
     * Turn Markdown links into plain text.
     *
     * The portal's PDF renderer prints `[text](url)` literally, so every
     * citation in a 165-page book arrives as visible syntax. Plain text
     * reads correctly in both the web view and the PDF.
     */
    public function flattenLinks(string $markdown): string
    {
        return preg_replace_callback(
            '/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/',
            function (array $m): string {
                $label = trim($m[1]);
                $url = $this->shorten($m[2]);

                // A link whose text is already the address needs printing once.
                return $label === $m[2] ? $url : "{$label}. {$url}";
            },
            $markdown,
        ) ?? $markdown;
    }

    /**
     * Any process word still present in text meant for a reader.
     *
     * @return array<int, string>
     */
    public function processWordsIn(string $markdown): array
    {
        return array_values(array_filter(
            self::PROCESS_WORDS,
            fn (string $word) => stripos($markdown, $word) !== false,
        ));
    }

    /**
     * Counted in characters, not bytes.
     *
     * A source cited in Arabic, Chinese or Russian can carry those
     * characters in the URL itself, and cutting at a byte offset splits one
     * in half. MySQL then rejects the whole document — not the URL, the
     * document — with "Incorrect string value", at the last stage of a book
     * that took two days to write.
     */
    private function shorten(string $url): string
    {
        return mb_strlen($url) <= self::MAX_VISIBLE_URL
            ? $url
            : mb_substr($url, 0, self::MAX_VISIBLE_URL - 1).'…';
    }

    private function collapseBlankLines(string $markdown): string
    {
        return preg_replace("/\n{3,}/", "\n\n", $markdown) ?? $markdown;
    }
}
