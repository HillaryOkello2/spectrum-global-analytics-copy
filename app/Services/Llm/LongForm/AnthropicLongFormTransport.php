<?php

namespace App\Services\Llm\LongForm;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Lib\Streaming\MessageAccumulator;
use App\Exceptions\LongFormStageException;
use App\Services\Llm\LongForm\Contracts\MessagesTransport;
use App\Services\Llm\LongForm\DTOs\LongFormUsage;
use App\Services\Llm\LongForm\DTOs\StageResponse;
use GuzzleHttp\Client as GuzzleClient;

/**
 * The wire. One request to Claude, streamed, with the research tools on.
 *
 * Everything decision-shaped lives in LongFormRunner; this class only turns
 * our request into the SDK's and the SDK's reply into ours.
 *
 * Three things about this model shape the request and are not negotiable:
 *
 * - **No `thinking` key, of any kind.** Opus 5.5 rejects both `disabled` and
 *   a token budget with HTTP 400, at every effort level. The existing driver
 *   sends `thinking: disabled` by default, which is exactly why it cannot be
 *   reused here. Depth is set with effort instead.
 * - **Streaming.** At this output ceiling a non-streamed request outlives the
 *   HTTP timeout, and the work is lost after it has been paid for.
 * - **No temperature, no top_p, no forced tool choice, no assistant prefill.**
 *   Each of those is a 400 on this model.
 */
class AnthropicLongFormTransport implements MessagesTransport
{
    public function __construct(private readonly ?Client $client = null) {}

    /**
     * @param  array<int, array{role: string, content: mixed}>  $messages
     * @param  array<int, array<string, mixed>>  $system
     */
    public function send(array $messages, array $system = []): StageResponse
    {
        try {
            $stream = $this->client()->messages->createStream(...$this->payload($messages, $system));

            $accumulator = MessageAccumulator::forMessages();

            foreach ($stream as $event) {
                $accumulator->accumulate($event);
            }

            $message = $accumulator->message();
        } catch (APIStatusException $e) {
            throw $this->classify($e);
        } catch (APIConnectionException $e) {
            throw LongFormStageException::unavailable(
                'The connection to Anthropic failed or timed out: '.$e->getMessage()
            );
        }

        return $this->normalise($message);
    }

    /**
     * The request, as named arguments.
     *
     * Built apart from the call so a test can assert what goes out without a
     * key or a network: that no `thinking` key is present in any form, that
     * both research tools are declared, and that none of the parameters this
     * model rejects — temperature, top_p, tool_choice, an assistant prefill —
     * has crept back in.
     *
     * @param  array<int, array{role: string, content: mixed}>  $messages
     * @param  array<int, array<string, mixed>>  $system
     * @return array<string, mixed>
     */
    public function payload(array $messages, array $system = []): array
    {
        $config = config('llm.longform');

        return [
            'model' => $config['model'],
            'maxTokens' => (int) $config['max_tokens'],
            'messages' => $messages,
            'system' => $this->cacheable($system),
            'tools' => $this->tools(),
            'outputConfig' => ['effort' => $config['effort']],
            'requestOptions' => [
                // On a streamed call a plain timeout only bounds the wait for
                // the first byte, so the read timeout is what actually stops a
                // stalled stream holding a worker for an hour.
                'streamingTransporter' => new GuzzleClient([
                    'stream' => true,
                    'timeout' => (int) $config['timeout'],
                    'read_timeout' => (int) $config['timeout'],
                ]),
                // The job owns retries. Retrying a half-written document
                // inside the driver buys the same tokens twice — the bug the
                // one-shot driver still has.
                'maxRetries' => 0,
            ],
        ];
    }

    private function client(): Client
    {
        // Constructed lazily so the absence of a key is a failure at call
        // time, reported against a stage, rather than at boot.
        return $this->client ?? new Client;
    }

    /**
     * Rate limits and overloads are worth another attempt; a bad request is
     * not, and must not spend one.
     */
    private function classify(APIStatusException $e): LongFormStageException
    {
        $type = method_exists($e, 'getType') ? (string) $e->getType() : '';

        if (in_array($type, ['rate_limit_error', 'overloaded_error'], true)) {
            return LongFormStageException::unavailable($e->getMessage());
        }

        return new LongFormStageException($e->getMessage(), $e->getCode(), $e);
    }

