<?php

use App\Enums\StageKey;
use App\Enums\StageStatus;
use App\Enums\TaskStatus;
use App\Enums\Workflow;
use App\Exceptions\LongFormStageException;
use App\Jobs\GenerateProductJob;
use App\Jobs\RunGenerationStageJob;
use App\Models\Component;
use App\Models\GenerationStage;
use App\Models\Topic;
use App\Services\Generation\DocumentFormatter;
use App\Services\Generation\GenerationPipeline;
use App\Services\Generation\StagePlanner;
use App\Services\Generation\StageRunner;
use App\Services\Llm\LongForm\Contracts\MessagesTransport;
use App\Services\Llm\LongForm\FakeLongFormTransport;
use Illuminate\Support\Facades\Queue;

/**
 * The test queue runs jobs the moment they are dispatched, so without this
 * `queueTopic` would run the whole document to completion before a test had
 * a chance to drive a single stage. Faking the queue is what lets each stage
 * be examined on its own.
 */
beforeEach(function (): void {
    Queue::fake();
});

function essayTopic(array $attributes = []): Topic
{
    return Topic::factory()->for(
        Component::factory()->longForm(Workflow::Single)->create([
            'code' => 'EY',
            'prompt_template' => 'Write a {{WORD_COUNT}}-word essay on {{TOPIC}}. Reference {{DOCUMENT_REF}}.',
            'default_variables' => ['WORD_COUNT' => '4500'],
        ])
    )->create([
        'prompt_text' => null,
        'variables' => ['TOPIC' => 'Arctic shipping'],
        ...$attributes,
    ]);
}

function fakeModel(FakeLongFormTransport $transport): FakeLongFormTransport
{
    app()->instance(MessagesTransport::class, $transport);

    return $transport;
}

it('plans a single-call product as a draft, an audit and an assembly', function (): void {
    $task = app(GenerationPipeline::class)->queueTopic(essayTopic());

    expect($task->stages()->pluck('key')->map->value->all())->toBe(['draft', 'audit', 'assemble']);
});

it('plans a book only as far as its blueprint', function (): void {
    Queue::fake();

    $topic = Topic::factory()->for(Component::factory()->longForm(Workflow::Book))->create();
    $task = app(GenerationPipeline::class)->queueTopic($topic);

    // How many chapters there are is decided by the blueprint the model
    // writes, so the chapters cannot exist yet.
    expect($task->stages()->pluck('key')->map->value->all())->toBe(['intake', 'blueprint', 'assemble']);
});

it('plans a multi-part product as three parts', function (): void {
    Queue::fake();

    $topic = Topic::factory()->for(Component::factory()->longForm(Workflow::Parts))->create();
    $task = app(GenerationPipeline::class)->queueTopic($topic);

    expect($task->stages()->where('key', StageKey::Part)->count())->toBe(3);
});

it('leaves the recurring products on the one-shot job', function (): void {
    Queue::fake();

    $topic = Topic::factory()->for(Component::factory()->create(['workflow' => Workflow::Legacy]))->create();
    app(GenerationPipeline::class)->queueTopic($topic);

    // Nothing about the daily brief changes.
    Queue::assertPushed(GenerateProductJob::class);
    Queue::assertNotPushed(RunGenerationStageJob::class);
    expect(GenerationStage::count())->toBe(0);
});

it('writes a document and puts it on the proofreading board', function (): void {
    fakeModel((new FakeLongFormTransport)->willReturn("## Overview\n\nThe finished essay."));

    $task = app(GenerationPipeline::class)->queueTopic(essayTopic());

    $stage = $task->stages()->ofKind(StageKey::Draft)->sole();
    $next = app(StageRunner::class)->run($stage);

    expect($stage->refresh()->status)->toBe(StageStatus::Done)
        // The audit comes between, always: a document must not be finished
        // without having been checked.
        ->and($next->key)->toBe(StageKey::Audit);

    $next = app(StageRunner::class)->run($next);
    expect($next->key)->toBe(StageKey::Assemble);

    app(StageRunner::class)->run($next);

    $task->refresh();

    // The existing statuses, as the portal already shows them.
    expect($task->status)->toBe(TaskStatus::AwaitingProofreading)
        ->and($task->product->body)->toContain('The finished essay.')
        ->and($task->product->status->value)->toBe('awaiting_proofreading');
});

