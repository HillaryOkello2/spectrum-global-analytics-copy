<?php

namespace App\Services\Llm\LongForm\Contracts;

use App\Services\Llm\LongForm\DTOs\StageResponse;

/**
 * One request to the model, and the reply.
 *
 * The seam exists so the rules that matter — what a paused turn means, when a
 * truncated document must not be saved, how many continuations are too many,
 * what a stage cost — can be tested without a network call or a funded key.
 * Everything above this interface is ours; everything below it is the SDK.
 */
interface MessagesTransport
{
    /**
     * @param  array<int, array{role: string, content: mixed}>  $messages
     * @param  array<int, array<string, mixed>>  $system  Cacheable prefix blocks.
     */
    public function send(array $messages, array $system = []): StageResponse;
}
