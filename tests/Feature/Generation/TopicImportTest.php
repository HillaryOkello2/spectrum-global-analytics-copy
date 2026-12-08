<?php

use App\Enums\Workflow;
use App\Models\Component;
use App\Models\Topic;

/**
 * The client's lists arrive in stages, and the command is run more than once
 * against the same list: first to file the topics, later to make a product
 * type live once it has been signed off.
 */
beforeEach(function (): void {
    Component::factory()->longForm(Workflow::Single)->create(['code' => 'ES']);
});

it('files topics inactive, so nothing starts by being imported', function (): void {
    $this->artisan('topics:import ES --limit=2')->assertSuccessful();

    expect(Topic::count())->toBe(2)
        ->and(Topic::where('is_active', true)->count())->toBe(0);
});

/**
 * The second run is the one that matters. A topic filed earlier was skipped
 * whole, so --activate meant nothing to it: the command reported "these are
 * live" and the scheduler started none of them, because every row it had
 * just been asked to activate was one it had decided to leave alone.
 */
it('activates topics that were already filed', function (): void {
    $this->artisan('topics:import ES --limit=2')->assertSuccessful();

    $this->artisan('topics:import ES --limit=2 --activate')->assertSuccessful();

    expect(Topic::count())->toBe(2)
        ->and(Topic::where('is_active', true)->count())->toBe(2);
});

it('changes nothing on a dry run', function (): void {
    $this->artisan('topics:import ES --limit=2')->assertSuccessful();
    $this->artisan('topics:import ES --limit=2 --activate --dry-run')->assertSuccessful();

    expect(Topic::where('is_active', true)->count())->toBe(0);
});