it('renders the prompt with the slots filled and the markers intact', function (): void {
    $transport = fakeModel((new FakeLongFormTransport)->willReturn('An essay.'));

    $task = app(GenerationPipeline::class)->queueTopic(essayTopic());
    app(StageRunner::class)->run($task->stages()->ofKind(StageKey::Draft)->sole());

    $sent = $transport->lastMessages()[0]['content'];

    expect($sent)->toContain('4500-word essay on Arctic shipping')
        // The product's own code, allocated before the prompt was built.
        ->and($sent)->toContain($task->refresh()->product->code);
});

it('never runs a finished stage again', function (): void {
    $transport = fakeModel((new FakeLongFormTransport)->willReturn('An essay.'));

    $task = app(GenerationPipeline::class)->queueTopic(essayTopic());
    $draft = $task->stages()->ofKind(StageKey::Draft)->sole();

    app(StageRunner::class)->run($draft);
    app(StageRunner::class)->run($draft);
    app(StageRunner::class)->run($draft);

    // At $43 a book, a second run of chapter nine is real money.
    expect($transport->calls())->toBe(1);
});

it('stops a document that has spent its ceiling', function (): void {
    config([
        // The ceiling guards money, so it only applies on the billed route.
        'llm.longform.transport' => 'api',
        'llm.longform.pricing.output_per_mtok' => 20.0,
        'longform.cost_limits_usd' => ['EY' => 0.01],
    ]);

    fakeModel((new FakeLongFormTransport)->queue(
        FakeLongFormTransport::reply('An expensive essay.', outputTokens: 1_000_000),
    ));

    $task = app(GenerationPipeline::class)->queueTopic(essayTopic());

    expect(fn () => app(StageRunner::class)->run($task->stages()->ofKind(StageKey::Draft)->sole()))
        ->toThrow(LongFormStageException::class, 'ceiling');

    // The text it did produce is kept: the money is already spent, and the
    // next attempt should not have to buy it again.
    expect($task->stages()->ofKind(StageKey::Draft)->sole()->output)->toBe('An expensive essay.')
        ->and((float) $task->refresh()->cost_usd)->toBeGreaterThan(0.01);
});

it('adds each stage cost to the task as it goes', function (): void {
    config(['llm.longform.pricing' => [
        'input_per_mtok' => 4.0, 'output_per_mtok' => 20.0, 'cache_read_per_mtok' => 0.2,
        'cache_write_per_mtok' => 8.0, 'search_per_thousand' => 10.0,
    ]]);

    fakeModel((new FakeLongFormTransport)->willReturn('An essay.', outputTokens: 100_000));

    $task = app(GenerationPipeline::class)->queueTopic(essayTopic());
    app(StageRunner::class)->run($task->stages()->ofKind(StageKey::Draft)->sole());

    // 100k output at $20/M, plus the fake's 500 input tokens at $4/M.
    expect((float) $task->refresh()->cost_usd)->toEqualWithDelta(2.002, 0.0001);
});

it('applies the portal output rules before storing the body', function (): void {
    fakeModel((new FakeLongFormTransport)->willReturn(
        "# The Essay Title\n\n## 1. Overall Assessment\n\nSee [the IMF](https://imf.org/x)."
    ));

    $task = app(GenerationPipeline::class)->queueTopic(essayTopic());

    $next = app(StageRunner::class)->run($task->stages()->ofKind(StageKey::Draft)->sole());
    $next = app(StageRunner::class)->run($next);   // audit
    app(StageRunner::class)->run($next);           // assemble

    $body = $task->refresh()->product->body;

    expect($body)->not->toContain('# The Essay Title')   // the portal prints its own cover
        ->toContain('## Overall Assessment')             // no number to trip the parser
        ->not->toContain('](https://')                   // no raw link syntax in the PDF
        ->toContain('the IMF. https://imf.org/x');
});