    /**
     * The research tools.
     *
     * No `max_uses` is sent. The per-request ceiling's key spelling in this
     * SDK is not something we can confirm without a live call, and a wrong
     * key is a 400 that would fail every stage; the runner counts uses across
     * the stage instead, which is the ceiling that actually matters — a
     * per-request cap resets on every paused turn anyway.
     *
     * @return array<int, array<string, string>>
     */
    private function tools(): array
    {
        $tools = config('llm.longform.tools');

        if (! $tools['enabled']) {
            return [];
        }

        return [
            ['type' => $tools['search_type'], 'name' => 'web_search'],
            ['type' => $tools['fetch_type'], 'name' => 'web_fetch'],
        ];
    }

    /**
     * Mark the system prefix cacheable.
     *
     * A book sends the same prompt, blueprint and ledgers at the head of
     * fourteen chapter requests. Read from cache that prefix costs a
     * twentieth of its price; uncached it is bought again every time.
     *
     * @param  array<int, array<string, mixed>>  $system
     * @return array<int, array<string, mixed>>
     */
    private function cacheable(array $system): array
    {
        if ($system === []) {
            return [];
        }

        $last = array_key_last($system);
        $system[$last]['cacheControl'] = [
            'type' => 'ephemeral',
            'ttl' => config('llm.longform.cache_ttl'),
        ];

        return $system;
    }

    /**
     * Turn the SDK's message into ours.
     *
     * The assistant content is carried through untouched: resuming a paused
     * turn means sending it back exactly as it arrived, and anything rebuilt
     * from the text alone would lose the tool blocks.
     */
    private function normalise(mixed $message): StageResponse
    {
        $segments = [];
        $sources = [];
        $errors = [];
        $searches = 0;
        $fetches = 0;

        foreach ($message->content as $block) {
            $type = (string) ($block->type ?? '');

            if ($type === 'text' && trim((string) $block->text) !== '') {
                $segments[] = (string) $block->text;

                continue;
            }

            if ($type === 'server_tool_use') {
                $name = (string) ($block->name ?? '');
                $name === 'web_fetch' ? $fetches++ : $searches++;

                continue;
            }

            if (str_ends_with($type, '_tool_result')) {
                [$blockErrors, $blockSources] = $this->readToolResult($block);
                $errors = [...$errors, ...$blockErrors];
                $sources = [...$sources, ...$blockSources];
            }
        }

        $usage = $message->usage ?? null;

        return new StageResponse(
            segments: $segments,
            stopReason: (string) ($message->stopReason ?? 'end_turn'),
            model: (string) ($message->model ?? config('llm.longform.model')),
            usage: new LongFormUsage(
                inputTokens: (int) ($usage->inputTokens ?? 0),
                outputTokens: (int) ($usage->outputTokens ?? 0),
                cacheReadTokens: (int) ($usage->cacheReadInputTokens ?? 0),
                cacheWriteTokens: (int) ($usage->cacheCreationInputTokens ?? 0),
                searches: $searches,
                fetches: $fetches,
            ),
            assistantContent: $message->content,
            refusalCategory: $message->stopDetails->category ?? null,
            refusalExplanation: $message->stopDetails->explanation ?? null,
            toolErrors: $errors,
            sourceUrls: array_values(array_unique($sources)),
        );
    }

    /**
     * A failed search or fetch is an error object inside a 200 response, not
     * an exception — so a stage that researched nothing looks, from the
     * outside, exactly like one that researched well.
     *
     * The result's own shape is read defensively: it is a union whose content
     * is a list on success and a single error object on failure, and this
     * must not be the thing that breaks a book.
     *
     * @return array{0: array<int, string>, 1: array<int, string>}
     */
    private function readToolResult(mixed $block): array
    {
        $errors = [];
        $sources = [];

        $content = $block->content ?? null;

        if ($content === null) {
            return [$errors, $sources];
        }

        if (is_object($content) && isset($content->errorCode)) {
            return [[(string) $content->errorCode], $sources];
        }

        foreach ((is_iterable($content) ? $content : [$content]) as $item) {
            if (is_object($item) && isset($item->errorCode)) {
                $errors[] = (string) $item->errorCode;

                continue;
            }

            if (is_object($item) && isset($item->url)) {
                $sources[] = (string) $item->url;
            }
        }

        return [$errors, $sources];
    }
}
