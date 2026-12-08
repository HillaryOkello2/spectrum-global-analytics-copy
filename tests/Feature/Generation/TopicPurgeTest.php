<?php

use App\Enums\ProductStatus;
use App\Enums\TaskStatus;
use App\Enums\Workflow;
use App\Models\Component;
use App\Models\GenerationStage;
use App\Models\GenerationTask;
use App\Models\Product;
use App\Models\Topic;

function filedTopic(string $code = 'ES', ?ProductStatus $productStatus = null): Topic
{
    $component = Component::factory()->longForm(Workflow::Single)->create(['code' => $code]);
    $topic = Topic::factory()->for($component)->create();

    $product = $productStatus !== null
        ? Product::factory()->for($component)->for($topic)->create(['status' => $productStatus])
        : null;

    $task = GenerationTask::factory()->for($topic)->create([
        'status' => TaskStatus::Failed,
        'product_id' => $product?->id,
    ]);

    GenerationStage::factory()->create(['generation_task_id' => $task->id]);

    return $topic;
}

it('deletes topics and everything generated from them', function (): void {
    filedTopic();

    $this->artisan('topics:purge')
        ->expectsConfirmation('Delete 1 topic(s) and 1 attempt(s)?', 'yes')
        ->assertSuccessful();

    expect(Topic::count())->toBe(0)
        ->and(GenerationTask::count())->toBe(0)
        ->and(GenerationStage::count())->toBe(0);
});

/**
 * Deleting a topic nulls its products' topic_id rather than deleting them,
 * so by default a purge destroys the attempts and keeps the writing.
 */
it('keeps the documents by default', function (): void {
    filedTopic('ES', ProductStatus::QaFailed);

    $this->artisan('topics:purge')
        ->expectsConfirmation('Delete 1 topic(s) and 1 attempt(s)?', 'yes')
        ->assertSuccessful();

    expect(Product::count())->toBe(1)
        ->and(Product::sole()->topic_id)->toBeNull();
});

it('deletes the documents when asked', function (): void {
    filedTopic('ES', ProductStatus::QaFailed);

    $this->artisan('topics:purge --with-products')
        ->expectsConfirmation('Delete 1 topic(s) and 1 attempt(s)?', 'yes')
        ->assertSuccessful();

    expect(Product::count())->toBe(0);
});

/**
 * A published product is in the catalogue and somebody may be reading it.
 * No flag on this command deletes one.
 */
it('never deletes a published document', function (): void {
    filedTopic('ES', ProductStatus::Published);

    $this->artisan('topics:purge --with-products')
        ->expectsConfirmation('Delete 1 topic(s) and 1 attempt(s)?', 'yes')
        ->assertSuccessful();

    expect(Product::count())->toBe(1)
        ->and(Product::sole()->status)->toBe(ProductStatus::Published);
});

/**
 * Daily briefs are commissioned, not filed, and a purge of "the topics"
 * should never reach them by accident.
 */
it('leaves the recurring products alone unless they are named', function (): void {
    $brief = Topic::factory()->for(Component::factory()->create([
        'workflow' => Workflow::Legacy, 'code' => 'DB',
    ]))->create();

    filedTopic();

    $this->artisan('topics:purge')
        ->expectsConfirmation('Delete 1 topic(s) and 1 attempt(s)?', 'yes')
        ->assertSuccessful();

    expect(Topic::whereKey($brief->id)->exists())->toBeTrue();
});

it('can be held to one component', function (): void {
    filedTopic('ES');
    filedTopic('BS');

    $this->artisan('topics:purge BS')
        ->expectsConfirmation('Delete 1 topic(s) and 1 attempt(s)?', 'yes')
        ->assertSuccessful();

    expect(Topic::count())->toBe(1)
        ->and(Topic::sole()->component->code)->toBe('ES');
});

it('changes nothing on a dry run, and nothing on a refusal', function (): void {
    filedTopic();

    $this->artisan('topics:purge --dry-run')->assertSuccessful();
    expect(Topic::count())->toBe(1);

    $this->artisan('topics:purge')
        ->expectsConfirmation('Delete 1 topic(s) and 1 attempt(s)?', 'no')
        ->assertSuccessful();

    expect(Topic::count())->toBe(1);
});
