<?php

use App\Services\Generation\DocumentFormatter;

/**
 * Each of these was measured against the real portal parser and PDF renderer
 * on a finished book. They are not style preferences — leaving any one out
 * broke something a subscriber could see.
 */
function formatter(): DocumentFormatter
{
    return new DocumentFormatter;
}

it('drops the document title the portal already prints', function (): void {
    $markdown = "# The Architecture of Monetary Coercion\n\n## Overview\n\nThe body.";

    expect(formatter()->format($markdown))->toBe("## Overview\n\nThe body.");
});

it('keeps a heading that is not the title', function (): void {
    $markdown = "## Overview\n\nThe body.\n\n# PART II: ANALYSIS\n\nMore.";

    // Only the first level-one heading is the duplicated cover title; a real
    // part banner later in a book must survive.
    expect(formatter()->format($markdown))->toContain('# PART II: ANALYSIS');
});

it('strips the numbers that make the parser invent a banner', function (): void {
    $markdown = "## 1. Overall Assessment\n\nText.\n\n### 2.3 Secondary Themes\n\nMore.";

    // A numbered heading makes the portal insert a false
    // "PART I: ABSTRACT PAPER" banner into a document that has no such part.
    expect(formatter()->format($markdown))
        ->toContain('## Overall Assessment')
        ->toContain('### Secondary Themes')
        ->not->toContain('## 1.')
        ->not->toContain('2.3');
});

it('leaves a chapter heading reading as prose', function (): void {
    expect(formatter()->unnumberHeadings('## Chapter Three: Capital Clearing'))
        ->toBe('## Chapter Three: Capital Clearing');
});

it('turns citations into text the PDF can print', function (): void {
    $markdown = 'See [IMF World Economic Outlook, October 2026](https://imf.org/weo-2026) for the figure.';

    // The portal's PDF renderer prints the Markdown syntax literally, so
    // every citation in a 165-page book arrives as visible brackets.
    expect(formatter()->format($markdown))
        ->toBe('See IMF World Economic Outlook, October 2026. https://imf.org/weo-2026 for the figure.');
});

it('shortens an address that would run off the page', function (): void {
    $long = 'https://example.org/'.str_repeat('a', 120);

    $formatted = formatter()->flattenLinks("[Source]({$long})");

    expect(strlen($formatted))->toBeLessThan(90)
        ->and($formatted)->toEndWith('…');
});

it('prints a bare address once, not twice', function (): void {
    $url = 'https://bis.org/quarterly';

    expect(formatter()->flattenLinks("[{$url}]({$url})"))->toBe($url);
});

it('removes the empty structural headings', function (): void {
    $markdown = "# Front Matter\n\n## Preface\n\nText.\n\n# Back Matter\n\n## Glossary\n\nTerms.";

    expect(formatter()->format($markdown))
        ->not->toContain('Front Matter')
        ->not->toContain('Back Matter')
        ->toContain('## Preface')
        ->toContain('## Glossary');
});

it('finds the working-paper words that must never reach a reader', function (): void {
    // Both of these reached the reader in the client's own test run.
    $leaked = "The chapter text.\n\nCONTINUITY LEDGER\n\nEstablished: the clearing thesis.";

    expect(formatter()->processWordsIn($leaked))->toContain('CONTINUITY LEDGER')
        ->and(formatter()->processWordsIn('A clean chapter.'))->toBe([]);
});

it('leaves a clean document alone', function (): void {
    $markdown = "## Overview\n\nA paragraph.\n\n| Year | Share |\n|---|---|\n| 2026 | 41% |";

    expect(formatter()->format($markdown))->toBe($markdown);
});

/**
 * A book cites sources in the language they were published in, and those
 * URLs carry Arabic, Chinese and Cyrillic characters. Cutting one at a byte
 * offset splits a character, and MySQL then rejects the whole insert —
 * "Incorrect string value" — so a hundred thousand words are lost at the
 * final stage over one broken URL.
 */
it('shortens a long URL without splitting a character', function (): void {
    $url = 'https://example.org/'.str_repeat('سياسة', 40);

    $flattened = app(DocumentFormatter::class)->flattenLinks("[source]({$url})");

    expect(mb_check_encoding($flattened, 'UTF-8'))->toBeTrue();
});

it('drops a broken character rather than losing the document', function (): void {
    // A two-byte character cut in half, exactly as the failing insert had it.
    $broken = "The finding holds.\n\n\xD9\n\nسياسة الطاقة";

    $text = app(DocumentFormatter::class)->storable($broken);

    expect(mb_check_encoding($text, 'UTF-8'))->toBeTrue()
        ->and($text)->toContain('The finding holds.')
        ->and($text)->toContain('سياسة الطاقة');
});

it('leaves text that is already valid exactly as it was', function (): void {
    $text = "# Chapter 7\n\nسياسة الطاقة في الخليج — 政策 — политика.";

    expect(app(DocumentFormatter::class)->storable($text))->toBe($text);
});
