<?php

namespace App\Console\Commands;

use App\Enums\Frequency;
use App\Models\Component;
use App\Models\Topic;
use App\Services\Generation\LongFormPromptPack;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Load the client's topic lists.
 *
 * Six hundred topics across the six products, each with the title an editor
 * would otherwise have typed and the values the prompts would otherwise ask
 * the model to invent — a tagline for every one, and for the white papers a
 * country, a policy domain and the core problem as well. Using the client's
 * own values rather than guessed ones is the difference between a document
 * about what they asked for and a document about something adjacent.
 *
 * **Imported inactive by default**, and that is the important part. An active
 * topic is picked up by the scheduler and written, so importing six hundred
 * live topics commits the budget before anyone has read a single finished
 * document. The client's own plan is to sign off each product type first.
 * `--activate` is the deliberate second step.
 */
class ImportTopicsCommand extends Command
{
    protected $signature = 'topics:import
        {component? : One component code, or all six when omitted}
        {--limit= : Import only the first N of each list}
        {--only= : Import one topic by its number in the list}
        {--activate : Make them live, so the scheduler will start them}
        {--dry-run : Show what would be imported and change nothing}';

    protected $description = "Load the client's topic lists into topics";

    public function handle(): int
    {
        $codes = $this->argument('component') !== null
            ? [strtoupper($this->argument('component'))]
            : LongFormPromptPack::codes();

        $rows = [];
        $imported = 0;

        foreach ($codes as $code) {
            $component = Component::where('code', $code)->first();

            if ($component === null) {
                $this->components->warn("No component {$code}; skipped.");

                continue;
            }

            $topics = $this->listFor($code);

            if ($topics === null) {
                $this->components->warn("No topic list for {$code}; skipped.");

                continue;
            }

            [$created, $skipped] = $this->importList($component, $topics);

            $imported += $created;
            $rows[] = [$code, $component->name, count($topics), $created, $skipped];
        }

        if ($rows === []) {
            $this->components->error('Nothing to import.');

            return self::FAILURE;
        }

        $this->table(['Code', 'Product', 'In list', 'Imported', 'Already there'], $rows);

        if ($this->option('dry-run')) {
            $this->components->info('Dry run — nothing was written.');

            return self::SUCCESS;
        }

        $this->components->info("Imported {$imported} topic(s).");

        if (! $this->option('activate')) {
            $this->line('  They are inactive, so the scheduler will not start any of them.');
            $this->line('  Activate when a product type has been signed off:');
            $this->line('    php artisan topics:import '.($codes[0] ?? 'ES').' --only=12 --activate');
        } else {
            $this->components->warn('These are live. The scheduler will start them, oldest first,');
            $this->line('  within the limits in config/longform.php.');
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<int, array<string, mixed>>  $topics
     * @return array{0: int, 1: int}
     */
    private function importList(Component $component, array $topics): array
    {
        $created = 0;
        $skipped = 0;
        $only = $this->option('only') !== null ? (int) $this->option('only') : null;
        $limit = $this->option('limit') !== null ? (int) $this->option('limit') : null;

        foreach ($topics as $index => $entry) {
            if ($only !== null && (int) ($entry['number'] ?? 0) !== $only) {
                continue;
            }

            if ($only === null && $limit !== null && $index >= $limit) {
                break;
            }

            $title = trim((string) ($entry['title'] ?? ''));

            if ($title === '') {
                continue;
            }

            // Loosely, as the client's note asks: the same topic retyped with
            // different quotes or spacing is the same topic, and importing it
            // twice would write the document twice.
            if ($this->alreadyFiled($component, $title)) {
                $skipped++;

                continue;
            }

            if (! $this->option('dry-run')) {
                Topic::create([
                    'component_id' => $component->id,
                    'title' => Str::limit($title, 250, ''),
                    'frequency' => Frequency::Monthly,
                    'source' => Topic::SOURCE_MANUAL,
                    'variables' => $this->variablesFor($entry),
                    // Inactive unless asked: an active topic is a document
                    // the scheduler will pay for.
                    'is_active' => (bool) $this->option('activate'),
                ]);
            }

            $created++;
        }

        return [$created, $skipped];
    }

    /**
     * The values the client supplied, which the prompts would otherwise ask
     * the model to invent.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, string>
     */
    private function variablesFor(array $entry): array
    {
        $variables = [];

        if (filled($entry['tagline'] ?? null)) {
            $variables['TAGLINE'] = (string) $entry['tagline'];
        }

        foreach ((array) ($entry['variables'] ?? []) as $key => $value) {
            if (filled($value)) {
                $variables[(string) $key] = (string) $value;
            }
        }

        return $variables;
    }

    private function alreadyFiled(Component $component, string $title): bool
    {
        $needle = $this->normalise($title);

        return $component->topics()
            ->pluck('title')
            ->contains(fn (string $existing) => $this->normalise($existing) === $needle);
    }

    private function normalise(string $title): string
    {
        return Str::of($title)->lower()->replace(['’', '‘', '“', '”', '–', '—'], ["'", "'", '"', '"', '-', '-'])
            ->replaceMatches('/[^a-z0-9]+/', ' ')->squish()->value();
    }

    /**
     * @return array<int, array<string, mixed>>|null
     */
    private function listFor(string $code): ?array
    {
        $path = database_path("seeders/topics/{$code}.json");

        if (! is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : null;
    }
}
