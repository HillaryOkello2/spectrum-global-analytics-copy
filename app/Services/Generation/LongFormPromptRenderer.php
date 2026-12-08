<?php

namespace App\Services\Generation;

use App\Exceptions\UnresolvedPromptPlaceholderException;
use App\Models\Topic;
use Carbon\CarbonInterface;

/**
 * Fills the slots in a long-form prompt, and only those.
 *
 * The six new prompts cannot go through the renderer the recurring products
 * use. That one treats every `[UPPERCASE]` token as a slot and throws when it
 * cannot fill one — and the new prompts are full of bracketed words that are
 * not slots at all but instructions to the model about how to mark its own
 * text: `[UNVERIFIED]`, `[VERIFY]`, `[SIMULATED]`, `[ANALYST JUDGMENT]`.
 * Rendered through the old renderer, all six would fail before reaching the
 * model.
 *
 * So the slot syntax here is `{{VARIABLE}}`, and square brackets are left
 * exactly as written. That also means the two renderers can coexist: the
 * Daily Brief keeps its `[DOCUMENT_REF]`, and nothing about it changes.
 *
 * Substitution is a single pass. A value that itself contains `{{...}}` —
 * a topic title quoting the prompt, say — must not be rescanned and filled.
 */
class LongFormPromptRenderer
{
    /**
     * Doubled braces, uppercase only. A single brace, a lowercase name and
     * anything in square brackets are all left alone.
     */
    private const SLOT = '/\{\{([A-Z][A-Z0-9_]*)\}\}/';

    /**
     * @param  array<string, string>  $variables
     *
     * @throws UnresolvedPromptPlaceholderException
     */
    public function render(string $template, array $variables): string
    {
        $missing = [];

        $rendered = preg_replace_callback(self::SLOT, function (array $match) use ($variables, &$missing): string {
            [$slot, $key] = $match;

            if (! array_key_exists($key, $variables) || $variables[$key] === null) {
                // An unfilled slot must never reach the model: a document
                // that prints "{{BOOK_TOPIC}}" on its cover has gone to a
                // sovereign client with a template artefact on page one.
                $missing[] = $key;

                return $slot;
            }

            return (string) $variables[$key];
        }, $template);

        if ($missing !== []) {
            throw UnresolvedPromptPlaceholderException::for(array_values(array_unique($missing)));
        }

        return $rendered;
    }

    /**
     * The prompt for one stage of one topic.
     */
    public function renderFor(Topic $topic, string $documentRef, ?CarbonInterface $at = null): string
    {
        return $this->render(
            $topic->hasOwnPrompt() ? $topic->prompt_text : (string) $topic->component->prompt_template,
            $this->variablesFor($topic, $documentRef, $at),
        );
    }

    /**
     * Every value the prompt can ask for.
     *
     * Merge order is widest to narrowest, and the system's own values win
     * outright. A topic may not decide its own document reference or the
     * date the document is written against — the first is allocated by the
     * code sequence and printed on the cover, and the second is fixed for
     * the life of the task so a book does not change its mind about "today"
     * between chapter one and chapter fourteen.
     *
     * @return array<string, string>
     */
    public function variablesFor(Topic $topic, string $documentRef, ?CarbonInterface $at = null): array
    {
        $at ??= now();
        $component = $topic->component;

        return [
            // The house strapline, as a floor only. Every one of the
            // client's topic lists carries a tagline per document — "use or
            // improve", the essay prompt says — and putting the house one
            // last would overwrite it on every topic, telling the model that
            // the essay's tagline is the company's.
            'TAGLINE' => 'A New Security Architecture for a Fractured World',
            ...($component->default_variables ?? []),
            ...($topic->variables ?? []),
            ...($component->fixed_variables ?? []),
            'DOCUMENT_REF' => $documentRef,
            // The client's prompts print this as a human date. `m.d.y` — the
            // format the recurring products use — reads "12.01.26" as
            // 12 January to a model, and the whole point of these documents
            // is that their dates are right.
            'DATE' => $at->format('j F Y'),
            // The Close-Circuit Brief's own name for the same thing.
            'REFERENCE' => $documentRef,
        ];
    }

    /**
     * The product's own name, from the component's title template.
     *
     * Falls back to the topic's title, which is what an editor typed and is
     * always a reasonable name. Never returns an unrendered template: a
     * product called "{{TOPIC}}" is what the first live run produced.
     */
    public function renderTitle(Topic $topic, ?CarbonInterface $at = null): string
    {
        $template = $topic->component->title_template;

        if (blank($template)) {
            return $topic->title;
        }

        try {
            $rendered = trim($this->render($template, $this->variablesFor($topic, '', $at)));
        } catch (UnresolvedPromptPlaceholderException) {
            return $topic->title;
        }

        return $rendered !== '' ? $rendered : $topic->title;
    }

    /**
     * Which slots a template actually uses.
     *
     * Lets the variable filler ask the model for exactly the missing ones
     * instead of a fixed list that drifts from the prompts.
     *
     * @return array<int, string>
     */
    public function slotsIn(string $template): array
    {
        preg_match_all(self::SLOT, $template, $matches);

        return array_values(array_unique($matches[1] ?? []));
    }
}
