<?php

use App\Enums\StageKey;
use App\Enums\Workflow;
use App\Models\AuditFix;
use App\Models\Component;
use App\Models\GenerationStage;
use App\Models\GenerationTask;
use App\Models\Topic;
use App\Services\Generation\AuditFixParser;
use App\Services\Generation\FixApplier;
use App\Services\Generation\QualityChecker;

function parser(): AuditFixParser
{
    return new AuditFixParser;
}

function bookTask(): GenerationTask
{
    return GenerationTask::factory()->for(
        Topic::factory()->for(Component::factory()->longForm(Workflow::Book))
    )->create();
}

// ---------------------------------------------------------------- parsing

it('reads the fenced fix list out of an audit report', function (): void {
    $report = <<<'MD'
        ## Part 1 audit

        Eleven errors of fact or logic were found.

        ```json
        [
          {"target": "chapter-3", "find": "4.2% in 2025", "replace": "3.8% in 2025", "reason": "IMF WEO"},
          {"target": "chapter-4", "find": "the Riyadh accord", "replace": "the Jeddah accord", "priority": 1}
        ]
        ```
        MD;

    $fixes = parser()->parse($report);

    expect($fixes)->toHaveCount(2)
        ->and($fixes[0]['target'])->toBe('chapter-3')
        ->and($fixes[0]['reason'])->toBe('IMF WEO')
        ->and($fixes[1]['priority'])->toBe(1);
});

it('takes the real list, not the example the audit quoted first', function (): void {
    // Audits describe the format before using it.
    $report = <<<'MD'
        Return fixes like `[{"target": "chapter-1", "find": "x", "replace": "y"}]`.

        ```json
        [{"target": "chapter-9", "find": "the real one", "replace": "the correction"}]
        ```
        MD;

    expect(parser()->parse($report)[0]['target'])->toBe('chapter-9');
});

