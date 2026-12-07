<?php

use App\Enums\Workflow;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Put the six client products on their long-form workflows.
 *
 * A data migration rather than a seeder run: `ComponentSeeder` rewrites every
 * column it knows about, and production's component rows carry hand-edited
 * prompts, provider assignments and queue names that must survive. This
 * touches one column on six rows.
 *
 * Nothing changes behaviour yet. Until the stage runner exists, a long-form
 * component still generates through the one-shot path; what this does enable
 * is the scheduler guard, which must be in place *before* the client's
 * hundred-topic lists are loaded.
 */
return new class extends Migration
{
    /**
     * @var array<string, string>
     */
    private const WORKFLOWS = [
        'ES' => Workflow::Single->value,   // Analytics Essay
        'CC' => Workflow::Single->value,   // Close-Circuit Brief
        'RP' => Workflow::Single->value,   // Research Paper, with CONTINUE
        'WP' => Workflow::Parts->value,    // White Paper, three parts
        'HM' => Workflow::Parts->value,    // Crisis Simulation, three parts
        'BS' => Workflow::Book->value,     // Book, chapter by chapter
    ];

    public function up(): void
    {
        foreach (self::WORKFLOWS as $code => $workflow) {
            DB::table('components')->where('code', $code)->update(['workflow' => $workflow]);
        }
    }

    public function down(): void
    {
        DB::table('components')
            ->whereIn('code', array_keys(self::WORKFLOWS))
            ->update(['workflow' => Workflow::Legacy->value]);
    }
};
