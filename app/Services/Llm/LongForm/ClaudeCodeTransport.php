<?php

namespace App\Services\Llm\LongForm;

use App\Exceptions\LongFormStageException;
use App\Services\Llm\LongForm\Contracts\MessagesTransport;
use App\Services\Llm\LongForm\DTOs\LongFormUsage;
use App\Services\Llm\LongForm\DTOs\StageResponse;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Generates through the Claude Code CLI instead of the Messages API.
 *
 * Why this exists: the Messages API bills a Console balance, and the account
 * funding this project is a claude.ai subscription, which funds Claude Code
 * and nothing else. Driving the CLI is the only route that reaches Opus 5.5
 * on that subscription without lifting credentials out of a credential store
 * and pretending to be a different client.
 *
 * It is a stand-in, not a replacement, and three things are worth knowing
 * before anyone relies on it:
 *
 * - **Every call carries the CLI's own system prompt.** A four-token answer
 *   measured 18,677 cache-creation tokens of harness. Forty calls of a book
 *   is most of a megabyte of overhead that the API path does not pay. On a
 *   weekly subscription allowance that is the binding constraint, not the
 *   document.
 * - **`--bare` is deliberately not used.** It forces ANTHROPIC_API_KEY auth,
 *   which is the Console balance again — exactly what this avoids.
 * - **Costs it reports are list prices, not charges.** `total_cost_usd` is
 *   what the same tokens would have cost on the API. Recording it keeps the
 *   spend guards meaningful and comparable with the API path; nobody is
 *   billed it.
 *
 * Switch with LONGFORM_TRANSPORT=claude-code.
 */
class ClaudeCodeTransport implements MessagesTransport
{
    /**
     * The CLI is an agent by default, with file and shell tools. A document
     * generator needs research and nothing else: no Bash, no Edit, no Read
     * of a repository that has nothing to do with the brief.
     */
    private const TOOLS = 'WebSearch,WebFetch';

    /**
     * Credentials removed from the child process.
     *
     * Laravel exports .env into the environment, so ANTHROPIC_API_KEY is set
     * for anything this process starts — and the CLI prefers a key over a
     * claude.ai login. Left in place it reaches for the Console balance,
     * which is the account this transport exists to avoid, and the call
     * fails on credit rather than running on the subscription.
     *
     * `false` removes a variable rather than blanking it: an empty string is
     * still a value, and the CLI would treat it as a key that does not work.
     *
     * @var array<string, bool>
     */
    private const ENVIRONMENT = [
        'ANTHROPIC_API_KEY' => false,
        'ANTHROPIC_AUTH_TOKEN' => false,
    ];

    /**
     * Which Claude Code login this uses.
     *
     * Set LONGFORM_CLI_CONFIG_DIR to a directory of its own and sign in
     * there once; the CLI keeps its credentials and sessions per config
     * directory, so generation draws on that account's allowance and not on
     * whichever account a developer happens to be signed into on this
     * machine. Unset, it inherits the default login — which is almost
     * certainly a person's own.
     */
    private function environment(): array
    {
        $directory = config('llm.longform.cli_config_dir');

        return blank($directory)
            ? self::ENVIRONMENT
            : [...self::ENVIRONMENT, 'CLAUDE_CONFIG_DIR' => (string) $directory];
    }

    public function send(array $messages, array $system = []): StageResponse
    {
        $config = config('llm.longform');

        $process = new Process(
            $this->command($system, $config),
            // A directory of its own. The CLI reads the directory it runs in
            // for context, and this one is empty on purpose.
            cwd: $this->workspace(),
            env: $this->environment(),
            // The prompt goes in on stdin. See command() for why it cannot
            // travel as an argument.
            input: $this->transcript($messages),
            timeout: (int) $config['timeout'],
        );

        try {
            $process->run();
        } catch (ProcessTimedOutException $e) {
            throw LongFormStageException::unavailable(
                'The Claude Code call timed out after '.$config['timeout'].' seconds.'
            );
        }

        if (! $process->isSuccessful()) {
            throw $this->classify(trim($process->getErrorOutput() ?: $process->getOutput()));
        }

        return $this->normalise($process->getOutput());
    }