it('keeps a chapter ledger out of the chapter', function (): void {
    fakeModel((new FakeLongFormTransport)->willReturn(
        "The chapter text.\n\nCONTINUITY LEDGER\n\nEstablished: the clearing thesis."
    ));

    $topic = Topic::factory()->for(Component::factory()->longForm(Workflow::Book))->create();
    $task = app(GenerationPipeline::class)->queueTopic($topic);

    $chapter = app(StagePlanner::class)->planChapters($task, 1)->first();
    app(StageRunner::class)->run($chapter);

    expect($chapter->refresh()->output)->toBe('The chapter text.')
        ->and($chapter->ledger)->toBe('Established: the clearing thesis.')
        // A ledger in the reader's text is a working paper that leaked.
        ->and($chapter->readerText())->not->toContain('CONTINUITY LEDGER');
});

it('fails a chapter that came back with no ledger', function (): void {
    fakeModel((new FakeLongFormTransport)->willReturn('A chapter with no ledger at all.'));

    $topic = Topic::factory()->for(Component::factory()->longForm(Workflow::Book))->create();
    $task = app(GenerationPipeline::class)->queueTopic($topic);
    $chapter = app(StagePlanner::class)->planChapters($task, 1)->first();

    // Every later chapter depends on it.
    expect(fn () => app(StageRunner::class)->run($chapter))
        ->toThrow(LongFormStageException::class, 'continuity ledger');
});

it('shows a later part what the earlier parts said', function (): void {
    $transport = fakeModel((new FakeLongFormTransport)->willReturn('Part text.'));

    $topic = Topic::factory()->for(Component::factory()->longForm(Workflow::Parts))->create([
        'prompt_text' => 'Write the white paper.',
    ]);
    $task = app(GenerationPipeline::class)->queueTopic($topic);

    $parts = $task->stages()->ofKind(StageKey::Part)->orderBy('sequence')->get();
    app(StageRunner::class)->run($parts[0]);
    app(StageRunner::class)->run($parts[1]);

    $sent = $transport->lastMessages();

    // Rebuilt from the saved stages every time, so a part written after a
    // crash is identical to one written straight through.
    expect(collect($sent)->pluck('role')->all())->toBe(['user', 'assistant', 'user'])
        ->and($sent[1]['content'])->toBe('Part text.')
        ->and($sent[2]['content'])->toBe('CONTINUE');
});

it('resumes at the first unfinished stage', function (): void {
    fakeModel((new FakeLongFormTransport)->willReturn('An essay.'));

    $task = app(GenerationPipeline::class)->queueTopic(essayTopic());
    $draft = $task->stages()->ofKind(StageKey::Draft)->sole();

    // A worker killed mid-stage leaves the row looking like work in flight.
    $draft->update(['status' => StageStatus::Running, 'started_at' => now()->subHours(3)]);

    $resumed = app(StageRunner::class)->resumable($task, 1800);

    expect($resumed->is($draft))->toBeTrue()
        ->and($resumed->status)->toBe(StageStatus::Pending);
});

it('leaves a stage a live worker is still running alone', function (): void {
    fakeModel((new FakeLongFormTransport)->willReturn('An essay.'));

    $task = app(GenerationPipeline::class)->queueTopic(essayTopic());
    $draft = $task->stages()->ofKind(StageKey::Draft)->sole();
    $draft->update(['status' => StageStatus::Running, 'started_at' => now()]);

    expect(app(StageRunner::class)->resumable($task, 1800)?->is($draft))->not->toBeTrue();
});

/**
 * The audit must run before assembly, or a document is finished and put on
 * the board without ever having been checked.
 *
 * This failed in the first live run: `sortBy` was given an array of bare
 * closures, which it reads as a multi-column spec of a different shape, so
 * the stages came back in neither order.
 */
it('audits before it assembles', function (): void {
    $task = app(GenerationPipeline::class)->queueTopic(essayTopic());
    $task->stages()->ofKind(StageKey::Draft)->sole()->update(['status' => StageStatus::Done, 'output' => 'A draft.']);

    expect(app(StagePlanner::class)->nextFor($task->refresh())->key)->toBe(StageKey::Audit);
});

