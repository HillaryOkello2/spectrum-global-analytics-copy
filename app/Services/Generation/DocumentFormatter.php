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

    public function format(string $markdown): string
    {
        $text = $this->stripCover($markdown);
        $text = $this->unnumberHeadings($text);
        $text = $this->removeMatterHeadings($text);
        $text = $this->flattenLinks($text);

        return trim($this->collapseBlankLines($text));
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

    private function shorten(string $url): string
    {
        return strlen($url) <= self::MAX_VISIBLE_URL
            ? $url
            : substr($url, 0, self::MAX_VISIBLE_URL - 1).'…';
    }

    private function collapseBlankLines(string $markdown): string
    {
        return preg_replace("/\n{3,}/", "\n\n", $markdown) ?? $markdown;
    }
}
