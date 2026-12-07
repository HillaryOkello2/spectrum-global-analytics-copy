<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per correction the audit asked for.
     *
     * This is what replaces the rewrite. Today a RED LIGHT verdict sends the
     * whole document back to be written again, which is affordable for a
     * daily brief and impossible for a 165-page book — and throws away every
     * correct page to fix one wrong table.
     *
     * Instead the audit returns exact find-and-replace pairs. The client's
     * test run produced 397 of them for one book; 396 applied cleanly and
     * the remaining one changed nothing.
     *
     * A fix is applied only when its `find` text occurs exactly once in the
     * target. Zero occurrences means the audit quoted text that is not there;
     * two means the replacement would be ambiguous. Either way it is recorded
     * as skipped with the reason and shown to the proofreader, because a fix
     * silently not applied is a known error shipped as if it were corrected.
     */
    public function up(): void
    {
        Schema::create('audit_fixes', function (Blueprint $table) {
            $table->id();

            // The audit stage that asked for it.
            $table->foreignId('generation_stage_id')->constrained()->cascadeOnDelete();

            // The stage whose text it changes — a chapter, a part, the
            // matter. Nullable so a fix naming a target we cannot resolve is
            // still recorded rather than dropped.
            $table->foreignId('target_stage_id')->nullable()
                ->constrained('generation_stages')->nullOnDelete();

            // As written by the audit: "chapter-3", "part-b", "matter".
            $table->string('target', 40);

            $table->longText('find');
            $table->longText('replace');

            // The source or the rule behind the correction. Goes to the
            // proofreader, who has to judge a change they did not make.
            $table->text('reason')->nullable();

            // applied | skipped
            $table->string('status', 12)->default('applied');

            // not_found | ambiguous | no_change | unknown_target
            $table->string('skip_reason', 32)->nullable();

            // The audit's own ranking. A skipped Priority 1 fix triggers a
            // re-audit of that part rather than going out as it is.
            $table->unsignedTinyInteger('priority')->nullable();

            $table->timestamps();

            $table->index(['generation_stage_id', 'status']);
            $table->index('target_stage_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_fixes');
    }
};
