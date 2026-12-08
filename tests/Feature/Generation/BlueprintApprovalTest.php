<?php

use App\Enums\StageKey;
use App\Enums\Workflow;
use App\Models\Component;
use App\Models\GenerationStage;
use App\Models\Topic;
use App\Services\Generation\BlueprintApprover;
use App\Services\Generation\GenerationPipeline;
use App\Services\Generation\StageRunner;
use App\Services\Llm\LongForm\Contracts\MessagesTransport;
use App\Services\Llm\LongForm\FakeLongFormTransport;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => Queue::fake());

function blueprintJson(array $overrides = []): string
{
    $chapters = collect(range(1, 14))->map(fn (int $n) => [
        'title' => "Chapter {$n}",
        'claim' => 'A structural claim.',
        'evidence' => 'The evidence for it.',
        'decision_lens' => 'What a minister does about it.',
        'words' => 6000,
    ])->all();

    $sources = collect(range(1, 25))->map(fn (int $n) => [
        'title' => "Source {$n}", 'url' => "https://example.org/{$n}", 'date' => '2026-10-01',
    ])->all();

    $data = [
        'chapters' => $chapters,
        'scenarios' => [
            ['name' => 'Alpha', 'probability' => 50, 'test' => 'Clearing volumes fall below X.'],
            ['name' => 'Beta', 'probability' => 30, 'test' => 'The accord is ratified by June.'],
            ['name' => 'Gamma', 'probability' => 20, 'test' => 'Reserves shift by 5%.'],
        ],
        'sources' => $sources,
        ...$overrides,
    ];

    return "The plan, in prose.\n\n```json\n".json_encode($data)."\n```";
}

function blueprintStage(string $output): GenerationStage
{
    return GenerationStage::factory()->create(['key' => StageKey::Blueprint, 'output' => $output]);
}

it('approves a plan that holds together', function (): void {
    $result = app(BlueprintApprover::class)->check(blueprintStage(blueprintJson()));

    expect($result['approved'])->toBeTrue()
        ->and($result['chapters'])->toBe(14)
        ->and($result['problems'])->toBe([]);
});

it('refuses a plan with too few chapters', function (): void {
    $result = app(BlueprintApprover::class)->check(blueprintStage(blueprintJson([
        'chapters' => [['title' => 'One', 'claim' => 'c', 'evidence' => 'e', 'decision_lens' => 'd', 'words' => 6000]],
    ])));

    expect($result['approved'])->toBeFalse()
        ->and($result['problems'][0])->toContain('1 chapters');
});

it('refuses a chapter with nothing to write from', function (): void {
    $chapters = collect(range(1, 14))->map(fn (int $n) => [
        'title' => "Chapter {$n}", 'claim' => 'A claim.', 'evidence' => 'Evidence.',
        'decision_lens' => $n === 3 ? null : 'A lens.', 'words' => 6000,
    ])->all();

    $result = app(BlueprintApprover::class)->check(blueprintStage(blueprintJson(['chapters' => $chapters])));

    expect($result['problems'])->toContain('Chapter 3 has no decision_lens.');
});

it('refuses scenarios whose probabilities do not add up', function (): void {
    $result = app(BlueprintApprover::class)->check(blueprintStage(blueprintJson([
        'scenarios' => [
            ['name' => 'Alpha', 'probability' => 50, 'test' => 'A test.'],
            ['name' => 'Beta', 'probability' => 20, 'test' => 'A test.'],
        ],
    ])));

    expect($result['problems'][0])->toContain('total 70.0%');
});

it('tolerates rounding but not a real gap', function (): void {
    $approver = app(BlueprintApprover::class);

    $rounded = $approver->check(blueprintStage(blueprintJson([
        'scenarios' => [
            ['name' => 'A', 'probability' => 33.3, 'test' => 't'],
            ['name' => 'B', 'probability' => 33.3, 'test' => 't'],
            ['name' => 'C', 'probability' => 33.4, 'test' => 't'],
        ],
    ])));

    expect($rounded['approved'])->toBeTrue();
});

