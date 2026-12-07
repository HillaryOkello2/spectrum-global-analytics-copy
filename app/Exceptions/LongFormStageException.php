<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A long-form stage ended without a document worth keeping.
 *
 * The distinction that matters to the caller is whether running it again
 * could plausibly do better. A refusal and a hit ceiling will not: the same
 * prompt produces the same outcome and the second attempt costs as much as
 * the first, which on this model is dollars rather than cents.
 */
class LongFormStageException extends RuntimeException
{
    private bool $retryable = false;

    private ?string $category = null;

    /**
     * The reply was cut off at `max_tokens`.
     *
     * This is the failure the old driver could not see: it only checked the
     * stop reason when the text was empty, so a document truncated mid-table
     * was stored as if it were finished and went to a proofreader as a
     * complete product. A partial document is not a cheap document — it is a
     * document that has to be written again — so it fails here instead.
     */
    public static function truncated(string $model, int $outputTokens): self
    {
        return new self(
            "{$model} hit the output ceiling after {$outputTokens} tokens and the document is incomplete. "
            .'Split the stage into smaller parts rather than raising the ceiling.'
        );
    }

    /**
     * The model declined. Security and intelligence topics are the client's
     * subject matter, so this will happen; staff need the category to judge
     * whether the topic needs rewording.
     */
    public static function refused(string $model, ?string $category, ?string $explanation): self
    {
        $exception = new self(
            "{$model} declined this request".($category !== null ? " ({$category})" : '').'. '
            .($explanation ?? 'No explanation was given.')
        );

        $exception->category = $category;

        return $exception;
    }

    /**
     * The server kept pausing the turn past the agreed ceiling.
     */
    public static function tooManyPauses(int $pauses): self
    {
        return new self(
            "The turn was paused {$pauses} times without finishing. The model is looping on its research; "
            .'narrow the stage or lower the tool budget.'
        );
    }

    /**
     * The model kept asking to continue past the agreed ceiling.
     */
    public static function tooManyContinuations(int $continuations): self
    {
        return new self(
            "The model asked to continue {$continuations} times without finishing. "
            .'The stage is too large for one conversation; split it.'
        );
    }

    /**
     * Nothing was written at all.
     */
    public static function empty(string $model, string $stopReason): self
    {
        return new self("{$model} returned no text (stop reason: {$stopReason}).");
    }

    /**
     * Rate limited or overloaded. The only kind worth another attempt, and
     * the job should release itself rather than spend one.
     */
    public static function unavailable(string $message, ?int $retryAfter = null): self
    {
        $exception = new self($message);
        $exception->retryable = true;

        if ($retryAfter !== null) {
            $exception->retryAfter = $retryAfter;
        }

        return $exception;
    }

    public ?int $retryAfter = null;

    public function isRetryable(): bool
    {
        return $this->retryable;
    }

    public function refusalCategory(): ?string
    {
        return $this->category;
    }
}