    /**
     * The command, without the prompt — that arrives on stdin.
     *
     * @param  array<int, array<string, mixed>>  $system
     * @param  array<string, mixed>  $config
     * @return array<int, string>
     */
    public function command(array $system, array $config): array
    {
        $command = [
            config('llm.longform.cli', 'claude'),
            '--print',
            '--output-format', 'json',
            '--model', $config['model'],
            // Research only. Named explicitly rather than left to the
            // default set, which includes shell and file access.
            '--tools', $config['tools']['enabled'] ? self::TOOLS : '',
        ];

        if ($config['tools']['enabled']) {
            // Making a tool available is not the same as allowing it. With
            // only --tools the model asks, nothing answers, and it writes
            // the document from memory instead — which is exactly what the
            // first live run produced: thirty-two [VERIFY] markers, no
            // searches, and a note that it had no access to live sources.
            $command[] = '--allowedTools';
            $command[] = 'WebSearch';
            $command[] = 'WebFetch';
        }

        if ($system !== []) {
            // Replaces the CLI's coding-agent prompt rather than adding to
            // it: the agent prompt is both expensive and wrong for this.
            $command[] = '--system-prompt';
            $command[] = $this->flatten($system);
        }

        // The prompt is deliberately not here. Linux caps a single argv
        // entry at 128 KiB (MAX_ARG_STRLEN), and a book's seventh chapter
        // carries the blueprint, the ledgers and the continuity notes well
        // past that: execve returns E2BIG and the process never starts, as
        // a failure to *launch* rather than anything the model said. macOS
        // has no per-argument cap, so this passes every local test and
        // fails on the server, at whichever chapter first grows too large.
        //
        // `--print` with nothing positional reads the prompt from stdin,
        // which has no such limit.
        return $command;
    }

    /**
     * @param  array<int, array<string, mixed>>  $system
     */
    private function flatten(array $system): string
    {
        return collect($system)
            ->map(fn (array $block) => (string) ($block['text'] ?? ''))
            ->filter()
            ->implode("\n\n");
    }

    /**
     * @param  array<int, array{role: string, content: mixed}>  $messages
     */
    private function transcript(array $messages): string
    {
        if (count($messages) === 1) {
            return $this->textOf($messages[0]['content']);
        }

        return collect($messages)
            ->map(fn (array $message) => $message['role'] === 'user'
                ? $this->textOf($message['content'])
                : "Your previous reply:\n\n".$this->textOf($message['content']))
            ->implode("\n\n---\n\n");
    }

    private function textOf(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }

