<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a document cost, and the ceiling it may not pass.
 *
 * A long-form book measured at roughly $43 in the client's own test run, and a
 * hundred of them would be about $4,300. A task that cannot see its own spend
 * cannot be stopped, so the figure is carried on the task itself rather than
 * worked out from the call log after the fact.
 *
 * `qa_result` also grows here. Five audit reports for one book came to 154 KB;
 * MySQL's `text` holds 64 KB and truncates the rest silently.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('generation_tasks', function (Blueprint $table): void {
            if (! Schema::hasColumn('generation_tasks', 'cost_usd')) {
                // Four decimal places: a single cheap stage is cents, and
                // rounding each one to a cent would lose a book's worth of
                // accuracy over forty calls.
                $table->decimal('cost_usd', 10, 4)->default(0)->after('attempts');
            }

            if (! Schema::hasColumn('generation_tasks', 'cost_limit_usd')) {
                // Copied from the component when the task is created, so
                // raising the config later does not retroactively lift the
                // ceiling on a task already running.
                $table->decimal('cost_limit_usd', 10, 4)->nullable()->after('cost_usd');
            }

            if (! Schema::hasColumn('generation_tasks', 'prompt_version')) {
                $table->string('prompt_version', 32)->nullable()->after('cost_limit_usd');
            }

            if (! Schema::hasColumn('generation_tasks', 'information_cutoff')) {
                // Fixed once per task. A book written over several hours must
                // not shift its idea of "today" halfway through.
                $table->date('information_cutoff')->nullable()->after('prompt_version');
            }
        });

        if (Schema::hasColumn('generation_tasks', 'qa_result')) {
            Schema::table('generation_tasks', function (Blueprint $table): void {
                $table->longText('qa_result')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        Schema::table('generation_tasks', function (Blueprint $table): void {
            foreach (['information_cutoff', 'prompt_version', 'cost_limit_usd', 'cost_usd'] as $column) {
                if (Schema::hasColumn('generation_tasks', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        // qa_result is deliberately left as longText: narrowing it would
        // truncate reports that are already stored.
    }
};
