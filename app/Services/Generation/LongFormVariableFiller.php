<?php

namespace App\Services\Generation;

use App\Models\Topic;
use App\Services\Llm\LongForm\LongFormRunner;

/**
 * Supplies the slots an editor did not type, for a long-form product.
 *
 * The portal asks an editor for a title and a component, which is all an
 * editor should have to decide. The client's prompts want more than that: an
 * essay names a domain and a primary reader, a white paper names a country,
 * a policy domain and a fiscal context. Unfilled, the prompt will not render
 * and the document is never written.
 *
 * Separate from `TopicVariableFiller`, which the recurring products use,
 * because of where the request goes rather than what it asks. That one calls
 * the component's assigned provider through the driver manager; these six run
 * on whatever the long-form transport is, which may be a subscription with no
 * API credential at all. Asking through the same seam keeps one auth path
 * instead of two that can disagree about which account is funding the work.
 *
 * Filled once and stored, so a retry renders exactly the same document.
 */
class LongFormVariableFiller
{
    public function __construct(
        private readonly LongFormRunner $llm,
        private readonly LongFormPromptRenderer $renderer,
    ) {}

    public function fill(Topic $topic): Topic
    {
        if ($topic->hasOwnPrompt()) {
            return $topic;
        }

        $component = $topic->component;
        $filled = $topic->variables ?? [];

        $missing = $this->missing($topic, $filled);

        if ($missing === []) {
            return $topic;
        }

        $answers = $this->ask($topic, $missing);

        // Anything the model declined to answer is filled from the title
        // rather than left empty: a rendered prompt with a missing slot
        // throws, and a slightly generic value beats no document at all.
        foreach ($missing as $slot) {
            $filled[$slot] = $answers[$slot] ?? $topic->title;
        }

        $topic->update(['variables' => $filled]);

        return $topic->refresh();
    }

    /**
     * Slots the prompt uses that nothing has a value for.
     *
     * Read from the template itself rather than from the component's
     * declared list: the list is maintained by hand and the template is the
     * thing that actually has to render.
     *
     * @param  array<string, string>  $filled
     * @return array<int, string>
     */
    private function missing(Topic $topic, array $filled): array
    {
        $component = $topic->component;

        $supplied = [
            ...array_keys($component->default_variables ?? []),
            ...array_keys($filled),
            ...array_keys($component->fixed_variables ?? []),
            // Supplied by the system at render time.
            'DATE', 'DOCUMENT_REF', 'REFERENCE', 'TAGLINE',
        ];

        return array_values(array_diff(
            $this->renderer->slotsIn((string) $component->prompt_template),
            $supplied,
        ));
    }

    /**
     * @param  array<int, string>  $missing
     * @return array<string, string>
     */
    private function ask(Topic $topic, array $missing): array
    {
        $slots = implode(', ', $missing);

        $prompt = <<<PROMPT
            An editor has commissioned this document:

            Product: {$topic->component->name}
            Title: {$topic->title}

            Fill in the briefing values below so the writer can start. Judge each
            from the title alone. Be specific and plausible; do not hedge, do not
            explain, do not ask questions.

            Values needed: {$slots}

            Reply with a single JSON object and nothing else: one key per value
            named exactly as above, each a short string.
            PROMPT;

        $text = $this->llm->run($prompt)->text;

        return $this->decode($text, $missing);
    }

    /**
     * @param  array<int, string>  $missing
     * @return array<string, string>
     */
    private function decode(string $text, array $missing): array
    {
        // The reply is usually a fenced block and sometimes a sentence first.
        if (preg_match('/\{.*\}/s', $text, $match) !== 1) {
            return [];
        }

        $decoded = json_decode($match[0], true);

        if (! is_array($decoded)) {
            return [];
        }

        $answers = [];

        foreach ($missing as $slot) {
            if (isset($decoded[$slot]) && is_scalar($decoded[$slot])) {
                $answers[$slot] = trim((string) $decoded[$slot]);
            }
        }

        return array_filter($answers, fn (string $value) => $value !== '');
    }
}
