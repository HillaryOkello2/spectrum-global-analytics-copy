<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What each call used and cost.
 *
 * The log records latency and whether a call worked, which answered the
 * question it was built for — is this provider up. It cannot answer the
 * question long-form raises: where did the money go. Four token bands,
 * because they are priced in four bands, plus the searches, which are billed
 * per thousand and so are invisible to anything that counts only tokens.
 *
 * Additive and guarded per column: the table holds production history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('llm_call_logs', function (Blueprint $table): void {
            if (! Schema::hasColumn('llm_call_logs', 'input_tokens')) {
                $table->unsignedInteger('input_tokens')->nullable()->after('latency_ms');
            }

            if (! Schema::hasColumn('llm_call_logs', 'output_tokens')) {
                $table->unsignedInteger('output_tokens')->nullable()->after('input_tokens');
            }

            if (! Schema::hasColumn('llm_call_logs', 'cache_read_tokens')) {
                $table->unsignedInteger('cache_read_tokens')->nullable()->after('output_tokens');
            }

            if (! Schema::hasColumn('llm_call_logs', 'cache_write_tokens')) {
                $table->unsignedInteger('cache_write_tokens')->nullable()->after('cache_read_tokens');
            }

            if (! Schema::hasColumn('llm_call_logs', 'searches')) {
                $table->unsignedSmallInteger('searches')->nullable()->after('cache_write_tokens');
            }

            if (! Schema::hasColumn('llm_call_logs', 'cost_usd')) {
                $table->decimal('cost_usd', 10, 4)->nullable()->after('searches');
            }

            if (! Schema::hasColumn('llm_call_logs', 'stop_reason')) {
                // The field the old driver read only when the text was empty,
                // which is how a truncated document was stored as finished.
                $table->string('stop_reason', 24)->nullable()->after('cost_usd');
            }

            if (! Schema::hasColumn('llm_call_logs', 'generation_stage_id')) {
                $table->foreignId('generation_stage_id')->nullable()->after('llm_provider_id')
                    ->constrained('generation_stages')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('llm_call_logs', function (Blueprint $table): void {
            if (Schema::hasColumn('llm_call_logs', 'generation_stage_id')) {
                $table->dropConstrainedForeignId('generation_stage_id');
            }

            foreach (['stop_reason', 'cost_usd', 'searches', 'cache_write_tokens',
                'cache_read_tokens', 'output_tokens', 'input_tokens'] as $column) {
                if (Schema::hasColumn('llm_call_logs', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
