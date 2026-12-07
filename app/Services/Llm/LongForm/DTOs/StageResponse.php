<?php

namespace App\Services\Llm\LongForm\DTOs;

/**
 * One reply from the model, normalised.
 *
 * The runner works in terms of this rather than the SDK's message object, so
 * the loop that decides what a `pause_turn` or a `CONTINUE` means can be
 * tested without an HTTP call or an API key.
 *
 * `assistantContent` is the part that cannot be simplified away: resuming a
 * paused turn means sending the assistant's content back **exactly** as it
 * arrived, tool calls and all. Rebuilding it from the text would drop the tool
 * blocks and the API would reject the request or silently lose the research.
 */
readonly class StageResponse
{
    /**
     * @param  array<int, string>  $segments  Text blocks, in the order written.
     * @param  mixed  $assistantContent  The reply's content, untouched, for a resend.
     * @param  array<int, string>  $toolErrors  Web tool failures, which arrive as HTTP 200.
     * @param  array<int, string>  $sourceUrls  Pages the model opened.
     */
    public function __construct(
        public array $segments,
        public string $stopReason,
        public string $model,
        public LongFormUsage $usage,
        public mixed $assistantContent = null,
        public ?string $refusalCategory = null,
        public ?string $refusalExplanation = null,
        public array $toolErrors = [],
        public array $sourceUrls = [],
    ) {}

    public function text(): string
    {
        return trim(implode("\n\n", $this->segments));
    }
}
