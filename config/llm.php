<?php

return [

    /*
    |--------------------------------------------------------------------------
    | LLM Provider Drivers
    |--------------------------------------------------------------------------
    |
    | One entry per llm_providers.driver value. `client` selects the HTTP driver
    | implementation. Set LLM_FAKE=true to route every provider to the fake
    | client (local dev / CI — no API keys or network needed).
    |
    | `max_tokens` is the output ceiling. It has to be generous: these documents
    | are long-form, and on a reasoning model the budget is shared with the
    | thinking tokens — too low and the model spends the whole allowance
    | thinking and returns no text at all. Defaults are per-vendor because the
    | hard ceilings differ; LLM_MAX_TOKENS overrides all of them.
    |
    | `timeout` is likewise per-request, not per-run: a 56-page Research Paper
    | is minutes of streaming, not seconds.
    |
    */

    'fake' => env('LLM_FAKE', env('APP_ENV') !== 'production'),

    /*
    | What verdict the fake driver's QA auditor returns. The verdict is acted
    | on now (config/qa.php), so the stub has to be able to produce a failing
    | one or the gate cannot be exercised without spending credit.
    |
    |   green     — always passes (default)
    |   red       — always fails: drives the gate through to `qa_failed`
    |   first_red — fails the first draft, passes the rewrite: drives the whole
    |               QA → revision → re-audit loop
    */

    'fake_qa_verdict' => env('LLM_FAKE_QA_VERDICT', 'green'),

    /*
    | The per-request HTTP timeout every driver below defaults to, kept at the
    | top level as well so the queue jobs can give themselves a longer leash
    | than the call they are waiting on. A worker whose timeout is shorter than
    | the HTTP call SIGKILLs itself mid-generation — exit 137, credit spent,
    | nothing written.
    */

    'timeout' => (int) env('LLM_TIMEOUT', 600),

    'drivers' => [
        'anthropic' => [
            'client' => 'anthropic',
            'base_url' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com'),
            'api_key' => env('ANTHROPIC_API_KEY'),
            'max_tokens' => (int) env('LLM_MAX_TOKENS', 32000),
            'timeout' => (int) env('LLM_TIMEOUT', 600),
            // Reasoning is off by default. On Sonnet 5 it is on unless asked
            // otherwise, shares the max_tokens budget with the answer, and has
            // no cap of its own — a long document prompt can spend the entire
            // allowance thinking and come back with no text at all.
            // 'adaptive' re-enables it, bounded by output_config.effort.
            'thinking' => env('ANTHROPIC_THINKING', 'disabled'),
            'effort' => env('ANTHROPIC_EFFORT', 'medium'),
        ],
        'gemini' => [
            'client' => 'gemini',
            'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com'),
            'api_key' => env('GEMINI_API_KEY'),
            'max_tokens' => (int) env('LLM_MAX_TOKENS', 32000),
            'timeout' => (int) env('LLM_TIMEOUT', 600),
            // Gemini thinks by default and pays for it out of maxOutputTokens,
            // like DeepSeek and Kimi. Which control works depends on the model:
            // 3.6-flash takes thinkingLevel "minimal" (thinking fully off) but
            // rejects a budget of 0; 3.7-flash rejects "minimal", ignores a
            // budget of 0, and honours only a positive budget as a cap. The
            // level wins when both are set. See GeminiClient::thinkingOptions().
            'thinking_level' => env('GEMINI_THINKING_LEVEL', 'minimal'),
            'thinking_budget' => env('GEMINI_THINKING_BUDGET'),
        ],
        'openai' => [
            'client' => 'openai-compatible',
            'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
            'api_key' => env('OPENAI_API_KEY'),
            'max_tokens' => (int) env('LLM_MAX_TOKENS', 16000),
            'timeout' => (int) env('LLM_TIMEOUT', 600),
        ],
        'deepseek' => [
            'client' => 'openai-compatible',
            'base_url' => env('DEEPSEEK_BASE_URL', 'https://api.deepseek.com/v1'),
            'api_key' => env('DEEPSEEK_API_KEY'),
            'max_tokens' => (int) env('LLM_MAX_TOKENS', 8000),
            'timeout' => (int) env('LLM_TIMEOUT', 600),
            // DeepSeek reasons by default, and pays for it out of max_tokens:
            // V4 Pro spent all 8,000 on a CC brief without writing a word
            // (2026-09-10), and was billed for them. Off by default; set
            // 'enabled' to turn it back on.
            'thinking' => env('DEEPSEEK_THINKING', 'disabled'),
        ],
        'moonshot' => [
            'client' => 'openai-compatible',
            'base_url' => env('MOONSHOT_BASE_URL', 'https://api.moonshot.ai/v1'),
            'api_key' => env('MOONSHOT_API_KEY'),
            'max_tokens' => (int) env('LLM_MAX_TOKENS', 16000),
            'timeout' => (int) env('LLM_TIMEOUT', 600),
            // Same trap as DeepSeek, and the same switch: Kimi K2.6 spent 15,999
            // of 16,000 tokens reasoning on an ES essay and wrote nothing
            // (2026-09-10). Off by default; set 'enabled' to turn it back on.
            'thinking' => env('MOONSHOT_THINKING', 'disabled'),
        ],
        'minimax' => [
            'client' => 'openai-compatible',
            'base_url' => env('MINIMAX_BASE_URL', 'https://api.minimax.io/v1'),
            'api_key' => env('MINIMAX_API_KEY'),
            'max_tokens' => (int) env('LLM_MAX_TOKENS', 16000),
            'timeout' => (int) env('LLM_TIMEOUT', 600),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Health monitoring
    |--------------------------------------------------------------------------
    |
    | Backs GET /admin/analytics/llm-health. Every number on that dashboard
    | comes from llm_call_logs, written by LlmCallRecorder around each attempt
    | — there is no other record that a model was ever called.
    |
    | The thresholds below are the documented status rules. They are env-driven
    | because the right numbers are a matter of what the vendors actually do,
    | and that is learned in production, not decided here.
    |
    */

    'health' => [

        // The dashboard polls every 30s; a short cache keeps a burst of admins
        // off the aggregate queries without the panel ever looking stale.
        'cache_seconds' => (int) env('LLM_HEALTH_CACHE_SECONDS', 15),

        // The rolling window every count on the dashboard is taken over.
        'window_hours' => (int) env('LLM_HEALTH_WINDOW_HOURS', 24),

        // Most recent failures returned per provider.
        'recent_errors' => (int) env('LLM_HEALTH_RECENT_ERRORS', 20),

        // Floor is 7 days: the degraded-latency rule compares the window
        // against the provider's own 7-day average.
        'retention_days' => (int) env('LLM_CALL_LOG_RETENTION_DAYS', 30),

        // `down`: this many consecutive real calls failed, newest first.
        'down_consecutive_failures' => (int) env('LLM_HEALTH_DOWN_FAILURES', 5),

        // `degraded`: share of failed calls in the window, 0.10 = 10%.
        'degraded_error_rate' => (float) env('LLM_HEALTH_DEGRADED_ERROR_RATE', 0.10),

        // `degraded`: window latency this many times the 7-day average.
        'degraded_latency_multiple' => (float) env('LLM_HEALTH_DEGRADED_LATENCY_MULTIPLE', 2.0),

        // Below these sample sizes the latency comparison is noise, not signal:
        // two slow calls on a quiet provider are not a degradation.
        'latency_min_window_calls' => (int) env('LLM_HEALTH_LATENCY_MIN_WINDOW', 3),
        'latency_min_baseline_calls' => (int) env('LLM_HEALTH_LATENCY_MIN_BASELINE', 10),

        'probe' => [
            // Scheduled llm:probe. Off in local/testing by default — there is
            // nothing to learn from probing the fake driver on a timer.
            'enabled' => (bool) env('LLM_PROBE_ENABLED', env('APP_ENV') === 'production'),

            // One token of output, on the shortest prompt that still proves the
            // credentials and the endpoint are good.
            'prompt' => env('LLM_PROBE_PROMPT', 'Reply with: OK'),
            'max_tokens' => (int) env('LLM_PROBE_MAX_TOKENS', 5),

            // Deliberately short. A probe is a liveness check; a provider that
            // needs 10 minutes to emit one token is not live.
            'timeout' => (int) env('LLM_PROBE_TIMEOUT', 30),
        ],

        // Credit / balance signal on each health node.
        // DeepSeek, Moonshot and MiniMax expose a balance HTTP endpoint; the
        // others (Anthropic, Gemini, OpenAI) do not on a normal API key, so
        // their `credits` block is inferred from 402 / "insufficient balance"
        // style probe and call failures instead.
        'credits' => [
            'balance_drivers' => ['deepseek', 'moonshot', 'minimax'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Long-form generation
    |--------------------------------------------------------------------------
    |
    | The six client products are written by a different kind of call from the
    | one the drivers above make: minutes long, streamed, with the model doing
    | its own web research, and billed by the token at a scale where a single
    | document costs more than a month of the others put together.
    |
    | Deliberately separate from `drivers.anthropic`. The Daily Brief and the
    | Research Paper share that row today, and nothing here may change what the
    | recurring products send.
    |
    */

    'longform' => [

        // Opus 5.5. Named in full: an id with a date suffix is not a model.
        'model' => env('LONGFORM_MODEL', 'claude-opus-5-5'),

        /*
         * Which way we reach the model.
         *
         *   api          — the Messages API through the Anthropic SDK. Bills
         *                  a Console balance. The real target.
         *   claude-code  — shells out to the Claude Code CLI, which runs on
         *                  a claude.ai subscription. No Console balance
         *                  needed, and no cost per document; what it costs
         *                  instead is the subscription's weekly allowance,
         *                  plus the CLI's own system prompt on every call.
         *
         * The seam is one interface, so nothing above it changes.
         */
        'transport' => env('LONGFORM_TRANSPORT', 'api'),

        // Where the CLI lives, when the transport is claude-code. A queue
        // worker's PATH is rarely a login shell's.
        'cli' => env('LONGFORM_CLI', 'claude'),

        // A Claude Code config directory of its own, so generation runs on
        // the work account's allowance rather than whoever is signed in on
        // the machine. Sign in once with:
        //   CLAUDE_CONFIG_DIR=/path/to/dir claude   then /login
        'cli_config_dir' => env('LONGFORM_CLI_CONFIG_DIR'),

        /*
         * Streaming is not optional at this size. The SDK requires it above
         * roughly 16k output tokens, because a non-streamed request of this
         * length outlives the HTTP timeout and is lost after it has been paid
         * for. One audit part in the client's test run returned 47.6k tokens.
         */
        'max_tokens' => (int) env('LONGFORM_MAX_TOKENS', 64000),

        /*
         * How hard the model works. On this model it is the only control:
         * `thinking` is rejected outright — both `disabled` and a token budget
         * return HTTP 400 at every effort level — so nothing here may send it.
         *
         * The model's own default is `medium`, one step below what this work
         * wants, so it is always set explicitly. Measure before raising it:
         * effort buys quality on hard problems and spends tokens on easy ones.
         */
        'effort' => env('LONGFORM_EFFORT', 'high'),

        /*
         * The research tools. Dated tool types, like model ids: an older pair
         * is a different tool with different behaviour, and the API rejects a
         * version the model does not know.
         *
         * Web fetch only opens a URL already present in the conversation, so
         * it is useful only after a search has put one there. That is the
         * intended shape and not a limitation to work around.
         *
         * `max_uses` is a per-request ceiling. Whether it resets after the
         * server pauses a turn is not something we can see from here, so the
         * runner counts uses across the whole stage as well.
         */
        'tools' => [
            'enabled' => (bool) env('LONGFORM_TOOLS_ENABLED', true),
            'search_type' => env('LONGFORM_SEARCH_TOOL', 'web_search_20260318'),
            'fetch_type' => env('LONGFORM_FETCH_TOOL', 'web_fetch_20260318'),
            'max_searches' => (int) env('LONGFORM_MAX_SEARCHES', 40),
            'max_fetches' => (int) env('LONGFORM_MAX_FETCHES', 60),
        ],

        /*
         * A book sends the same prompt, blueprint and ledgers at the head of
         * every chapter request. Cached, that prefix costs a tenth of its read
         * price; uncached it is bought again fourteen times. The hour-long TTL
         * covers a book written back to back.
         */
        'cache_ttl' => env('LONGFORM_CACHE_TTL', '1h'),

        /*
         * Ceilings on the two loops the model can put us in.
         *
         * `pause_turn` is normal — the server pauses a turn after about ten
         * internal tool rounds and expects the conversation resent unchanged.
         * `CONTINUE` is the prompts' own convention for a reply that ran out
         * of room. Both are legitimate; neither may run forever.
         */
        'max_pauses' => (int) env('LONGFORM_MAX_PAUSES', 12),
        'max_continues' => (int) env('LONGFORM_MAX_CONTINUES', 6),

        /*
         * Segments shorter than this, written between tool calls, are the
         * model talking to itself about its research rather than writing the
         * document. Measured in words.
         */
        'min_segment_words' => (int) env('LONGFORM_MIN_SEGMENT_WORDS', 150),

        /*
         * How long one stage may take, end to end. The client's longest
         * measured stage was 560 seconds through a different client; the queue
         * job's own timeout must sit above this, and the queue's retry_after
         * above that.
         */
        'timeout' => (int) env('LONGFORM_TIMEOUT', 1800),

        /*
         * How long a stage may keep asking to be run again.
         *
         * A pause for the subscription allowance is not a failed attempt, but
         * the queue counts it as one, so a stage that waits out a five-hour
         * window needs the clock rather than an attempt count to judge it.
         * Wide enough for a book, which is thirty-odd calls across however
         * many windows it takes.
         */
        'resume_window_hours' => (int) env('LONGFORM_RESUME_WINDOW_HOURS', 48),

        /*
         * List prices per million tokens, and per thousand searches. Kept in
         * config because they change without warning and a wrong number here
         * silently misreports every spend guard. Confirm against Anthropic's
         * pricing page before trusting a total.
         *
         * Cache writes at the hour-long TTL cost twice the input rate; cache
         * reads a twentieth of it.
         */
        'pricing' => [
            'input_per_mtok' => (float) env('LONGFORM_PRICE_INPUT', 4.00),
            'output_per_mtok' => (float) env('LONGFORM_PRICE_OUTPUT', 20.00),
            'cache_read_per_mtok' => (float) env('LONGFORM_PRICE_CACHE_READ', 0.20),
            'cache_write_per_mtok' => (float) env('LONGFORM_PRICE_CACHE_WRITE', 8.00),
            'search_per_thousand' => (float) env('LONGFORM_PRICE_SEARCH', 10.00),
        ],
    ],

];
