<?php

use App\Models\Component;
use App\Models\LlmProvider;
use App\Models\User;
use Database\Seeders\ComponentSeeder;
use Database\Seeders\LlmProviderSeeder;

function adminUser(): User
{
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    return $admin;
}

it('returns the component-to-LLM assignment map for admins', function (): void {
    $this->seed([LlmProviderSeeder::class, ComponentSeeder::class]);

    $response = $this->actingAs(adminUser())
        ->getJson(route('api.admin.llm-providers.index'))
        ->assertOk()
        // Seven: the six vendors, plus a second Anthropic row for the
        // long-form products. They run on a different model from the Daily
        // Brief, and one row cannot hold two models.
        ->assertJsonCount(7, 'data')
        ->assertJsonStructure([
            // `components` is listed without a shape: a provider with none
            // assigned — GPT-4o, and whichever row sorts first — is a valid
            // row, and the mapping below is the real assertion.
            'data' => [
                ['publicId', 'name', 'vendor', 'modelId', 'isActive', 'components'],
            ],
        ]);

    // Every seeded component appears under exactly one provider (permanent 1:1 binding).
    $mappedComponentCodes = collect($response->json('data'))
        ->flatMap(fn ($provider) => collect($provider['components'])->pluck('code'))
        ->sort()
        ->values();

    // Abstract Papers is not in the map: it runs no model, having nothing to
    // generate.
    expect($mappedComponentCodes->count())->toBe(Component::generating()->count())
        ->and($mappedComponentCodes->unique()->count())->toBe(Component::generating()->count())
        ->and($mappedComponentCodes)->not->toContain('AP');
});

it('forbids subscribers from viewing the LLM map', function (): void {
    LlmProvider::factory()->create();

    $subscriber = User::factory()->create();
    $subscriber->assignRole('subscriber');

    $this->actingAs($subscriber)
        ->getJson(route('api.admin.llm-providers.index'))
        ->assertForbidden();
});

it('rejects unauthenticated access', function (): void {
    $this->getJson(route('api.admin.llm-providers.index'))->assertUnauthorized();
});