it('ignores a fix with no text to find', function (): void {
    // Guessing either half would edit the document in a way nobody asked for.
    $report = '```json
    [{"target": "draft", "replace": "something"}, {"target": "draft", "find": "a", "replace": "b"}]
    ```';

    expect(parser()->parse($report))->toHaveCount(1);
});

it('tells an audit that found nothing from one we could not read', function (): void {
    expect(parser()->hasFixList('```json'."\n".'[]'."\n".'```'))->toBeTrue()
        ->and(parser()->parse('```json'."\n".'[]'."\n".'```'))->toBe([])
        // No list at all: the audit's output was not understood, which is a
        // different problem and gets another attempt.
        ->and(parser()->hasFixList('The document is fine.'))->toBeFalse();
});

// ---------------------------------------------------------------- applying

it('applies a correction and keeps the original text', function (): void {
    $task = bookTask();
    $audit = GenerationStage::factory()->for($task, 'task')->create(['key' => StageKey::Audit]);
    $chapter = GenerationStage::factory()->for($task, 'task')->chapter(3)
        ->done('Growth reached 4.2% in 2025, the fastest in a decade.')->create();

    $records = app(FixApplier::class)->apply($audit, [[
        'target' => 'chapter-3', 'find' => '4.2% in 2025', 'replace' => '3.8% in 2025',
        'reason' => 'IMF WEO October 2026', 'priority' => 2,
    ]]);

    expect($records->first()->wasApplied())->toBeTrue()
        ->and($chapter->refresh()->readerText())->toBe('Growth reached 3.8% in 2025, the fastest in a decade.')
        // The model's own text survives, so a wrong correction can be undone
        // without regenerating a chapter.
        ->and($chapter->output)->toContain('4.2%');
});

it('refuses a correction whose text appears twice', function (): void {
    $task = bookTask();
    $audit = GenerationStage::factory()->for($task, 'task')->create(['key' => StageKey::Audit]);
    $chapter = GenerationStage::factory()->for($task, 'task')->chapter(1)
        ->done('Signatories to the accord met in June. Later the accord collapsed.')->create();

    $record = app(FixApplier::class)->apply($audit, [[
        'target' => 'chapter-1', 'find' => 'the accord', 'replace' => 'the Jeddah accord',
        'reason' => null, 'priority' => null,
    ]])->first();

    // Replacing both would change a passage the audit never read; replacing
    // one would be a guess.
    expect($record->wasApplied())->toBeFalse()
        ->and($record->skip_reason)->toBe(AuditFix::SKIP_AMBIGUOUS)
        ->and($chapter->refresh()->final_output)->toBeNull();
});

it('records a correction whose text is not there at all', function (): void {
    $task = bookTask();
    $audit = GenerationStage::factory()->for($task, 'task')->create(['key' => StageKey::Audit]);
    GenerationStage::factory()->for($task, 'task')->chapter(1)->done('The chapter text.')->create();

    $record = app(FixApplier::class)->apply($audit, [[
        'target' => 'chapter-1', 'find' => 'a sentence that was never written', 'replace' => 'x',
        'reason' => null, 'priority' => 1,
    ]])->first();

    // A correction that silently did not happen is a known error shipped as
    // though it had been fixed.
    expect($record->skip_reason)->toBe(AuditFix::SKIP_NOT_FOUND)
        ->and($record->priority)->toBe(1);
});

it('records a fix aimed at a stage the document does not have', function (): void {
    $task = bookTask();
    $audit = GenerationStage::factory()->for($task, 'task')->create(['key' => StageKey::Audit]);
    GenerationStage::factory()->for($task, 'task')->chapter(1)->done('Text.')->create();

    $record = app(FixApplier::class)->apply($audit, [[
        'target' => 'chapter-99', 'find' => 'Text.', 'replace' => 'Other.',
        'reason' => null, 'priority' => null,
    ]])->first();

    expect($record->skip_reason)->toBe(AuditFix::SKIP_UNKNOWN_TARGET);
});

it('applies several corrections to one chapter in one pass', function (): void {
    $task = bookTask();
    $audit = GenerationStage::factory()->for($task, 'task')->create(['key' => StageKey::Audit]);
    $chapter = GenerationStage::factory()->for($task, 'task')->chapter(2)
        ->done('Alpha, then Beta, then Gamma.')->create();

    app(FixApplier::class)->apply($audit, [
        ['target' => '2', 'find' => 'Alpha', 'replace' => 'Delta', 'reason' => null, 'priority' => null],
        ['target' => '2', 'find' => 'Gamma', 'replace' => 'Epsilon', 'reason' => null, 'priority' => null],
    ]);

    expect($chapter->refresh()->readerText())->toBe('Delta, then Beta, then Epsilon.');
});

it('skips a fix that would change nothing', function (): void {
    $task = bookTask();
    $audit = GenerationStage::factory()->for($task, 'task')->create(['key' => StageKey::Audit]);
    GenerationStage::factory()->for($task, 'task')->chapter(1)->done('The text.')->create();

    expect(app(FixApplier::class)->apply($audit, [[
        'target' => 'chapter-1', 'find' => 'The text.', 'replace' => 'The text.',
        'reason' => null, 'priority' => null,
    ]])->first()->skip_reason)->toBe(AuditFix::SKIP_NO_CHANGE);
});

// ---------------------------------------------------------------- checks

function checker(): QualityChecker
{
    return app(QualityChecker::class);
}

it('counts the tables the prompt asked for', function (): void {
    // Chapters told to carry three to nine tables came back with none.
    $component = Component::factory()->longForm()->create(['quality_rules' => ['min_tables' => 3]]);

    $oneTable = "Text.\n\n| Year | Share |\n|---|---|\n| 2026 | 41% |\n";

    expect(checker()->check($oneTable, $component))
        ->toContain('The document has 1 tables; this product calls for at least 3.');
});

it('measures the document against its word range', function (): void {
    $component = Component::factory()->longForm()->create([
        'quality_rules' => ['min_words' => 4050, 'max_words' => 4950],
    ]);

    expect(checker()->check('Far too short.', $component)[0])->toContain('at least 4050');
});

it('catches the other company name', function (): void {
    // The prompt library was written for a different firm and converted by
    // find-and-replace, so a stray original is a live risk on every document.
    $component = Component::factory()->longForm()->create();

    expect(checker()->check('Produced by Saturn Global Analytics.', $component)[0])
        ->toContain('Spectrum Global Analytics');
});

it('catches a working paper that reached the document', function (): void {
    $component = Component::factory()->longForm()->create();

    expect(checker()->check("Chapter text.\n\nCONTINUITY LEDGER\n\nEstablished: x.", $component)[0])
        ->toContain('Working-paper text');
});

it('catches a citation with no source behind it', function (): void {
    $component = Component::factory()->longForm()->create();

    $body = "The figure fell sharply [7].\n\n## Sources\n\n1. IMF. https://imf.org";

    expect(checker()->check($body, $component)[0])->toContain('[7]');
});

it('accepts a citation that has its source', function (): void {
    $component = Component::factory()->longForm()->create();

    $body = "The figure fell sharply [1].\n\n## Sources\n\n1. IMF World Economic Outlook. https://imf.org";

    expect(checker()->check($body, $component))->toBe([]);
});

it('catches a paragraph written twice', function (): void {
    $component = Component::factory()->longForm()->create();

    $paragraph = str_repeat('The structural position of the clearing houses has shifted decisively. ', 8);
    $body = $paragraph."\n\nSomething else entirely.\n\n".$paragraph;

    expect(checker()->check($body, $component)[0])->toContain('appear more than once');
});

it('counts the unresolved markers but leaves the deliberate ones', function (): void {
    $body = 'A claim [UNVERIFIED]. Another [VERIFY]. A figure [SIMULATED]. A view [ANALYST JUDGMENT].';

    // Simulated and analyst markers are meant to survive: a crisis
    // simulation is fiction on purpose and says so.
    expect(checker()->unresolvedMarkers($body))->toBe(['1 × [UNVERIFIED]', '1 × [VERIFY]']);
});
