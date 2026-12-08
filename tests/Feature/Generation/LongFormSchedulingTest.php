<?php

use App\Enums\Frequency;
use App\Enums\TaskStatus;
use App\Enums\Workflow;
use App\Jobs\DispatchDueTopicsJob;
use App\Models\Component;
use App\Models\GenerationTask;
use App\Models\Topic;
use App\Services\Generation\GenerationPipeline;
use Illuminate\Support\Facades\Queue;

/**
 * The scheduler guard, which exists because of arithmetic rather than taste.
 *
 * The portal files topics and never calls the queue endpoint, so the 00:05
 * tick is what starts a document. `Frequency::isDue(null)` is true and the
 * stored cadence defaults to monthly, so without a guard every filed long-form
 * topic starts at the next tick and starts again a month later. At the client's
 * measured cost — about $43 for one book — a hundred filed book topics is
 * roughly $4,300 on the first night, and the same again every month.
 *
 * These tests are the thing that has to hold before the client's topic lists
 * are loaded.
 */
beforeEach(function (): void {
    Queue::fake();

    config([
        'longform.max_concurrent' => 5,
        'longform.max_starts_per_run' => 3,
    ]);
});

it('starts a long-form topic once and never again', function (): void {
    $topic = Topic::factory()->for(Component::factory()->longForm(Workflow::Book))->create([
        'last_generated_at' => null,
    ]);

    (new DispatchDueTopicsJob)->handle(app(GenerationPipeline::class));

    expect($topic->generationTasks()->count())->toBe(1);

    // A month of ticks. The topic is still active, and its stored cadence still
    // says monthly — neither may bring it back.
    $this->travel(35)->days();
    (new DispatchDueTopicsJob)->handle(app(GenerationPipeline::class));
    (new DispatchDueTopicsJob)->handle(app(GenerationPipeline::class));

    expect($topic->generationTasks()->count())->toBe(1);
});

it('leaves alone a long-form topic that has already generated', function (): void {
    // The task rows can be deleted — we cancelled thirteen of them by hand in
    // November — so the stamp is checked as well, not instead.
    $topic = Topic::factory()->for(Component::factory()->longForm())->create([
        'last_generated_at' => now()->subYear(),
    ]);

    (new DispatchDueTopicsJob)->handle(app(GenerationPipeline::class));

    expect($topic->generationTasks()->count())->toBe(0);
});

it('starts only a few topics per tick', function (): void {
    $component = Component::factory()->longForm()->create();
    Topic::factory()->count(10)->for($component)->create(['last_generated_at' => null]);

    (new DispatchDueTopicsJob)->handle(app(GenerationPipeline::class));

    expect(GenerationTask::count())->toBe(3);
});

it('starts the oldest filed topic first', function (): void {
    config(['longform.max_starts_per_run' => 1]);

    $component = Component::factory()->longForm()->create();
    $first = Topic::factory()->for($component)->create(['title' => 'Filed first']);
    Topic::factory()->for($component)->create(['title' => 'Filed second']);

    (new DispatchDueTopicsJob)->handle(app(GenerationPipeline::class));

    expect(GenerationTask::sole()->topic_id)->toBe($first->id);
});

it('starts nothing while another long-form document is still being written', function (): void {
    config(['longform.max_concurrent' => 1]);

    $component = Component::factory()->longForm(Workflow::Book)->create();

    // One book already in flight: a book holds a worker for roughly a hundred
    // minutes, and two at once starve the Daily Brief.
    GenerationTask::factory()
        ->for(Topic::factory()->for($component))
        ->create(['status' => TaskStatus::Generating]);

    Topic::factory()->for($component)->create(['last_generated_at' => null]);

    (new DispatchDueTopicsJob)->handle(app(GenerationPipeline::class));

    expect(GenerationTask::count())->toBe(1);
});

