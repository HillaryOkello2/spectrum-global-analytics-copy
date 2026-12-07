<?php

use App\Services\Generation\LongFormPromptPack;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Install the client's six long-form prompts and the settings they need.
 *
 * A data migration, not a seeder run. `ComponentSeeder` rewrites every column
 * it knows about, and production's component rows carry hand-edited prompts,
 * provider assignments and queue names that have to survive — its own notes
 * say not to run it there. This writes six rows and only the columns listed.
 *
 * The prompts themselves live in `database/seeders/prompts/v2/`, read at
 * migration time so the files stay the source of truth. A newer version from
 * the client replaces the file and bumps `prompt_version`.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Nothing to configure. A fresh database is seeded, not migrated
        // into shape: ComponentSeeder installs the same pack. Running on an
        // empty table would leave a provider row behind that nothing uses —
        // in every test database, among other places.
        if (! DB::table('components')->whereIn('code', LongFormPromptPack::codes())->exists()) {
            return;
        }

        $provider = $this->longFormProvider();

        foreach (LongFormPromptPack::codes() as $code) {
            $attributes = LongFormPromptPack::attributesFor($code);

            if ($attributes === null) {
                // The prompt file did not ship with this deploy. Leaving the
                // old prompt in place is far better than blanking a
                // component's only instruction.
                continue;
            }

            // The model would encode the array columns; this writes raw rows,
            // so they are encoded here.
            foreach (['variables', 'default_variables', 'quality_rules'] as $json) {
                if (isset($attributes[$json])) {
                    $attributes[$json] = json_encode($attributes[$json]);
                }
            }

            if ($provider !== null) {
                $attributes['assigned_llm_provider_id'] = $provider;
            }

            DB::table('components')->where('code', $code)->update($attributes);
        }
    }

    public function down(): void
    {
        DB::table('components')
            ->whereIn('code', LongFormPromptPack::codes())
            ->update(['prompt_version' => null, 'quality_rules' => null, 'default_variables' => null]);
    }

    /**
     * A provider row of their own.
     *
     * The six are specified on Claude Opus 5.5. The Daily Brief shares the
     * existing `anthropic` row with the Research Paper today, so pointing
     * that row at a new model would silently change a product the client did
     * not ask to change. A separate row keeps the two apart.
     */
    private function longFormProvider(): ?int
    {
        $model = config('llm.longform.model', 'claude-opus-5-5');

        $existing = DB::table('llm_providers')->where('model_id', $model)->value('id');

        if ($existing !== null) {
            return (int) $existing;
        }

        return (int) DB::table('llm_providers')->insertGetId([
            // Written by hand rather than through the model, so the migration
            // does not depend on a model whose fillable list may change.
            'public_id' => (string) Str::uuid(),
            'name' => 'Claude Opus 5.5 (long-form)',
            'vendor' => 'Anthropic',
            'driver' => 'anthropic',
            'model_id' => $model,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
};
