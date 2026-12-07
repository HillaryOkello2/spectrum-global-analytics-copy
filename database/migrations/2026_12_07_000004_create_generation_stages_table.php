<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per step of a long-form document.
     *
     * The reason this table exists is recovery. A book is roughly forty model
     * calls over about two hours, at a measured cost of $43; the client's own
     * test run was interrupted three times. Without a saved row per step, an
     * interruption means paying for the whole book again. With one, the task
     * resumes at the first unfinished stage and the finished chapters are
     * never re-billed.
     *
     * Two columns are deliberately never overwritten. `output` holds the text
     * as the model first wrote it, and `final_output` holds it after audit
     * fixes — so a proofreader who doubts a correction can see both, and a
     * fix applied in error can be undone without regenerating anything.
     */
    public function up(): void
    {
        Schema::create('generation_stages', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('generation_task_id')->constrained()->cascadeOnDelete();

            // intake, blueprint, chapter, matter, draft, part, audit, polish,
            // assemble. Not an enum column: adding a step should be a code
            // change, not an ALTER on a live table.
            $table->string('key', 20);

            // Which chapter, which part, which audit section. 0 for the
            // stages a document has only one of.
            $table->unsignedSmallInteger('sequence')->default(0);

            $table->string('status', 12)->default('pending');

            // Exactly what was sent. A document the client questions months
            // later cannot be explained from a prompt template that has been
            // edited twice since.
            $table->longText('prompt_snapshot')->nullable();

            // Reader text, as first written. Never overwritten.
            $table->longText('output')->nullable();

            // After audit fixes. Null until the fixes are applied.
            $table->longText('final_output')->nullable();

            // A book chapter ends with a continuity ledger: what it
            // established, what it promised later chapters. Every later
            // chapter is given all of them, which is what keeps a
            // fresh-conversation book coherent.
            $table->longText('ledger')->nullable();

            // The audit's own report. Working paper: never published, shown
            // to the proofreader.
            $table->longText('audit_report')->nullable();

            // Tokens in four bands, searches, fetches, cost, model, stop
            // reason, pauses, continuations.
            $table->json('usage')->nullable();

            $table->unsignedTinyInteger('attempts')->default(0);
            $table->text('error')->nullable();

            // Blueprint only: when the script's checks passed, and what they
            // found. There is no human approval step — the client asked for a
            // fully automatic pipeline — so this is the record that it was
            // checked at all.
            $table->timestamp('auto_approved_at')->nullable();
            $table->json('check_results')->nullable();

            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            // One row per step per task: the uniqueness that makes the stage
            // job safe to run twice. A duplicate dispatch collides here
            // instead of buying a second chapter.
            $table->unique(['generation_task_id', 'key', 'sequence']);

            // "The first unfinished stage of this task", which is what resume
            // asks on every tick.
            $table->index(['generation_task_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('generation_stages');
    }
};
