<?php

namespace App\Console\Commands;

use App\Models\Component;
use App\Models\Topic;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Switch filed topics on or off for the scheduler.
 *
 * `topics:import --activate` can only ever turn topics on, and only as it
 * files them. This is the switch: it works on topics already in the table,
 * both ways, so a list can be narrowed to a handful without deleting
 * anything — which is what showing a client one of each product needs.
 *
 * Why narrowing matters: the scheduler takes the oldest unwritten topic
 * first, and `max_concurrent` lets one document run at a time. A hundred
 * live essays filed before the first white paper means a hundred essays get
 * written before any white paper does. Being live is a queue position, not a
 * permission.
 */
class ActivateTopicsCommand extends Command
{
    protected $signature = 'topics:activate
        {component? : One component code, e.g. WP; all long-form products when omitted}
        {--only= : Just the Nth topic of each list, counted as the client numbered them}
        {--limit= : Just the first N of each list}
        {--off : Make them inactive instead}
        {--dry-run : Show what would change and change nothing}';

    protected $description = 'Make filed topics live, or take them out of the queue';

    public function handle(): int
    {
        $live = ! $this->option('off');
        $topics = $this->matching();

        if ($topics->isEmpty()) {
            $this->components->info('No topics match.');

            return self::SUCCESS;
        }

        $changing = $topics->filter(fn (Topic $topic) => (bool) $topic->is_active !== $live);

        $this->table(
            ['Code', 'Topic', 'Was', 'Becomes'],
            $topics->take(25)->map(fn (Topic $topic) => [
                $topic->component?->code ?? '—',
                str($topic->title)->limit(48),
                $topic->is_active ? 'live' : 'inactive',
                $live ? 'live' : 'inactive',
            ])->all(),
        );

        if ($topics->count() > 25) {
            $this->line('  … and '.($topics->count() - 25).' more.');
        }

        $this->newLine();
        $this->components->info(
            $changing->count().' of '.$topics->count().' topic(s) change; the rest are already '
            .($live ? 'live' : 'inactive').'.'
        );

        if ($this->option('dry-run')) {
            $this->components->info('Dry run — nothing was changed.');

            return self::SUCCESS;
        }

        Topic::whereIn('id', $changing->pluck('id')->all())->update(['is_active' => $live]);

        $live
            ? $this->components->warn($changing->count().' topic(s) are live. The scheduler will start them, oldest first.')
            : $this->components->info($changing->count().' topic(s) are out of the queue. Anything already running finishes.');

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, Topic>
     */
    private function matching(): Collection
    {
        $code = $this->argument('component');

        $codes = $code !== null
            ? [strtoupper($code)]
            : Component::query()->longForm()->pluck('code')->all();

        // Per component, so --only=3 means the third of each list rather
        // than the third row of a pile of six lists. Id order is import
        // order, which is the order the client numbered them in.
        return collect($codes)
            ->flatMap(function (string $componentCode): array {
                $query = Topic::query()
                    ->with('component')
                    ->whereHas('component', fn ($q) => $q->where('code', $componentCode))
                    ->orderBy('id');

                if ($this->option('only') !== null) {
                    return $query->skip(max(0, (int) $this->option('only') - 1))->take(1)->get()->all();
                }

                if ($this->option('limit') !== null) {
                    return $query->take((int) $this->option('limit'))->get()->all();
                }

                return $query->get()->all();
            })
            ->values();
    }
}
