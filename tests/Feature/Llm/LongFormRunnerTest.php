<?php

use App\Exceptions\LongFormStageException;
use App\Services\Llm\LongForm\CostCalculator;
use App\Services\Llm\LongForm\FakeLongFormTransport;
use App\Services\Llm\LongForm\LongFormRunner;

function runner(FakeLongFormTransport $transport): LongFormRunner
{
    return new LongFormRunner($transport, new CostCalculator);
}

it('returns a finished document', function (): void {
    $transport = (new FakeLongFormTransport)->willReturn('# Chapter One'."\n\n".'The body.');

    $result = runner($transport)->run('Write chapter one.');

    expect($result->text)->toBe('# Chapter One'."\n\n".'The body.')
        ->and($transport->calls())->toBe(1);
});

/**
 * The failure the one-shot driver still cannot see. It checks the stop reason
 * only when the text is empty, so a document cut off mid-table is stored as
 * finished and reaches a proofreader looking complete.
 */
it('refuses to return a document that was cut off at the ceiling', function (): void {
    $transport = (new FakeLongFormTransport)->queue(
        FakeLongFormTransport::reply('Half a chapter', stopReason: 'max_tokens', outputTokens: 64000),
    );

    expect(fn () => runner($transport)->run('Write chapter one.'))
        ->toThrow(LongFormStageException::class, 'incomplete');
});

it('fails a refusal with its category, for staff to read', function (): void {
    $transport = (new FakeLongFormTransport)->queue(
        FakeLongFormTransport::reply('', stopReason: 'refusal', refusalCategory: 'cyber'),
    );

    try {
        runner($transport)->run('Write about offensive cyber capability.');
        $this->fail('The refusal should have stopped the stage.');
    } catch (LongFormStageException $e) {
        expect($e->refusalCategory())->toBe('cyber')
            ->and($e->getMessage())->toContain('cyber')
            // Nothing to gain from paying for the same refusal again.
            ->and($e->isRetryable())->toBeFalse();
    }
});

/**
 * The server pauses its own turn roughly every ten rounds of tool use. The
 * conversation goes back exactly as it stands: the assistant's content
 * unchanged, and no "please continue" message, which the model would read as
 * a fresh instruction.
 */
it('resumes a paused turn by sending the assistant content back unchanged', function (): void {
    $toolBlocks = [
        ['type' => 'text', 'text' => 'Looking that up.'],
        ['type' => 'server_tool_use', 'name' => 'web_search', 'id' => 'srvtoolu_1'],
    ];

    $transport = (new FakeLongFormTransport)->queue(
        FakeLongFormTransport::reply('Looking that up.', stopReason: 'pause_turn', assistantContent: $toolBlocks),
        FakeLongFormTransport::reply('The finished chapter.'),
    );

    $result = runner($transport)->run('Write chapter one.');

    expect($result->text)->toBe('The finished chapter.')
        ->and($result->pauses)->toBe(1);

    $sent = $transport->lastMessages();

    expect($sent)->toHaveCount(2)
        ->and($sent[1]['role'])->toBe('assistant')
        // Byte for byte, tool blocks included.
        ->and($sent[1]['content'])->toBe($toolBlocks);

    // No "continue" was invented: the resend is the whole message.
    expect(collect($sent)->pluck('role')->all())->toBe(['user', 'assistant']);
});

it('stops a turn that pauses for ever', function (): void {
    config(['llm.longform.max_pauses' => 3]);

    $transport = (new FakeLongFormTransport)->queue(
        FakeLongFormTransport::reply('Still looking.', stopReason: 'pause_turn'),
    );

    expect(fn () => runner($transport)->run('Write chapter one.'))
        ->toThrow(LongFormStageException::class, 'paused 4 times');
});

/**
 * The client's prompts end a reply on a bare CONTINUE line when the model ran
 * out of room. Joining the parts is ours to do, and the marker must not reach
 * the reader — "no process words in reader text" is one of the release checks.
 */
it('follows a CONTINUE and joins the parts without the marker', function (): void {
    $transport = (new FakeLongFormTransport)->queue(
        FakeLongFormTransport::reply("First half of the chapter.\nCONTINUE"),
        FakeLongFormTransport::reply('Second half of the chapter.'),
    );

    $result = runner($transport)->run('Write chapter one.');

    expect($result->text)->toBe("First half of the chapter.\n\nSecond half of the chapter.")
        ->and($result->text)->not->toContain('CONTINUE')
        ->and($result->continuations)->toBe(1);

    expect(collect($transport->lastMessages())->pluck('role')->all())
        ->toBe(['user', 'assistant', 'user']);
});

it('stops a model that asks to continue for ever', function (): void {
    config(['llm.longform.max_continues' => 2]);

    $transport = (new FakeLongFormTransport)->queue(
        FakeLongFormTransport::reply("More text.\nCONTINUE"),
    );

    expect(fn () => runner($transport)->run('Write chapter one.'))
        ->toThrow(LongFormStageException::class, 'continue 3 times');
});

