<?php

use App\Enums\Workflow;
use App\Models\Component;
use App\Models\Topic;

function listOf(string $code, int $count, bool $active = false): Component
{
    $component = Component::factory()->longForm(Workflow::Single)->create(['code' => $code]);

    Topic::factory()->count($count)->for($component)->create(['is_active' => $active]);

    return $component;
}

it('takes a whole list out of the queue', function (): void {
    listOf('ES', 5, active: true);

    $this->artisan('topics:activate ES --off')->assertSuccessful();

    expect(Topic::where('is_active', true)->count())->toBe(0);
});

/**
 * The demo case: one of each product, so a client sees six documents
 * rather than a hundred essays.
 */
it('makes one topic of each list live', function (): void {
    listOf('ES', 5);
    listOf('WP', 5);

    $this->artisan('topics:activate --only=1')->assertSuccessful();

    expect(Topic::where('is_active', true)->count())->toBe(2)
        ->and(Topic::where('is_active', true)->pluck('component_id')->unique()->count())->toBe(2);
});

/**
 * --only counts within each list, as the client numbered them — not into a
 * pile of six lists stacked together.
 */
it('counts within each list rather than across them', function (): void {
    $es = listOf('ES', 5);
    $wp = listOf('WP', 5);

    $this->artisan('topics:activate --only=3')->assertSuccessful();

    $live = Topic::where('is_active', true)->get();

    expect($live)->toHaveCount(2)
        ->and($live->firstWhere('component_id', $es->id)->id)
        ->toBe($es->topics()->orderBy('id')->skip(2)->first()->id)
        ->and($live->firstWhere('component_id', $wp->id)->id)
        ->toBe($wp->topics()->orderBy('id')->skip(2)->first()->id);
});

it('leaves the recurring products alone', function (): void {
    $brief = Topic::factory()->for(Component::factory()->create([
        'workflow' => Workflow::Legacy, 'code' => 'DB',
    ]))->create(['is_active' => true]);

    listOf('ES', 3, active: true);

    $this->artisan('topics:activate --off')->assertSuccessful();

    expect($brief->refresh()->is_active)->toBeTrue()
        ->and(Topic::where('is_active', true)->count())->toBe(1);
});

it('changes nothing on a dry run', function (): void {
    listOf('ES', 3, active: true);

    $this->artisan('topics:activate ES --off --dry-run')->assertSuccessful();

    expect(Topic::where('is_active', true)->count())->toBe(3);
});
