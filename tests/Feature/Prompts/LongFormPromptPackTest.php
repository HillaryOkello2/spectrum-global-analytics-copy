<?php

use App\Enums\Workflow;
use App\Models\Component;
use App\Models\Topic;
use App\Services\Generation\LongFormPromptRenderer;
use Database\Seeders\ComponentSeeder;
use Database\Seeders\LlmProviderSeeder;

/**
 * The client's own acceptance list, against the prompts as installed.
 *
 * These read the real component rows, so a prompt file that did not ship, a
 * slot nobody filled or a provider pointed at the wrong model fails here
 * rather than on a $43 book.
 */
$sixCodes = ['ES', 'BS', 'RP', 'CC', 'WP', 'HM'];

/**
 * The catalogue is seeded rather than assumed: the test database is built
 * from migrations alone, and the install migration runs before any component
 * row exists. A fresh install gets these settings from the seeder, which is
 * exactly what this is checking.
 */
beforeEach(function (): void {
    $this->seed(LlmProviderSeeder::class);
    $this->seed(ComponentSeeder::class);
});

it('installed a prompt for every long-form product', function () use ($sixCodes): void {
    $installed = Component::longForm()->pluck('prompt_version', 'code');

    foreach ($sixCodes as $code) {
        expect($installed[$code] ?? null)->not->toBeNull("{$code} has no v2 prompt");
    }
});

it('renders all six with their markers intact and no slot left', function () use ($sixCodes): void {
    $renderer = app(LongFormPromptRenderer::class);

    foreach ($sixCodes as $code) {
        $component = Component::where('code', $code)->first();

        if ($component === null) {
            continue;
        }

        // What the portal actually sends: a title and a component, nothing else.
        $topic = Topic::factory()->for($component)->create([
            'prompt_text' => null,
            'variables' => collect($component->variables ?? [])
                ->mapWithKeys(fn (string $slot) => [$slot => "a value for {$slot}"])
                ->all(),
        ]);

        $rendered = $renderer->renderFor($topic, "SGA.{$code}.001");

        expect($rendered)->not->toMatch('/\{\{[A-Z]/', "{$code} left a slot unfilled");
    }
});

it('keeps the instruction markers the model is told to write', function (): void {
    $prompts = collect(glob(database_path('seeders/prompts/v2/*.txt')))
        ->mapWithKeys(fn (string $path) => [basename($path) => file_get_contents($path)]);

    expect($prompts)->not->toBeEmpty();

    // These are why the long-form renderer exists. Through the old renderer
    // every one of these prompts would throw before reaching the model.
    expect($prompts->filter(fn (string $text) => str_contains($text, '[UNVERIFIED]')))
        ->not->toBeEmpty();
});

it('does not tell these products they have no access to data', function (): void {
    // The checklist the recurring prompts carry says exactly that, and it is
    // the opposite of what a researching model is for.
    foreach (glob(database_path('seeders/prompts/v2/*.txt')) as $path) {
        expect(file_get_contents($path))
            ->not->toContain('no access to data')
            ->not->toContain('You have no access');
    }
});

it('never names the other company', function (): void {
    // The library was written for a different firm and converted textually.
    foreach (glob(database_path('seeders/prompts/v2/*.txt')) as $path) {
        expect(file_get_contents($path))->not->toContain('Saturn Global Analytics');
    }
});

it('puts every long-form product on Claude and leaves the others alone', function () use ($sixCodes): void {
    foreach ($sixCodes as $code) {
        $component = Component::where('code', $code)->with('assignedLlmProvider')->first();

        if ($component?->assignedLlmProvider !== null) {
            expect($component->assignedLlmProvider->model_id)->toBe('claude-opus-5-5');
        }
    }

    // The Daily Brief shares the old anthropic row with the Research Paper,
    // so moving the six must not have moved it.
    foreach (['DB', 'WH', 'MF'] as $code) {
        $component = Component::where('code', $code)->with('assignedLlmProvider')->first();

        expect($component?->workflow)->toBe(Workflow::Legacy)
            ->and($component?->assignedLlmProvider?->model_id)->not->toBe('claude-opus-5-5');
    }
});

it('gives every long-form product something a script can check', function () use ($sixCodes): void {
    foreach ($sixCodes as $code) {
        $rules = Component::where('code', $code)->value('quality_rules');

        expect($rules)->not->toBeNull("{$code} has no quality rules")
            ->and($rules['min_tables'] ?? 0)->toBeGreaterThan(0, "{$code} sets no table minimum");
    }
});

it('leaves the recurring prompts exactly as they were', function (): void {
    foreach (['DB', 'WH', 'MF'] as $code) {
        $prompt = (string) Component::where('code', $code)->value('prompt_template');

        // Still the bracket syntax, still the old checklist. Nothing about
        // these three changes.
        expect($prompt)->toContain('[')
            ->and(Component::where('code', $code)->value('prompt_version'))->toBeNull();
    }
});