        return collect(is_array($content) ? $content : [])
            ->map(fn ($block) => is_array($block) ? ($block['text'] ?? '') : '')
            ->filter()
            ->implode("\n\n");
    }

    /**
     * Where the CLI runs: an empty directory, so it has no repository to
     * read and no CLAUDE.md to obey.
     */
    private function workspace(): string
    {
        $path = storage_path('app/longform-workspace');

        if (! is_dir($path)) {
            mkdir($path, 0775, true);
        }

        return $path;
    }

    private function classify(string $error): LongFormStageException
    {
        $lower = strtolower($error);

        return match (true) {
            // The subscription's allowance, in any of the words the CLI
            // uses for it. Measured wording: "You've hit your 5-hour limit ·
            // resets 6pm (Africa/Nairobi)" — which contains neither "usage
            // limit" nor "rate limit", so matching only those failed a book
            // hard when all it had to do was wait for the reset.
            $this->isAllowanceExhausted($lower) => LongFormStageException::unavailable(
                'The subscription allowance is spent; this resumes when it resets. '.$error,
                $this->secondsUntilReset($error),
            ),
            str_contains($lower, 'not logged in') || str_contains($lower, 'authentication') => new LongFormStageException($this->signInInstruction()),
            default => new LongFormStageException('Claude Code failed: '.$error),
        };
    }

    /**
     * How to fix a missing login, naming the account this is supposed to
     * use. Without the directory in the message, the obvious response is to
     * sign in on the default login — which is whoever owns the laptop, and
     * spends their personal allowance on the client's documents.
     */
    private function signInInstruction(): string
    {
        $directory = config('llm.longform.cli_config_dir');

        return $directory === null
            ? 'Claude Code is not signed in on this machine. Run `claude`, then `/login`.'
            : "Claude Code is not signed in for {$directory}. Sign in once with: "
                ."CLAUDE_CONFIG_DIR={$directory} claude   then /login as the work account. "
                .'Do not sign in on the default login: that spends a personal allowance.';
    }

    /**
     * Whether the account has run out of allowance rather than gone wrong.
     *
     * A subscription has a rolling window as well as a weekly one, and the
     * rolling one is what a book meets first: blueprint plus two chapters
     * was enough to exhaust a 5-hour window on Pro.
     */
    private function isAllowanceExhausted(string $lower): bool
    {
        foreach (['usage limit', 'rate limit', 'hour limit', 'weekly limit', 'limit · resets', 'limit reached'] as $phrase) {
            if (str_contains($lower, $phrase)) {
                return true;
            }
        }

        return false;
    }

    /**
     * How long until the allowance comes back, from the message itself.
     *
     * The CLI says when it resets ("resets 6pm (Africa/Nairobi)"), which is
     * far better than guessing: a fixed backoff either wakes up too early
     * and burns an attempt, or sleeps hours longer than it needs to.
     */
    private function secondsUntilReset(string $error): ?int
    {
        if (preg_match('/resets\s+(\d{1,2})(?::(\d{2}))?\s*(am|pm)?/i', $error, $m) !== 1) {
            return null;
        }

        $hour = (int) $m[1];
        $minute = (int) ($m[2] ?? 0);
        $meridiem = strtolower($m[3] ?? '');

        if ($meridiem === 'pm' && $hour < 12) {
            $hour += 12;
        } elseif ($meridiem === 'am' && $hour === 12) {
            $hour = 0;
        }

        $timezone = preg_match('/\(([A-Za-z_]+\/[A-Za-z_]+)\)/', $error, $tz) === 1 ? $tz[1] : config('app.timezone');

        try {
            $resets = now($timezone)->setTime($hour, $minute);
        } catch (Throwable) {
            return null;
        }

        if ($resets->isPast()) {
            $resets->addDay();
        }

        // A minute's grace, so the retry does not land on the boundary.
        // Argument order matters: Carbon returns a signed difference, and
        // the other way round gives a negative delay that retries at once.
        return (int) round(now($timezone)->diffInSeconds($resets)) + 60;
    }

    private function normalise(string $output): StageResponse
    {
        $result = json_decode($output, true);

        if (! is_array($result)) {
            throw new LongFormStageException(
                'Claude Code returned something that is not JSON: '.str($output)->limit(300)
            );
        }

        $text = (string) ($result['result'] ?? '');
        $usage = $result['usage'] ?? [];
        $tools = $usage['server_tool_use'] ?? [];

        if ((isset($result['is_error']) && $result['is_error'])
            || ($result['terminal_reason'] ?? null) === 'api_error') {
            throw $this->classify($text !== '' ? $text : 'unknown error');
        }

        $stopReason = (string) ($result['stop_reason'] ?? 'end_turn');

        // A CLI that is not signed in exits cleanly, with no text and no
        // tokens. Left alone that reads as an empty document rather than a
        // missing credential, and the stage fails for the wrong reason.
        if ($text === '' && (int) ($usage['output_tokens'] ?? 0) === 0) {
            throw new LongFormStageException($this->signInInstruction());
        }

        if (($result['permission_denials'] ?? []) !== []) {
            // The model asked for a tool it was not given. Worth knowing:
            // it usually means the prompt is asking for something this
            // transport cannot do.
            Log::warning('Claude Code denied a tool the model asked for.', [
                'denials' => $result['permission_denials'],
            ]);
        }

        return new StageResponse(
            segments: $text === '' ? [] : [$text],
            stopReason: $stopReason,
            model: $this->modelOf($result),
            usage: new LongFormUsage(
                inputTokens: (int) ($usage['input_tokens'] ?? 0),
                outputTokens: (int) ($usage['output_tokens'] ?? 0),
                cacheReadTokens: (int) ($usage['cache_read_input_tokens'] ?? 0),
                cacheWriteTokens: (int) ($usage['cache_creation_input_tokens'] ?? 0),
                // Always zero on this transport, and not a sign that
                // nothing was researched. `server_tool_use` counts the
                // API's own server-side web tools; the CLI's WebSearch and
                // WebFetch are harness tools and are never reported here. A
                // run that produced 107 citations from 20 sources still
                // reads as 0. Judge research by the sources in the text.
                searches: (int) ($tools['web_search_requests'] ?? 0),
                fetches: (int) ($tools['web_fetch_requests'] ?? 0),
            ),
            // The CLI gives back text, not content blocks, so a paused turn
            // cannot be resent verbatim. It does not pause: it runs its own
            // tool loop to completion and returns the finished answer.
            assistantContent: $text,
        );
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function modelOf(array $result): string
    {
        $models = array_keys((array) ($result['modelUsage'] ?? []));

        return $models[0] ?? (string) config('llm.longform.model');
    }

    /**
     * What the same work would have cost on the API.
     *
     * Reported by the CLI on a list basis. Kept so the spend guards still
     * mean something and so the two transports can be compared; on a
     * subscription nobody is charged it.
     */
    public static function listCostOf(string $output): float
    {
        $result = json_decode($output, true);

        return is_array($result) ? (float) ($result['total_cost_usd'] ?? 0) : 0.0;
    }
}
