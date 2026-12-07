<?php

namespace App\Services\Llm\LongForm;

use App\Exceptions\LongFormStageException;
use App\Services\Llm\LongForm\Contracts\MessagesTransport;
use App\Services\Llm\LongForm\DTOs\LongFormResult;
use App\Services\Llm\LongForm\DTOs\LongFormUsage;
use App\Services\Llm\LongForm\DTOs\StageResponse;
use Illuminate\Support\Facades\Log;

/**
 * Drives one stage to completion.
 *
 * A single stage is rarely a single request. The server pauses a turn roughly
 * every ten rounds of its own tool use and expects the conversation handed
 * straight back; the client's prompts have their own convention where the
 * model ends on a line reading CONTINUE when it ran out of room. Both are
 * normal, both have to be followed automatically, and neither may run for
 * ever — each loop is capped, and passing the cap is a failure with a reason
 * a human can act on rather than a silent stop.
 *
 * What this class refuses to do is as important as what it does:
 *
 * - A reply cut off at `max_tokens` is never returned as a document. The old
 *   driver checked the stop reason only when the text was empty, so a book
 *   truncated mid-chapter was stored as finished and reached a proofreader
 *   looking complete.
 * - A refusal fails with its category attached. On this subject matter —
 *   sovereign security, cyber, weapons programmes — refusals are a normal
 *   outcome, and staff need to know which topic triggered one.
 * - Nothing is edited that came back from the model. Resuming a paused turn
 *   sends the assistant content byte for byte, because the API may reject or
 *   quietly drop blocks that were altered.
 */
class LongFormRunner
{
    /**
     * The model's own sign that it ran out of room, as the client's prompts
     * define it: a final line containing this word and nothing else.
     */
    private const CONTINUE_MARKER = 'CONTINUE';

    public function __construct(
        private readonly MessagesTransport $transport,
        private readonly CostCalculator $costs,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $system  Cacheable prefix blocks.
     *
     * @throws LongFormStageException
     */
    public function run(string $prompt, array $system = []): LongFormResult
    {
        return $this->runMessages([['role' => 'user', 'content' => $prompt]], $system);
    }

    /**
     * The same, for a stage that resumes a conversation rather than opening
     * one — a white paper's second part, a blueprint that answers an intake.
     *
     * @param  array<int, array{role: string, content: mixed}>  $messages
     * @param  array<int, array<string, mixed>>  $system
     *
     * @throws LongFormStageException
     */
    public function runMessages(array $messages, array $system = []): LongFormResult
    {
        $segments = [];
        $usage = new LongFormUsage;
        $sources = [];
        $toolErrors = [];
        $pauses = 0;
        $continuations = 0;
        $model = (string) config('llm.longform.model');

        $maxPauses = (int) config('llm.longform.max_pauses');
        $maxContinues = (int) config('llm.longform.max_continues');

        while (true) {
            $response = $this->transport->send($messages, $system);

            $model = $response->model;
            $usage = $usage->plus($response->usage);
            $sources = [...$sources, ...$response->sourceUrls];
            $toolErrors = [...$toolErrors, ...$response->toolErrors];

            // A web tool failure arrives as a successful response with an
            // error object inside it, so nothing raises. Left unlogged, a
            // stage that researched nothing looks identical to one that did.
            foreach ($response->toolErrors as $error) {
                Log::warning('Long-form web tool error.', ['model' => $model, 'error' => $error]);
            }

            if ($response->stopReason === 'refusal') {
                throw LongFormStageException::refused(
                    $model,
                    $response->refusalCategory,
                    $response->refusalExplanation,
                );
            }

            if ($response->stopReason === 'max_tokens') {
                throw LongFormStageException::truncated($model, $response->usage->outputTokens);
            }

            // The server paused its own turn. It wants the conversation back
            // exactly as it stands — the assistant's content unchanged, and
            // no "please continue" message, which would be read as a new
            // instruction and derail the research.
            if ($response->stopReason === 'pause_turn') {
                $pauses++;

                if ($pauses > $maxPauses) {
                    throw LongFormStageException::tooManyPauses($pauses);
                }

                $messages[] = ['role' => 'assistant', 'content' => $response->assistantContent];

                continue;
            }

            $text = $this->keep($response);

            if ($this->asksToContinue($text)) {
                $continuations++;

                if ($continuations > $maxContinues) {
                    throw LongFormStageException::tooManyContinuations($continuations);
                }

                $segments[] = $this->withoutMarker($text);
                $messages[] = ['role' => 'assistant', 'content' => $response->assistantContent];
                $messages[] = ['role' => 'user', 'content' => self::CONTINUE_MARKER];

                continue;
            }

            if (trim($text) !== '') {
                $segments[] = $text;
            }

            break;
        }

        $document = trim(implode("\n\n", $segments));

        if ($document === '') {
            throw LongFormStageException::empty($model, 'end_turn');
        }

        return new LongFormResult(
            text: $document,
            model: $model,
            usage: $usage,
            costUsd: $this->costs->forUsage($usage),
            pauses: $pauses,
            continuations: $continuations,
            sourceUrls: array_values(array_unique($sources)),
            toolErrors: $toolErrors,
        );
    }

    /**
     * Join the text blocks, dropping the model's asides.
     *
     * Between tool calls the model writes short notes to itself — "let me
     * check the 2026 figure" — in the same text blocks as the document. They
     * are obvious in a transcript and invisible once concatenated into a
     * chapter. Length is a crude test but a reliable one: the document's own
     * paragraphs run to hundreds of words and an aside runs to a dozen.
     *
     * The last block is always kept whatever its length, because a reply that
     * ends on a short line — a CONTINUE marker, a closing sentence — would
     * otherwise lose it.
     */
    private function keep(StageResponse $response): string
    {
        $minimum = (int) config('llm.longform.min_segment_words');
        $segments = $response->segments;
        $last = array_key_last($segments);

        $kept = [];

        foreach ($segments as $index => $segment) {
            if ($index === $last || str_word_count(strip_tags($segment)) >= $minimum) {
                $kept[] = $segment;
            }
        }

        return trim(implode("\n\n", $kept));
    }

    private function asksToContinue(string $text): bool
    {
        $lines = preg_split('/\R/', rtrim($text)) ?: [];
        $lastLine = trim((string) end($lines));

        return $lastLine === self::CONTINUE_MARKER;
    }

    private function withoutMarker(string $text): string
    {
        return rtrim(preg_replace('/\R'.self::CONTINUE_MARKER.'\s*$/', '', rtrim($text)) ?? $text);
    }
}
