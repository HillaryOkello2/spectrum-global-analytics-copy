<?php

use App\Enums\StageKey;
use App\Enums\StageStatus;
use App\Models\AuditFix;
use App\Models\GenerationStage;
use App\Models\GenerationTask;
use Illuminate\Database\QueryException;

/**
 * The stage table exists for one reason: an interrupted book must resume
 * rather than be bought again. These are the properties that reason depends
 * on.
 */
it('will not hold the same step of a task twice', function (): void {
    $task = GenerationTask::factory()->create();

    GenerationStage::factory()->for($task, 'task')->chapter(3)->create();

    // The guard that makes the stage job safe to dispatch twice: a duplicate
    // collides here instead of buying a second chapter.
    expect(fn () => GenerationStage::factory()->for($task, 'task')->chapter(3)->create())
        ->toThrow(QueryException::class);
});

it('allows the same chapter number on different documents', function (): void {
    GenerationStage::factory()->chapter(3)->create();
    GenerationStage::factory()->chapter(3)->create();

    expect(GenerationStage::where('sequence', 3)->count())->toBe(2);
});

it('publishes the corrected text and keeps the original', function (): void {
    $stage = GenerationStage::factory()->done('The draft, with an error.')->create();

    expect($stage->readerText())->toBe('The draft, with an error.');

    $stage->update(['final_output' => 'The draft, corrected.']);

    expect($stage->readerText())->toBe('The draft, corrected.')
        // The original survives, so a proofreader can judge a correction they
        // did not make, and a wrong fix can be undone without regenerating.
        ->and($stage->output)->toBe('The draft, with an error.');
});

it('tells a stranded stage from one in flight by the clock', function (): void {
    $live = GenerationStage::factory()->running()->create();
    $stranded = GenerationStage::factory()->running()->create(['started_at' => now()->subHours(2)]);

    // A killed worker leaves a row that looks exactly like work in progress.
    expect($live->isStranded(1800))->toBeFalse()
        ->and($stranded->isStranded(1800))->toBeTrue();
});

it('never counts a finished stage as needing work', function (): void {
    $task = GenerationTask::factory()->create();
    GenerationStage::factory()->for($task, 'task')->chapter(1)->done()->create();
    GenerationStage::factory()->for($task, 'task')->chapter(2)->create();

    $unfinished = $task->stages()->unfinished()->get();

    expect($unfinished)->toHaveCount(1)
        ->and($unfinished->first()->sequence)->toBe(2);
});

it('reads the cost it recorded', function (): void {
    $stage = GenerationStage::factory()->create(['usage' => ['cost_usd' => 2.3456]]);
    $unpriced = GenerationStage::factory()->create();

    expect($stage->costUsd())->toBe(2.3456)
        ->and($unpriced->costUsd())->toBe(0.0);
});

it('knows which stages produce text a reader sees', function (): void {
    // The blueprint and the audit report are working papers. Both have
    // leaked into delivered text before.
    expect(StageKey::Chapter->isReaderText())->toBeTrue()
        ->and(StageKey::Draft->isReaderText())->toBeTrue()
        ->and(StageKey::Blueprint->isReaderText())->toBeFalse()
        ->and(StageKey::Audit->isReaderText())->toBeFalse()
        ->and(StageKey::Intake->isReaderText())->toBeFalse();
});

it('knows assembly costs nothing because it calls no model', function (): void {
    expect(StageKey::Assemble->callsModel())->toBeFalse()
        ->and(StageKey::Chapter->callsModel())->toBeTrue();
});

it('records a fix that could not be applied, rather than dropping it', function (): void {
    $audit = GenerationStage::factory()->create(['key' => StageKey::Audit]);
    $chapter = GenerationStage::factory()->chapter(3)->done()->create();

    AuditFix::create([
        'generation_stage_id' => $audit->id,
        'target_stage_id' => $chapter->id,
        'target' => 'chapter-3',
        'find' => 'the 2025 figure of 4.2%',
        'replace' => 'the 2025 figure of 3.8%',
        'reason' => 'IMF WEO October 2026',
        'status' => AuditFix::STATUS_SKIPPED,
        'skip_reason' => AuditFix::SKIP_NOT_FOUND,
        'priority' => 1,
    ]);

    $skipped = $audit->fixes()->skipped()->critical()->get();

    // A skipped Priority 1 fix means a real error was found and not
    // corrected — the document must not go out as though it had been.
    expect($skipped)->toHaveCount(1)
        ->and($skipped->first()->wasApplied())->toBeFalse()
        ->and($skipped->first()->summary())->toContain('NOT applied in chapter-3 (not_found)');
});

it('keeps a stage out of the task it does not belong to', function (): void {
    $book = GenerationTask::factory()->create();
    GenerationStage::factory()->count(3)->for($book, 'task')
        ->sequence(['sequence' => 1], ['sequence' => 2], ['sequence' => 3])
        ->create();
    GenerationStage::factory()->create();

    expect($book->stages()->count())->toBe(3);
});

it('casts its key and status rather than leaving strings about', function (): void {
    $stage = GenerationStage::factory()->create(['key' => 'blueprint', 'status' => 'running']);

    expect($stage->refresh()->key)->toBe(StageKey::Blueprint)
        ->and($stage->status)->toBe(StageStatus::Running)
        ->and($stage->public_id)->not->toBeEmpty();
});
