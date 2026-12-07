<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which pipeline a component's documents go through, and the settings that
 * pipeline needs.
 *
 * Additive and guarded per column: production carries live component rows that
 * were edited by hand, and `ComponentSeeder` must not be re-run there. Every
 * existing row keeps `legacy`, which is what it has always done.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('components', function (Blueprint $table): void {
            if (! Schema::hasColumn('components', 'workflow')) {
                // Not an enum column: a new workflow should be a code change
                // and a data migration, never an ALTER on a live table.
                $table->string('workflow', 16)
                    ->default('legacy')
                    ->after('is_virtual');
            }

            if (! Schema::hasColumn('components', 'prompt_version')) {
                // The client has said newer prompts are coming. A document
                // records which version wrote it, so a complaint about quality
                // can be traced to the wording that produced it.
                $table->string('prompt_version', 32)->nullable()->after('prompt_template');
            }

            if (! Schema::hasColumn('components', 'default_variables')) {
                // Values a topic does not have to carry: word counts, chapter
                // counts, horizons. Merged under the topic's own variables.
                $table->json('default_variables')->nullable()->after('fixed_variables');
            }

            if (! Schema::hasColumn('components', 'quality_rules')) {
                // Word ranges, table minimums and required sections, checked by
                // script after assembly rather than asked of the model.
                $table->json('quality_rules')->nullable()->after('default_variables');
            }
        });
    }

    public function down(): void
    {
        Schema::table('components', function (Blueprint $table): void {
            foreach (['quality_rules', 'default_variables', 'prompt_version', 'workflow'] as $column) {
                if (Schema::hasColumn('components', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
