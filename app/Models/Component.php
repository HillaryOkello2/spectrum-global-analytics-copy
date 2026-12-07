<?php

namespace App\Models;

use App\Enums\Frequency;
use App\Enums\ProductStatus;
use App\Enums\Workflow;
use App\Traits\HasPublicId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class Component extends Model
{
    use HasFactory, HasPublicId;

    protected $fillable = [
        'name',
        'code',
        'ref_code',
        'assigned_llm_provider_id',
        'batch',
        'is_transactional',
        'is_virtual',
        'workflow',
        'sort_order',
        'color',
        'prompt_template',
        'prompt_version',
        'topic_prompt',
        'qa_prompt_template',
        'variables',
        'fixed_variables',
        'default_variables',
        'quality_rules',
        'title_template',
        'generation_frequency',
        'queue_name',
    ];

    /*
     * There is deliberately no `$attributes` default for `workflow`.
     *
     * An earlier data migration seeds the Abstract Papers component through
     * this model, and it runs before the workflow column exists. A model-level
     * default puts the column in that INSERT and breaks a fresh build of the
     * schema. The column's own default carries the value instead, and
     * `workflow()` below answers for a row that predates it.
     */

    protected function casts(): array
    {
        return [
            'batch' => 'integer',
            'is_transactional' => 'boolean',
            'is_virtual' => 'boolean',
            'variables' => 'array',
            'fixed_variables' => 'array',
            'default_variables' => 'array',
            'quality_rules' => 'array',
            'generation_frequency' => Frequency::class,
            'workflow' => Workflow::class,
        ];
    }

    /**
     * Whether this component's documents go through the staged pipeline.
     *
     * Every behaviour that differs between the client's six long-form products
     * and the three recurring ones turns on this, rather than on a list of
     * codes: a component's workflow is data, and the client may move one.
     *
     * A row written before the column existed, and a model built in memory
     * and not yet saved, both read as legacy — which is what they do. The
     * fallback is written here rather than as a `workflow()` method, because
     * Eloquent reads a method of an attribute's own name as a relationship
     * the moment that attribute is absent, which is exactly this case.
     */
    public function isLongForm(): bool
    {
        return ($this->workflow ?? Workflow::Legacy)->isLongForm();
    }

    /**
     * Components on the staged pipeline.
     */
    public function scopeLongForm(Builder $query): Builder
    {
        return $query->where('workflow', '!=', Workflow::Legacy->value);
    }

    /**
     * Components on the one-shot pipeline — the Daily Brief, Weekly Highlights
     * and Monthly Focus, whose prompts and flow are not changing.
     */
    public function scopeLegacyWorkflow(Builder $query): Builder
    {
        return $query->where('workflow', Workflow::Legacy->value);
    }

    /**
     * The most this component's documents may cost before the task stops.
     *
     * Read from config rather than the row, so a ceiling can be raised without
     * a database change during a pilot. The task copies the figure when it is
     * created; raising it later does not lift the ceiling on work in flight.
     */
    public function costLimitUsd(): float
    {
        return (float) (config('longform.cost_limits_usd')[$this->code]
            ?? config('longform.default_cost_limit_usd'));
    }

    /**
     * Whether a topic can be commissioned from the model for this component at
     * all. True for every component in the client's prompt pack — an admin can
     * ask for a suggested topic on demand.
     */
    public function canCommissionTopics(): bool
    {
        return ! $this->is_virtual
            && filled($this->topic_prompt)
            && filled($this->prompt_template);
    }

    /**
     * A component that writes nothing and instead presents what the others
     * have written. Abstract Papers is the only one: it carries every
     * published abstract in the catalogue, and its entries open the product
     * each abstract was lifted from.
     *
     * Virtual components are kept out of the generation pipeline, out of the
     * vault's editorial listing, and out of the tier access matrix — an
     * abstract is public to begin with (FR-09), so there is nothing for a tier
     * to unlock.
     */
    public function isVirtual(): bool
    {
        return (bool) $this->is_virtual;
    }

    /**
     * Components that actually produce documents — everything the generation
     * pipeline, the vault and the access matrix are about.
     */
    public function scopeGenerating(Builder $query): Builder
    {
        return $query->where('is_virtual', false);
    }

    /**
     * Whether the *scheduler* commissions topics unattended. Only the recurring
     * pulse products; the long-form components are commissioned by hand.
     */
    public function generatesOwnTopics(): bool
    {
        return $this->generation_frequency !== null && $this->canCommissionTopics();
    }

    /**
     * Component codes are unique, so routes accept either the public_id or the
     * human-readable code (e.g. `DB`).
     */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        if ($field !== null) {
            return parent::resolveRouteBinding($value, $field);
        }

        return static::query()
            ->where('public_id', $value)
            ->orWhere('code', $value)
            ->first();
    }

    public function assignedLlmProvider(): BelongsTo
    {
        return $this->belongsTo(LlmProvider::class, 'assigned_llm_provider_id');
    }

    /**
     * Every rating left on any of this component's products: the source of the
     * component-level star average, aggregated in one pass by the listing
     * queries rather than averaged per product by the caller.
     */
    public function productRatings(): HasManyThrough
    {
        return $this->hasManyThrough(ProductRating::class, Product::class);
    }

    /**
     * The same, counting only products the public can actually see, so the
     * catalogue's average matches the products it lists.
     */
    public function visibleProductRatings(): HasManyThrough
    {
        return $this->productRatings()
            ->where('products.status', ProductStatus::Published)
            ->where('products.is_hidden', false);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function topics(): HasMany
    {
        return $this->hasMany(Topic::class);
    }

    public function tierAllocations(): HasMany
    {
        return $this->hasMany(TierAllocation::class);
    }

    /**
     * Topics the scheduler created for this component, newest first — the basis
     * for deciding whether the next edition is due.
     */
    public function autoTopics(): HasMany
    {
        return $this->hasMany(Topic::class)->where('source', Topic::SOURCE_AUTO);
    }
}
