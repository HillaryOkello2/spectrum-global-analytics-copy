<?php

namespace App\Providers;

use App\Services\Llm\LlmCallRecorder;
use App\Services\Llm\LongForm\AnthropicLongFormTransport;
use App\Services\Llm\LongForm\ClaudeCodeTransport;
use App\Services\Llm\LongForm\Contracts\MessagesTransport;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Hooks LLM call recording onto the HTTP client's own events.
 *
 * The drivers retry internally, and a retry is a second request to the vendor
 * — these events are the only place that sees each one. The recorder ignores
 * everything sent outside an open recording scope, so the payment gateway and
 * any other HTTP traffic are not touched.
 */
class LlmServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(LlmCallRecorder::class);

        // The long-form path does not go through Laravel's HTTP client — it
        // streams through the Anthropic SDK — so it is bound here rather than
        // resolved by the driver manager above. A test swaps this one binding
        // for a scripted transport and exercises the whole pipeline without a
        // key, which is the only way any of it can be tested at all.
        $this->app->bind(MessagesTransport::class, fn () => match (config('llm.longform.transport')) {
            // Runs on a claude.ai subscription rather than a Console
            // balance. See ClaudeCodeTransport for what that costs instead.
            'claude-code' => new ClaudeCodeTransport,
            default => new AnthropicLongFormTransport,
        });
    }

    public function boot(): void
    {
        Event::listen(RequestSending::class, function (): void {
            $recorder = $this->app->make(LlmCallRecorder::class);

            if ($recorder->isRecording()) {
                $recorder->attemptStarted();
            }
        });

        Event::listen(ResponseReceived::class, function (ResponseReceived $event): void {
            $this->app->make(LlmCallRecorder::class)->attemptFinished($event->response);
        });

        Event::listen(ConnectionFailed::class, function (ConnectionFailed $event): void {
            $this->app->make(LlmCallRecorder::class)->attemptFailed($event->exception);
        });
    }
}
