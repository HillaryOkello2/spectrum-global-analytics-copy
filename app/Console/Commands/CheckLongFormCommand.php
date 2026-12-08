<?php

namespace App\Console\Commands;

use App\Services\Llm\LongForm\Contracts\MessagesTransport;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Whether this machine can actually generate a long-form document.
 *
 * Written for the deploy, where every one of these has a different symptom
 * and the same outcome — a stage that fails for a reason nobody can see from
 * the task board. Each check names the fix rather than the fault.
 *
 * Read-only apart from the last step, which sends one four-token prompt.
 */
class CheckLongFormCommand extends Command
{
    protected $signature = 'longform:check {--skip-call : Check the setup but send nothing}';

    protected $description = 'Check that this host can run long-form generation';

    private int $problems = 0;

    public function handle(): int
    {
        $transport = (string) config('llm.longform.transport');

        $this->components->info("Transport: {$transport}");

        $transport === 'claude-code'
            ? $this->checkClaudeCode()
            : $this->checkApi();

        $this->newLine();

        if ($this->problems > 0) {
            $this->components->error($this->problems.' problem(s) above must be fixed before this host can generate.');

            return self::FAILURE;
        }

        if (! $this->option('skip-call')) {
            $this->liveCall();
        }

        return $this->problems > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function checkApi(): void
    {
        $this->check(
            filled(config('llm.drivers.anthropic.api_key')),
            'An API key is set',
            'ANTHROPIC_API_KEY is empty. The Messages API route needs one, with credit on the account.',
        );
    }

    private function checkClaudeCode(): void
    {
        // PHP must be allowed to start a process at all. Shared hosts
        // routinely disable this, and the symptom is every stage failing
        // with nothing in the log that mentions it.
        $this->check(
            function_exists('proc_open'),
            'PHP may start processes (proc_open)',
            'proc_open is disabled in php.ini. Remove it from disable_functions for the CLI and '
            .'queue worker, or this route cannot work at all. In Plesk: PHP Settings → disable_functions.',
        );

        $cli = (string) config('llm.longform.cli');
        $resolved = $this->resolve($cli);

        $this->check(
            $resolved !== null,
            $resolved !== null ? "Claude Code found at {$resolved}" : 'Claude Code found',
            "The CLI '{$cli}' is not on this user's PATH. A queue worker's PATH is not a login shell's — "
            .'set LONGFORM_CLI to the absolute path (`which claude` while logged in as the web user).',
        );

        if ($resolved !== null) {
            $version = $this->capture([$resolved, '--version']);
            $this->line('  '.trim($version ?? 'version unknown'));
        }

        $directory = config('llm.longform.cli_config_dir');

        $this->check(
            filled($directory),
            'A config directory of its own is set',
            'LONGFORM_CLI_CONFIG_DIR is empty, so generation uses whichever account the system user '
            .'happens to be signed into. Point it at a directory this user owns, outside the document root.',
        );

        if (blank($directory) || $resolved === null) {
            return;
        }

        $this->check(
            is_dir((string) $directory) && is_writable((string) $directory),
            "The config directory is writable: {$directory}",
            "{$directory} does not exist or this user cannot write to it. The CLI stores its session there, "
            .'so it must be owned by the user that runs PHP and the queue worker — not your SSH account, '
            .'if those differ.',
        );

        $status = $this->capture([$resolved, 'auth', 'status'], ['CLAUDE_CONFIG_DIR' => (string) $directory]);
        $account = json_decode((string) $status, true);

        $signedIn = is_array($account) && ($account['loggedIn'] ?? false) === true;

        $this->check(
            $signedIn,
            $signedIn
                ? 'Signed in as '.($account['email'] ?? 'unknown').' ('.($account['authMethod'] ?? '?').')'
                : 'Signed in',
            'Not signed in for that directory. On a server with no browser, run this over SSH as the web '
            ."user — it prints a URL and takes a pasted code:\n     "
            ."CLAUDE_CONFIG_DIR={$directory} {$resolved} auth login --claudeai\n"
            .'     Credentials cannot be copied from a Mac: there the token is in the Keychain, not the '
            .'config directory.',
        );

        if ($signedIn && filled($account['loginExpiresAt'] ?? null)) {
            $expires = CarbonImmutable::parse($account['loginExpiresAt']);
            $days = (int) round(now()->diffInDays($expires));

            $days < 14
                ? $this->warn("  The login expires in {$days} day(s) — {$expires->toDayDateTimeString()}. Sign in again before it does.")
                : $this->line("  The login runs to {$expires->toFormattedDateString()} ({$days} days).");
        }

        if (filled(env('ANTHROPIC_API_KEY'))) {
            // Not a fault: the key is needed for the other providers. Worth
            // stating, because the CLI prefers a key over a subscription
            // login and the transport has to strip it per call.
            $this->line('  ANTHROPIC_API_KEY is set for the other providers; this route removes it per call,');
            $this->line('  because the CLI would otherwise prefer it over the subscription and fail on credit.');
        }
    }

    private function liveCall(): void
    {
        $this->newLine();
        $this->components->info('Sending one short prompt');

        try {
            $response = app(MessagesTransport::class)
                ->send([['role' => 'user', 'content' => 'Reply with the single word: OK']]);
        } catch (Throwable $e) {
            $this->problems++;
            $this->components->error('The call failed: '.str($e->getMessage())->limit(300));

            return;
        }

        $this->line('  reply: '.trim($response->text()).'   model: '.$response->model);
        $this->newLine();
        $this->components->info('This host can generate. Long-form stages will run here.');
    }

    private function check(bool $passed, string $label, string $fix): void
    {
        if ($passed) {
            $this->line("  <info>✓</info> {$label}");

            return;
        }

        $this->problems++;
        $this->line("  <fg=red>✗</> {$label}");
        $this->line("     {$fix}");
    }

    /**
     * @param  array<int, string>  $command
     * @param  array<string, string>  $env
     */
    private function capture(array $command, array $env = []): ?string
    {
        try {
            $process = new Process($command, env: [...$env, 'ANTHROPIC_API_KEY' => false], timeout: 30);
            $process->run();

            return $process->isSuccessful() ? $process->getOutput() : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function resolve(string $cli): ?string
    {
        if (str_contains($cli, '/')) {
            return is_executable($cli) ? $cli : null;
        }

        $found = trim((string) $this->capture(['/usr/bin/env', 'which', $cli]));

        return $found !== '' ? $found : null;
    }
}
