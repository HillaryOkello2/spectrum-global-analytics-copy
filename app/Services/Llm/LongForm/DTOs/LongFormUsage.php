<?php

namespace App\Services\Llm\LongForm\DTOs;

/**
 * What one stage consumed.
 *
 * Tokens are counted in four buckets because they are priced in four bands:
 * fresh input, output, a cache read (a twentieth of the input rate) and a
 * cache write (twice it). Collapsing them into "input" and "output" would
 * misprice a book by a wide margin — a book's chapters are mostly cache reads.
 *
 * Searches are counted too: they are billed per thousand, not per token, and
 * so are invisible to any accounting that only adds up tokens.
 */
readonly class LongFormUsage
{
    public function __construct(
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public int $cacheReadTokens = 0,
        public int $cacheWriteTokens = 0,
        public int $searches = 0,
        public int $fetches = 0,
    ) {}

    /**
     * Add another call's usage to this one.
     *
     * A stage is often several calls — a paused turn, a CONTINUE — and the
     * spend guard cares about the stage, not the call.
     */
    public function plus(self $other): self
    {
        return new self(
            inputTokens: $this->inputTokens + $other->inputTokens,
            outputTokens: $this->outputTokens + $other->outputTokens,
            cacheReadTokens: $this->cacheReadTokens + $other->cacheReadTokens,
            cacheWriteTokens: $this->cacheWriteTokens + $other->cacheWriteTokens,
            searches: $this->searches + $other->searches,
            fetches: $this->fetches + $other->fetches,
        );
    }

    /**
     * @return array<string, int>
     */
    public function toArray(): array
    {
        return [
            'input_tokens' => $this->inputTokens,
            'output_tokens' => $this->outputTokens,
            'cache_read_tokens' => $this->cacheReadTokens,
            'cache_write_tokens' => $this->cacheWriteTokens,
            'searches' => $this->searches,
            'fetches' => $this->fetches,
        ];
    }
}