it('leaves a CONTINUE inside the prose alone', function (): void {
    // Only a final line that is nothing but the marker means continue.
    $transport = (new FakeLongFormTransport)->willReturn(
        "The committee voted to CONTINUE the programme.\n\nThat concluded the session."
    );

    expect(runner($transport)->run('Write it.')->text)->toContain('CONTINUE the programme');
    expect($transport->calls())->toBe(1);
});

it('drops the asides the model writes between tool calls', function (): void {
    config(['llm.longform.min_segment_words' => 10]);

    $transport = (new FakeLongFormTransport)->queue(
        FakeLongFormTransport::segmented([
            'Let me check that figure.',
            'The structural position of the clearing houses has shifted decisively over the past decade, '
                .'and the consequences for sovereign capital are only now becoming legible to policymakers.',
            'Done.',
        ]),
    );

    $text = runner($transport)->run('Write it.')->text;

    expect($text)->not->toContain('Let me check that figure')
        ->and($text)->toContain('clearing houses')
        // The final block is always kept, however short: a closing line or a
        // marker would otherwise be lost.
        ->and($text)->toContain('Done.');
});

it('adds up what every call in the stage used', function (): void {
    $transport = (new FakeLongFormTransport)->queue(
        FakeLongFormTransport::reply('Part one.', stopReason: 'pause_turn', inputTokens: 1000, outputTokens: 2000, searches: 10),
        FakeLongFormTransport::reply('Part two.', inputTokens: 300, outputTokens: 1500, cacheReadTokens: 20000, searches: 5),
    );

    $result = runner($transport)->run('Write it.');

    expect($result->usage->inputTokens)->toBe(1300)
        ->and($result->usage->outputTokens)->toBe(3500)
        ->and($result->usage->cacheReadTokens)->toBe(20000)
        ->and($result->usage->searches)->toBe(15);
});

it('prices the four token bands and the searches separately', function (): void {
    config(['llm.longform.pricing' => [
        'input_per_mtok' => 4.0,
        'output_per_mtok' => 20.0,
        'cache_read_per_mtok' => 0.20,
        'cache_write_per_mtok' => 8.0,
        'search_per_thousand' => 10.0,
    ]]);

    $transport = (new FakeLongFormTransport)->queue(
        FakeLongFormTransport::reply(
            'A chapter.',
            inputTokens: 1_000_000,     // $4.00
            outputTokens: 1_000_000,    // $20.00
            cacheReadTokens: 1_000_000, // $0.20
            cacheWriteTokens: 1_000_000,// $8.00
            searches: 1000,             // $10.00
        ),
    );

    expect(runner($transport)->run('Write it.')->costUsd)->toBe(42.20);
});

/**
 * Most of a book chapter's input is a cached prefix. Charging it at the input
 * rate would overstate the bill several-fold and trip every spend guard.
 */
it('charges a cached prefix at a twentieth of the input rate', function (): void {
    $cached = (new FakeLongFormTransport)->queue(
        FakeLongFormTransport::reply('A chapter.', inputTokens: 0, outputTokens: 0, cacheReadTokens: 1_000_000),
    );
    $fresh = (new FakeLongFormTransport)->queue(
        FakeLongFormTransport::reply('A chapter.', inputTokens: 1_000_000, outputTokens: 0),
    );

    expect(runner($cached)->run('x')->costUsd * 20)
        ->toEqualWithDelta(runner($fresh)->run('x')->costUsd, 0.0001);
});

it('records which pages the research opened', function (): void {
    $transport = (new FakeLongFormTransport)->queue(
        FakeLongFormTransport::reply('Part one.', stopReason: 'pause_turn', sourceUrls: ['https://imf.org/a', 'https://bis.org/b']),
        FakeLongFormTransport::reply('Part two.', sourceUrls: ['https://imf.org/a']),
    );

    expect(runner($transport)->run('Write it.')->sourceUrls)
        ->toBe(['https://imf.org/a', 'https://bis.org/b']);
});

/**
 * A failed search comes back as a successful response with an error object
 * inside it. Nothing raises, so a stage that researched nothing is otherwise
 * indistinguishable from one that researched well.
 */
it('carries web tool errors out rather than swallowing them', function (): void {
    $transport = (new FakeLongFormTransport)->queue(
        FakeLongFormTransport::reply('A chapter with no sources.', toolErrors: ['max_uses_exceeded']),
    );

    expect(runner($transport)->run('Write it.')->toolErrors)->toBe(['max_uses_exceeded']);
});

it('fails a stage that produced no text at all', function (): void {
    $transport = (new FakeLongFormTransport)->queue(FakeLongFormTransport::reply(''));

    expect(fn () => runner($transport)->run('Write it.'))
        ->toThrow(LongFormStageException::class, 'returned no text');
});

it('treats a rate limit as worth another attempt and a refusal as not', function (): void {
    expect(LongFormStageException::unavailable('overloaded')->isRetryable())->toBeTrue()
        ->and(LongFormStageException::refused('claude-opus-5-5', 'bio', null)->isRetryable())->toBeFalse()
        ->and(LongFormStageException::truncated('claude-opus-5-5', 64000)->isRetryable())->toBeFalse();
});
