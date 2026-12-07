<?php

use App\Services\Llm\LongForm\AnthropicLongFormTransport;

/**
 * What goes out on the wire.
 *
 * Opus 5.5 rejects several parameters the rest of this codebase sends as a
 * matter of course, and each rejection is a 400 that would fail every stage.
 * The existing Anthropic driver sends `thinking: disabled` by default, so the
 * most valuable assertion here is a negative one.
 */
function payload(array $system = []): array
{
    return (new AnthropicLongFormTransport)->payload(
        [['role' => 'user', 'content' => 'Write chapter one.']],
        $system,
    );
}

it('sends no thinking key in any form', function (): void {
    $sent = payload();

    // Both `disabled` and a token budget are a 400 on this model, at every
    // effort level. Depth is set with effort instead.
    expect($sent)->not->toHaveKey('thinking')
        ->and(json_encode($sent['outputConfig']))->not->toContain('budget');
});

it('sets the effort explicitly rather than taking the default', function (): void {
    config(['llm.longform.effort' => 'high']);

    // The model's own default is `medium`, a step below what this work wants,
    // so leaving it unset quietly buys a cheaper document.
    expect(payload()['outputConfig'])->toBe(['effort' => 'high']);
});

it('sends none of the parameters this model rejects', function (): void {
    $sent = payload();

    foreach (['temperature', 'topP', 'top_p', 'topK', 'toolChoice', 'tool_choice'] as $rejected) {
        expect($sent)->not->toHaveKey($rejected);
    }

    // No assistant prefill: the last message is the user's, and there is only
    // one. A prefilled assistant turn is a 400 on this model.
    expect($sent['messages'])->toHaveCount(1)
        ->and($sent['messages'][0]['role'])->toBe('user');
});

it('declares both research tools, dated', function (): void {
    $tools = collect(payload()['tools']);

    expect($tools->pluck('name')->all())->toBe(['web_search', 'web_fetch'])
        // Tool types are dated like model ids: an older pair is a different
        // tool, and a version the model does not know is rejected.
        ->and($tools->pluck('type')->all())->toBe(['web_search_20260318', 'web_fetch_20260318']);
});

it('can run with the tools off', function (): void {
    config(['llm.longform.tools.enabled' => false]);

    expect(payload()['tools'])->toBe([]);
});

it('asks for the whole output ceiling and streams it', function (): void {
    $sent = payload();

    expect($sent['maxTokens'])->toBe(64000)
        // Streaming is not a flag here — it is the method. A non-streamed
        // request this large outlives the HTTP timeout and is lost after it
        // has been paid for.
        ->and($sent['requestOptions'])->toHaveKey('streamingTransporter')
        // The job owns retries; the driver retrying a long paid call buys it
        // twice.
        ->and($sent['requestOptions']['maxRetries'])->toBe(0);
});

it('marks the last system block cacheable for an hour', function (): void {
    $sent = payload([
        ['type' => 'text', 'text' => 'The book prompt.'],
        ['type' => 'text', 'text' => 'The approved blueprint.'],
    ]);

    // A book sends this same prefix at the head of fourteen chapter requests.
    // Cached it costs a twentieth; uncached it is bought again every time.
    expect($sent['system'][1]['cacheControl'])->toBe(['type' => 'ephemeral', 'ttl' => '1h'])
        ->and($sent['system'][0])->not->toHaveKey('cacheControl');
});

it('sends no system block when there is no prefix to cache', function (): void {
    expect(payload()['system'])->toBe([]);
});

it('names the model in full, with no date suffix', function (): void {
    expect(payload()['model'])->toBe('claude-opus-5-5');
});
