<?php

namespace App\Console\Commands;

use App\Enums\ProductStatus;
use App\Models\Product;
use App\Models\Topic;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Delete filed topics and everything generated from them, to start again.
 *
 * The clean-slate option, for when a topic list has been imported twice, run
 * against the wrong provider, or half-written by a pipeline that has since
 * been replaced — and reopening attempt by attempt is more bookkeeping than
 * the attempts are worth.
 *
 * This is the only command here that destroys work rather than rescheduling
 * it, so the defaults are the cautious ones:
 *
 *   - Long-form topics only. Daily briefs and the other recurring products
 *     are a different kind of thing, commissioned rather than filed, and are
 *     never touched unless their component is named outright.
 *   - Documents are kept. Deleting a topic sets its products' `topic_id` to
 *     null rather than deleting them, so nothing written survives only in a
 *     row that is about to go. --with-products deletes them too.
 *   - A published product is never deleted, with or without that flag. It is
 *     in the catalogue; somebody may be reading it.
 *
 * Re-importing afterwards is `topics:import`, which reads the same JSON
 * lists, so a purge costs nothing but the attempts themselves.
 */
class PurgeTopicsCommand extends Command
{
    protected $signature = 'topics:purge
        {component? : One component code, e.g. ES; all long-form products when omitted}
        {--with-products : Delete the documents too, except any that are published}
        {--dry-run : Show what would be deleted and change nothing}';

    protected $description = 'Delete filed topics and their generation history, to start again';

    public function handle(): int
    {
        $code = $this->argument('component');

        $topics = Topic::query()
            ->with('component')
            ->whereHas('component', fn ($query) => $code !== null
                ? $query->where('code', strtoupper($code))
                : $query->longForm())
            ->get();

        if ($topics->isEmpty()) {
            $this->components->info('No topics match.');

            return self::SUCCESS;
        }

        $ids = $topics->modelKeys();

        $tasks = DB::table('generation_tasks')->whereIn('topic_id', $ids)->count();
        $products = Product::whereIn('topic_id', $ids);
        $published = (clone $products)->where('status', ProductStatus::Published)->count();
        $deletableProducts = (clone $products)->where('status', '!=', ProductStatus::Published)->count();

        $this->table(
            ['What', 'Count', 'Then'],
            [
                ['Topics', $topics->count(), 'deleted'],
                ['Generation attempts', $tasks, 'deleted with them'],
                [
                    'Documents written',
                    $deletableProducts,
                    $this->option('with-products') ? 'deleted' : 'kept, detached from their topic',
                ],
                ['…of which published', $published, 'kept whatever the flags say'],
            ],
        );

        $this->newLine();
        $this->table(
            ['Code', 'Product', 'Topics'],
            $topics->groupBy(fn (Topic $topic) => $topic->component?->code ?? '—')
                ->map(fn ($group, $groupCode) => [
                    $groupCode,
                    $group->first()->component?->name ?? '—',
                    $group->count(),
                ])->values()->all(),
        );

        if ($this->option('dry-run')) {
            $this->components->info('Dry run — nothing was deleted.');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->components->warn('This cannot be undone. Re-import afterwards with: php artisan topics:import');

        if (! $this->confirm("Delete {$topics->count()} topic(s) and {$tasks} attempt(s)?", false)) {
            $this->components->info('Nothing was deleted.');

            return self::SUCCESS;
        }

        $deleted = 0;

        DB::transaction(function () use ($ids, &$deleted): void {
            if ($this->option('with-products')) {
                // Before the topics go: once they are deleted the products'
                // topic_id is null and there is no way back to them.
                Product::whereIn('topic_id', $ids)
                    ->where('status', '!=', ProductStatus::Published)
                    ->delete();
            }

            // Tasks cascade from the topic, and stages and audit fixes from
            // the task. Published products keep their row and lose their
            // topic_id.
            $deleted = Topic::whereIn('id', $ids)->delete();
        });

        $this->components->info("Deleted {$deleted} topic(s).");
        $this->line('  Re-import the client lists with: php artisan topics:import');
        $this->line('  They arrive inactive; --activate when a product type is signed off.');

        return self::SUCCESS;
    }
}