it('keeps the audit report and the abstract out of the published body', function (): void {
    // Both arrive inside the same reply as the document. The first live run
    // published the audit heading straight into the essay.
    $written = "## Overview\n\nThe essay body.\n\n"
        ."## PUBLIC ABSTRACT (NOT PART OF BODY)\n\nA hundred and forty words of plain prose.\n\n"
        ."## AUDIT REPORT (NOT FOR PUBLICATION)\n\nPRIORITY 1: nothing found.";

    $split = app(DocumentFormatter::class)->split($written);

    expect($split['body'])->toContain('The essay body.')
        ->not->toContain('AUDIT REPORT')
        ->not->toContain('PUBLIC ABSTRACT')
        ->and($split['abstract'])->toBe('A hundred and forty words of plain prose.')
        ->and($split['auditReport'])->toContain('PRIORITY 1');
});

it('does not stop a document that is costing nothing', function (): void {
    // On the subscription the recorded figure is what the same tokens would
    // have cost on the API, kept for comparison. Enforcing a ceiling against
    // it would halt a book around chapter ten for spending no money at all.
    config([
        'llm.longform.transport' => 'claude-code',
        'llm.longform.pricing.output_per_mtok' => 20.0,
        'longform.cost_limits_usd' => ['EY' => 0.01],
    ]);

    fakeModel((new FakeLongFormTransport)->queue(
        FakeLongFormTransport::reply('A long essay.', outputTokens: 1_000_000),
    ));

    $task = app(GenerationPipeline::class)->queueTopic(essayTopic());
    app(StageRunner::class)->run($task->stages()->ofKind(StageKey::Draft)->sole());

    expect($task->stages()->ofKind(StageKey::Draft)->sole()->status)->toBe(StageStatus::Done)
        // Still recorded, so the two routes stay comparable.
        ->and((float) $task->refresh()->cost_usd)->toBeGreaterThan(0.01);
});

/**
 * The queue counts a pause for the subscription allowance as a failed
 * attempt. A book pauses every four or five chapters, so a stage that waits
 * out a five-hour window must be judged by the clock, not by an attempt
 * count — otherwise the second half of every book fails with "attempted too
 * many times" and takes the whole document with it.
 */
it('lets a stage wait out the allowance without burning its only attempt', function (): void {
    config(['llm.longform.resume_window_hours' => 48]);

    $stage = GenerationStage::factory()->create(['key' => StageKey::Chapter, 'sequence' => 8]);
    $job = new RunGenerationStageJob($stage);

    expect($job->tries)->toBe(1)
        // Beyond any single window, and beyond the longest book we have run.
        ->and($job->retryUntil()->getTimestamp())->toBeGreaterThan(now()->addHours(47)->getTimestamp());
});

it('releases a stage the allowance stopped, rather than failing the document', function (): void {
    fakeModel((new FakeLongFormTransport)->willThrow(
        LongFormStageException::unavailable('The subscription allowance is spent.', 6060)
    ));

    $task = app(GenerationPipeline::class)->queueTopic(essayTopic());
    $stage = $task->stages()->ofKind(StageKey::Draft)->sole();

    $job = (new RunGenerationStageJob($stage))->withFakeQueueInteractions();
    $job->handle(app(StageRunner::class));

    $job->assertReleased(6060);
    expect($task->refresh()->status)->not->toBe(TaskStatus::Failed);
});

/**
 * The flip side of judging by the clock: a real crash must still end the
 * document on its first attempt, or the retry window hands it back every few
 * minutes for two days.
 */
it('ends the document on a crash instead of retrying it for two days', function (): void {
    fakeModel((new FakeLongFormTransport)->willThrow(new RuntimeException('Disk full.')));

    $task = app(GenerationPipeline::class)->queueTopic(essayTopic());
    $stage = $task->stages()->ofKind(StageKey::Draft)->sole();

    $job = (new RunGenerationStageJob($stage))->withFakeQueueInteractions();
    $job->handle(app(StageRunner::class));

    // Failed rather than released: nothing hands it back. The queue then
    // calls the job's own failed() hook, which ends the document.
    $job->assertFailed();

    $job->failed(new RuntimeException('Disk full.'));

    expect($task->refresh()->status)->toBe(TaskStatus::Failed);
});
