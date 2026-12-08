<?php

namespace App\Services\Llm\LongForm;

use App\Services\Llm\LongForm\Contracts\MessagesTransport;
use App\Services\Llm\LongForm\DTOs\LongFormUsage;
use App\Services\Llm\LongForm\DTOs\StageResponse;
use Throwable;

/**
 * A scripted model, for tests and for local work with no key.
 *
 * Replies are queued in order; the last one repeats once the queue is empty,
 * which is what makes a loop test possible — a transport that kept pausing
 * for ever is exactly what the pause ceiling exists to stop.
 *
 * Every request is recorded, because most of what is worth asserting about
 * this pipeline is what was *sent*: that a resumed turn carried the
 * assistant's content back unchanged, that a chapter carried the blueprint,
 * that no `thinking` key went out.
 */
class FakeLongFormTransport implements MessagesTransport
{
    /** @var array<int, StageResponse> */
    private array $queue = [];

    /** @var array<int, array{messages: array<int, mixed>, system: array<int, mixed>}> */
    public array $sent = [];

    private ?Throwable $failure = null;

    public function queue(StageResponse ...$responses): self
    {
        foreach ($responses as $response) {
            $this->queue[] = $response;
        }

        return $this;
    }

    /**
     * The common case: one finished reply.
     */
    public function willReturn(string $text, int $outputTokens = 1000): self
    {
        return $this->queue(self::reply($text, outputTokens: $outputTokens));
    }

    /**
     * A model that cannot be reached. Which failure is the point of the test:
     * the pipeline treats an allowance pause and a crash as opposites.
     */
    public function willThrow(Throwable $failure): self
    {
        $this->failure = $failure;

        return $this;
    }

    public function send(array $messages, array $system = []): StageResponse
    {
        $this->sent[] = ['messages' => $messages, 'system' => $system];

        if ($this->failure !== null) {
            throw $this->failure;
        }

        return count($this->queue) > 1
            ? array_shift($this->queue)
            : ($this->queue[0] ?? self::reply('Nothing was queued.'));
    }

    public function calls(): int
    {
        return count($this->sent);
    }

    /**
     * @return array<int, mixed>
     */
    public function lastMessages(): array
    {
        return end($this->sent)['messages'] ?? [];
    }

    public static function reply(
        string $text,
        string $stopReason = 'end_turn',
        int $outputTokens = 1000,
        int $inputTokens = 500,
        int $cacheReadTokens = 0,
        int $cacheWriteTokens = 0,
        int $searches = 0,
        int $fetches = 0,
        ?string $refusalCategory = null,
        array $toolErrors = [],
        array $sourceUrls = [],
        mixed $assistantContent = null,
    ): StageResponse {
        return new StageResponse(
            segments: $text === '' ? [] : [$text],
            stopReason: $stopReason,
            model: (string) config('llm.longform.model'),
            usage: new LongFormUsage(
                inputTokens: $inputTokens,
                outputTokens: $outputTokens,
                cacheReadTokens: $cacheReadTokens,
                cacheWriteTokens: $cacheWriteTokens,
                searches: $searches,
                fetches: $fetches,
            ),
            assistantContent: $assistantContent ?? [['type' => 'text', 'text' => $text]],
            refusalCategory: $refusalCategory,
            refusalExplanation: $refusalCategory === null ? null : 'Declined by a safety classifier.',
            toolErrors: $toolErrors,
            sourceUrls: $sourceUrls,
        );
    }

    /**
     * A reply made of several text blocks, as one arrives when the model has
     * written notes to itself between tool calls.
     *
     * @param  array<int, string>  $segments
     */
    public static function segmented(array $segments, string $stopReason = 'end_turn'): StageResponse
    {
        return new StageResponse(
            segments: $segments,
            stopReason: $stopReason,
            model: (string) config('llm.longform.model'),
            usage: new LongFormUsage(inputTokens: 500, outputTokens: 1000),
            assistantContent: array_map(fn (string $s) => ['type' => 'text', 'text' => $s], $segments),
        );
    }
}
