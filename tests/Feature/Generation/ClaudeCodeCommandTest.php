<?php

use App\Services\Llm\LongForm\ClaudeCodeTransport;

/**
 * The command line, which is the part that has to survive the operating
 * system before any of the rest matters.
 */
function cliCommand(array $system = []): array
{
    return (new ClaudeCodeTransport)->command($system, config('llm.longform'));
}

/**
 * A book's seventh chapter carries the blueprint, the ledgers and the
 * continuity notes, and crosses Linux's 128 KiB cap on one argv entry
 * (MAX_ARG_STRLEN). execve then returns E2BIG and the process never starts
 * — reported as a failure to launch, not as anything the model said. macOS
 * has no per-argument cap, so it passes locally and fails on the server.
 */
it('keeps the prompt off the command line', function (): void {
    $command = cliCommand();

    expect($command)->not->toContain('--')
        ->and(collect($command)->max(fn (string $part) => strlen($part)))
        ->toBeLessThan(4096);
});

it('asks for the research tools, and permits them', function (): void {
    config(['llm.longform.tools.enabled' => true]);

    $command = cliCommand();

    // Available and allowed are different switches: with only --tools the
    // model asks, nothing answers, and it writes from memory.
    expect($command)->toContain('--tools')
        ->and($command)->toContain('--allowedTools')
        ->and($command)->toContain('WebSearch')
        ->and($command)->toContain('WebFetch');
});

it('replaces the coding-agent system prompt rather than adding to it', function (): void {
    $command = cliCommand([['text' => 'You are an analyst.']]);

    expect($command)->toContain('--system-prompt')
        ->and($command)->toContain('You are an analyst.');
});

it('asks for json so the reply can be read', function (): void {
    expect(cliCommand())->toContain('--print')
        ->and(cliCommand())->toContain('--output-format')
        ->and(cliCommand())->toContain('json');
});
