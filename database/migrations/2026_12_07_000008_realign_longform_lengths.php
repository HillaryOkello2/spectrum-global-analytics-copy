<?php

use App\Services\Generation\LongFormPromptPack;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Put the length rules back where the client's own library says they are.
 *
 * The implementation document derived the essay's range from the target
 * variable — 4,500 words plus or minus ten per cent, so 4,050 to 4,950. The
 * client's library states the product's length directly: **4,000 to 6,000
 * words, about 10 to 14 pages**. The derived band is a third of the width of
 * the real one, and the first live essay was reported as over-length at
 * 5,277 words when the client would have called it normal.
 *
 * The targets move too. A model told "about 4,500 words" writes about 4,500
 * words; it was being asked for the bottom of the range and delivering it.
 *
 * Only the two columns this touches are written. Everything else on these
 * rows — hand-edited prompts, queues, provider assignments — is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (LongFormPromptPack::codes() as $code) {
            $settings = LongFormPromptPack::SETTINGS[$code];

            DB::table('components')->where('code', $code)->update([
                'quality_rules' => json_encode($settings['rules']),
                'default_variables' => json_encode($settings['defaults']),
                'prompt_version' => LongFormPromptPack::VERSION,
            ]);
        }
    }

    public function down(): void
    {
        // The previous values were narrower than the client's specification
        // and rejected documents the client would accept. Restoring them
        // would be restoring the fault, so this does nothing.
    }
};