it('counts a finished document as no longer in flight', function (): void {
    config(['longform.max_concurrent' => 1]);

    $component = Component::factory()->longForm()->create();

    // Awaiting a proofreader is done with the model: it costs nothing more and
    // holds no worker, so it must not block the next document.
    GenerationTask::factory()
        ->for(Topic::factory()->for($component))
        ->create(['status' => TaskStatus::AwaitingProofreading]);

    Topic::factory()->for($component)->create(['last_generated_at' => null]);

    (new DispatchDueTopicsJob)->handle(app(GenerationPipeline::class));

    expect(GenerationTask::count())->toBe(2);
});

it('still runs legacy topics on their own cadence', function (): void {
    // The Daily Brief and its siblings are unchanged: due yesterday, due again
    // today, exactly as before.
    $topic = Topic::factory()
        ->for(Component::factory()->create(['workflow' => Workflow::Legacy]))
        ->create([
            'frequency' => Frequency::Daily,
            'last_generated_at' => now()->subDays(2),
        ]);

    (new DispatchDueTopicsJob)->handle(app(GenerationPipeline::class));
    expect($topic->generationTasks()->count())->toBe(1);

    $this->travel(2)->days();
    (new DispatchDueTopicsJob)->handle(app(GenerationPipeline::class));
    expect($topic->generationTasks()->count())->toBe(2);
});

it('records the spend ceiling on the task when it is queued', function (): void {
    config(['longform.cost_limits_usd' => ['BK' => 60], 'longform.default_cost_limit_usd' => 8]);

    $book = Component::factory()->longForm(Workflow::Book)->create(['code' => 'BK']);
    $essay = Component::factory()->longForm()->create(['code' => 'EY']);

    $pipeline = app(GenerationPipeline::class);
    $bookTask = $pipeline->queueTopic(Topic::factory()->for($book)->create());
    $essayTask = $pipeline->queueTopic(Topic::factory()->for($essay)->create());

    expect((float) $bookTask->cost_limit_usd)->toBe(60.0)
        // No entry of its own, so the low default rather than a book's budget.
        ->and((float) $essayTask->cost_limit_usd)->toBe(8.0)
        // Fixed at queue time: a book written over several hours must not shift
        // its idea of "today" between chapter 1 and chapter 14.
        ->and($bookTask->information_cutoff->toDateString())->toBe(now()->toDateString());
});

it('does not lift the ceiling on work already in flight', function (): void {
    config(['longform.cost_limits_usd' => ['EY' => 8]]);

    $component = Component::factory()->longForm()->create(['code' => 'EY']);
    $task = app(GenerationPipeline::class)
        ->queueTopic(Topic::factory()->for($component)->create());

    config(['longform.cost_limits_usd' => ['EY' => 500]]);

    expect((float) $task->refresh()->cost_limit_usd)->toBe(8.0);
});

/**
 * One a day is not a queue when six hundred topics are filed, so the starter
 * also runs every quarter hour. That tick must do only the third pass: the
 * first commissions a daily brief, and commissioning it ninety-six times a
 * day would publish it ninety-six times.
 */
it('starts filed topics without re-commissioning the recurring editions', function (): void {
    $brief = Component::factory()->create([
        'workflow' => Workflow::Legacy,
        'generation_frequency' => Frequency::Daily,
        'topic_prompt' => 'A topic for today.',
        'prompt_template' => 'Write it.',
    ]);

    $filed = Topic::factory()->for(Component::factory()->longForm(Workflow::Single))->create([
        'last_generated_at' => null,
    ]);

    (new DispatchDueTopicsJob(longFormOnly: true))->handle(app(GenerationPipeline::class));

    expect($filed->refresh()->generationTasks()->count())->toBe(1)
        ->and($brief->topics()->count())->toBe(0);
});

/**
 * The daily budget guards money. The subscription transport spends none — the
 * figure recorded is what the same tokens would have cost on the API — so
 * enforcing it there would halt a queue that is costing nothing, exactly as
 * the per-task ceiling would have.
 */
