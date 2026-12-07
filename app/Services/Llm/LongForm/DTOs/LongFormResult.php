<?php

namespace App\Services\Llm\LongForm\DTOs;

/**
 * What a whole stage produced, after every pause and continuation.
 *
 * Carries its own cost because the spend guard has to act between stages, and
 * because a figure worked out later from the call log cannot stop anything.
 */
readonly class LongFormResult
{
    /**
     * @param  array<int, string>  $sourceUrls
     * @param  array<int, string>  $toolErrors
     */
    public function __construct(
        public string $text,
        public string $model,
        public LongFormUsage $usage,
        public float $costUsd,
        public int $pauses = 0,
        public int $continuations = 0,
        public array $sourceUrls = [],
        public array $toolErrors = [],
    ) {}

    public function words(): int
    {
        return str_word_count(strip_tags($this->text));
    }

    /**
     * The shape stored on the stage row, and shown to staff when a document
     * is questioned.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'model' => $this->model,
            'cost_usd' => round($this->costUsd, 4),
            'pauses' => $this->pauses,
            'continuations' => $this->continuations,
            'words' => $this->words(),
            'source_urls' => $this->sourceUrls,
            'tool_errors' => $this->toolErrors,
            ...$this->usage->toArray(),
        ];
    }
}