it('refuses a scenario nobody could ever show to be wrong', function (): void {
    $result = app(BlueprintApprover::class)->check(blueprintStage(blueprintJson([
        'scenarios' => [['name' => 'Alpha', 'probability' => 100, 'test' => null]],
    ])));

    expect($result['problems'])->toContain('Scenario 1 has no test that would confirm or refute it.');
});

it('refuses a plan with too little to work from', function (): void {
    $result = app(BlueprintApprover::class)->check(blueprintStage(blueprintJson(['sources' => []])));

    expect($result['problems'][0])->toContain('0 sources');
});

it('treats an unreadable plan as a failed check, not a crash', function (): void {
    $result = app(BlueprintApprover::class)->check(blueprintStage('A lovely plan, entirely in prose.'));

    // The model was asked for a machine-readable plan. Without one the plan
    // cannot be acted on, and the response is the same: ask again.
    expect($result['approved'])->toBeFalse()
        ->and($result['problems'][0])->toContain('readable BLUEPRINT DATA');
});

it('names the failures in the revision request', function (): void {
    expect(app(BlueprintApprover::class)->revisionRequest(['No sources.', 'No scenarios.']))
        ->toBe("REVISE: \n- No sources.\n- No scenarios.");
});

it('builds the chapter list from an approved plan, with no human involved', function (): void {
    app()->instance(MessagesTransport::class, (new FakeLongFormTransport)->willReturn(blueprintJson()));

    $topic = Topic::factory()->for(Component::factory()->longForm(Workflow::Book))->create();
    $task = app(GenerationPipeline::class)->queueTopic($topic);

    $blueprint = $task->stages()->ofKind(StageKey::Blueprint)->sole();
    app(StageRunner::class)->run($blueprint);

    expect($blueprint->refresh()->auto_approved_at)->not->toBeNull()
        ->and($task->stages()->ofKind(StageKey::Chapter)->count())->toBe(14)
        // Front and back matter, written last.
        ->and($task->stages()->ofKind(StageKey::Matter)->count())->toBe(1)
        // Four audits: three groups of chapters, then the matter.
        ->and($task->stages()->ofKind(StageKey::Audit)->count())->toBe(5);
});

it('sends a bad plan back rather than building chapters on it', function (): void {
    app()->instance(MessagesTransport::class, (new FakeLongFormTransport)->willReturn(
        blueprintJson(['sources' => []])
    ));

    $topic = Topic::factory()->for(Component::factory()->longForm(Workflow::Book))->create();
    $task = app(GenerationPipeline::class)->queueTopic($topic);
    $blueprint = $task->stages()->ofKind(StageKey::Blueprint)->sole();

    try {
        app(StageRunner::class)->run($blueprint);
    } catch (Throwable) {
        // The stage asks to be run again rather than failing the book.
    }

    expect($task->stages()->ofKind(StageKey::Chapter)->count())->toBe(0)
        ->and($blueprint->refresh()->error)->toContain('REVISE');
});

/**
 * The checker's field names must be the prompt's JSON schema, not the prose
 * describing it. The first live book failed every chapter of a blueprint the
 * model had written exactly as asked, because the schema says `words` and
 * the checker demanded `word_target`.
 */
it('accepts the field names the prompt actually asks for', function (): void {
    $chapters = collect(range(1, 14))->map(fn (int $n) => [
        'number' => $n, 'part' => 'I', 'title' => "Chapter {$n}",
        'claim' => 'A claim.', 'evidence' => 'Evidence.',
        'decision_lens' => 'A lens.', 'words' => 6000,   // the schema's spelling
    ])->all();

    $result = app(BlueprintApprover::class)->check(blueprintStage(blueprintJson(['chapters' => $chapters])));

    expect($result['approved'])->toBeTrue()
        ->and($result['problems'])->toBe([]);
});