it('does not hold the queue against a budget the subscription never spends', function (): void {
    config([
        'llm.longform.transport' => 'claude-code',
        'longform.daily_budget_usd' => 1,
    ]);

    GenerationTask::factory()
        ->for(Topic::factory()->for(Component::factory()->longForm(Workflow::Book)))
        ->create(['queued_at' => now(), 'cost_usd' => 500, 'status' => TaskStatus::Published]);

    $waiting = Topic::factory()->for(Component::factory()->longForm(Workflow::Single))->create([
        'last_generated_at' => null,
    ]);

    (new DispatchDueTopicsJob(longFormOnly: true))->handle(app(GenerationPipeline::class));

    expect($waiting->refresh()->generationTasks()->count())->toBe(1);
});

it('still holds the queue against a budget the API route really spends', function (): void {
    config([
        'llm.longform.transport' => 'api',
        'longform.daily_budget_usd' => 1,
    ]);

    GenerationTask::factory()
        ->for(Topic::factory()->for(Component::factory()->longForm(Workflow::Book)))
        ->create(['queued_at' => now(), 'cost_usd' => 500, 'status' => TaskStatus::Published]);

    $waiting = Topic::factory()->for(Component::factory()->longForm(Workflow::Single))->create([
        'last_generated_at' => null,
    ]);

    (new DispatchDueTopicsJob(longFormOnly: true))->handle(app(GenerationPipeline::class));

    expect($waiting->refresh()->generationTasks()->count())->toBe(0);
});

/**
 * The pace. One document at a time is not a limit on anything over a week,
 * and on the subscription transport the money guard is skipped, so this is
 * the only thing deciding how fast a six-hundred-topic list is worked
 * through.
 */
it('stops once the day has had its documents', function (): void {
    config(['longform.max_starts_per_day' => 2, 'longform.max_concurrent' => 10]);

    GenerationTask::factory()->count(2)
        ->for(Topic::factory()->for(Component::factory()->longForm(Workflow::Single)))
        ->create(['queued_at' => now(), 'status' => TaskStatus::Published]);

    $waiting = Topic::factory()->for(Component::factory()->longForm(Workflow::Single))->create([
        'last_generated_at' => null,
    ]);

    (new DispatchDueTopicsJob(longFormOnly: true))->handle(app(GenerationPipeline::class));

    expect($waiting->refresh()->generationTasks()->count())->toBe(0);
});

it('counts only today against the pace', function (): void {
    config(['longform.max_starts_per_day' => 2, 'longform.max_concurrent' => 10]);

    GenerationTask::factory()->count(5)
        ->for(Topic::factory()->for(Component::factory()->longForm(Workflow::Single)))
        ->create(['queued_at' => now()->subDays(2), 'status' => TaskStatus::Published]);

    $waiting = Topic::factory()->for(Component::factory()->longForm(Workflow::Single))->create([
        'last_generated_at' => null,
    ]);

    (new DispatchDueTopicsJob(longFormOnly: true))->handle(app(GenerationPipeline::class));

    expect($waiting->refresh()->generationTasks()->count())->toBe(1);
});

it('treats zero as no limit', function (): void {
    config(['longform.max_starts_per_day' => 0, 'longform.max_concurrent' => 10]);

    GenerationTask::factory()->count(20)
        ->for(Topic::factory()->for(Component::factory()->longForm(Workflow::Single)))
        ->create(['queued_at' => now(), 'status' => TaskStatus::Published]);

    $waiting = Topic::factory()->for(Component::factory()->longForm(Workflow::Single))->create([
        'last_generated_at' => null,
    ]);

    (new DispatchDueTopicsJob(longFormOnly: true))->handle(app(GenerationPipeline::class));

    expect($waiting->refresh()->generationTasks()->count())->toBe(1);
});
