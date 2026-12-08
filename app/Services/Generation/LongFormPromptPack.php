<?php

namespace App\Services\Generation;

use App\Enums\Workflow;

/**
 * The client's six long-form prompts, and the settings each needs.
 *
 * One definition, read from two places that must not disagree: the seeder,
 * which is what a fresh install gets, and the data migration, which is how
 * production gets it without a seeder run. When those two drift, a developer's
 * machine and the live site generate different documents from the same code,
 * and nothing says so.
 *
 * The prompt text itself stays in files under `database/seeders/prompts/v2/`
 * rather than here: it is the client's, it is long, and a newer version
 * should be a file replacement and a version bump, not a code change.
 */
class LongFormPromptPack
{
    /**
     * Bumped when the client sends new wording. Recorded on the component and
     * copied onto every task, so a complaint about a document can be traced
     * to the prompt that wrote it.
     */
    public const VERSION = 'v2.1-2026-12';

    /**
     * Per component: the editorial slots a topic supplies, the values it does
     * not have to, and what a script checks afterwards.
     *
     * The word ranges are the client's own, taken from the "Output length"
     * line of each prompt in their library — not derived from the target
     * variable. That distinction cost a document: the essay range was first
     * set to the target plus or minus ten per cent (4,050–4,950), while the
     * client specifies 4,000–6,000, so a perfectly good 5,277-word essay was
     * reported as too long.
     *
     * The targets sit near the top of each range rather than at the example
     * value in the library. A model told "about 4,500 words" writes about
     * 4,500 words — it obeys the number it is given, and the number it was
     * given was the bottom of what the client wanted.
     *
     * Table minimums are checked by script rather than asked of the model
     * because asking did not work: chapters told to carry three to nine
     * tables came back with between zero and three.
     *
     * @var array<string, array<string, mixed>>
     */
    public const SETTINGS = [
        'ES' => [
            'workflow' => Workflow::Single,
            'subject' => 'TOPIC',
            'variables' => ['TOPIC', 'DOMAIN', 'PRIMARY_READER'],
            'defaults' => ['WORD_COUNT' => '5500', 'THESIS_ANGLE' => 'none given'],
            'rules' => [
                // 4,000–6,000 words, about 10–14 pages.
                'min_words' => 4000, 'max_words' => 6000, 'min_tables' => 1,
                'must_contain' => ['thesis', 'objection', 'indicator'],
            ],
        ],
        'BS' => [
            'workflow' => Workflow::Book,
            'subject' => 'BOOK_TOPIC',
            'variables' => ['BOOK_TOPIC', 'CORE_QUESTION', 'READER'],
            'defaults' => ['CHAPTERS' => '14', 'WORDS_PER_CHAPTER' => '6500'],
            // A book is measured per chapter, not as one total: ninety
            // thousand words that are all chapter one is not a book.
            'rules' => [
                // 70,000–100,000 words in all; 14 chapters of 6,500 lands at 91,000.
                'min_words' => 70000, 'max_words' => 100000,
                'min_tables' => 3, 'words_per_chapter' => 6500, 'chapter_tolerance' => 0.15,
                'must_contain' => ['decision', 'source'],
            ],
        ],
        'RP' => [
            'workflow' => Workflow::Single,
            'subject' => 'TITLE',
            'variables' => ['TITLE', 'RESEARCH_QUESTION', 'DOMAIN', 'METHOD_PREFERENCE'],
            'defaults' => ['LENGTH' => '12000'],
            'rules' => [
                // 8,000–14,000 words, 15–40 pages.
                'min_words' => 8000, 'max_words' => 14000, 'min_tables' => 4,
                'must_contain' => ['ACH', 'robustness', 'scenario', 'references'],
            ],
        ],
        'CC' => [
            'workflow' => Workflow::Single,
            'subject' => 'BRIEF_TITLE',
            'variables' => ['BRIEF_TITLE', 'KEY_QUESTION', 'CATEGORY', 'READERS'],
            'defaults' => ['HORIZON' => '90 days'],
            'rules' => [
                // 3,500–5,500 words, 8–12 pages including tables.
                'min_words' => 3500, 'max_words' => 5500, 'min_tables' => 5,
                'must_contain' => ['key judgment', 'timeline', 'red team'],
            ],
        ],
        'WP' => [
            'workflow' => Workflow::Parts,
            'subject' => 'WHITE_PAPER_TITLE',
            'variables' => [
                'WHITE_PAPER_TITLE', 'COUNTRY', 'POLICY_DOMAIN', 'CORE_PROBLEM',
                'TARGET_YEAR', 'FISCAL_CONTEXT', 'ISSUING_BODY',
            ],
            'defaults' => [],
            'rules' => [
                // 12,000–18,000 words, 30–45 pages, produced in parts.
                'min_words' => 12000, 'max_words' => 18000, 'min_tables' => 5,
                'must_contain' => ['options', 'cost', 'roadmap', 'risk register', 'KPI'],
            ],
        ],
        'HM' => [
            'workflow' => Workflow::Parts,
            'subject' => 'EXERCISE_TITLE',
            'variables' => ['EXERCISE_TITLE', 'SCENARIO_THEME', 'PARTICIPANTS'],
            'defaults' => ['DURATION' => '4 hours', 'TEAMS' => '6', 'DIFFICULTY' => 'Hard', 'FORMAT' => 'Hybrid'],
            'rules' => [
                // A complete exercise pack of 12,000–20,000 words, in parts.
                'min_words' => 12000, 'max_words' => 20000, 'min_tables' => 4,
                'must_contain' => ['inject', 'role card', 'scoring', '[SIMULATED]'],
            ],
        ],
    ];

    /**
     * @return array<int, string>
     */
    public static function codes(): array
    {
        return array_keys(self::SETTINGS);
    }

    public static function covers(string $code): bool
    {
        return isset(self::SETTINGS[$code]);
    }

    /**
     * The component columns this pack sets, or null when the prompt file did
     * not ship.
     *
     * A missing file leaves the component exactly as it was. Blanking a
     * component's only instruction because a deploy was incomplete would be
     * far worse than running an older prompt.
     *
     * @return array<string, mixed>|null
     */
    public static function attributesFor(string $code): ?array
    {
        if (! self::covers($code)) {
            return null;
        }

        $prompt = self::promptFor($code);

        if ($prompt === null) {
            return null;
        }

        $settings = self::SETTINGS[$code];

        return array_filter([
            // The workflow belongs here, not only in the data migration: a
            // fresh install that seeds these six as `legacy` would write
            // them in one call with a prompt built for stages.
            'workflow' => $settings['workflow'],
            'prompt_template' => $prompt,
            'prompt_version' => self::VERSION,
            'qa_prompt_template' => self::auditPrompt(),
            'variables' => $settings['variables'],
            'default_variables' => $settings['defaults'],
            'quality_rules' => $settings['rules'],
            // The product's name comes from the editor's topic title, through
            // the slot this component calls its subject.
            'title_template' => '{{'.$settings['subject'].'}}',
        ], fn ($value) => $value !== null);
    }

    public static function promptFor(string $code): ?string
    {
        return self::read(self::directory()."/{$code}.txt");
    }

    /**
     * The audit prompt the six share. The recurring products keep QC.txt and
     * QC-DB.txt, which require a document shape these six do not have.
     */
    public static function auditPrompt(): ?string
    {
        return self::read(self::directory().'/QC-LONGFORM.txt');
    }

    public static function directory(): string
    {
        return database_path('seeders/prompts/v2');
    }

    private static function read(string $path): ?string
    {
        return is_file($path) && is_readable($path) ? (string) file_get_contents($path) : null;
    }
}
