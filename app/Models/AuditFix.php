<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One correction the audit asked for, and whether it took.
 *
 * A skipped fix is the dangerous case: the audit found a real error, the
 * correction did not land, and nothing about the finished document says so.
 * They are counted and shown to the proofreader for exactly that reason.
 */
class AuditFix extends Model
{
    use HasFactory;

    public const STATUS_APPLIED = 'applied';

    public const STATUS_SKIPPED = 'skipped';

    /** The quoted text is not in the target at all. */
    public const SKIP_NOT_FOUND = 'not_found';

    /** It appears more than once, so the replacement would be ambiguous. */
    public const SKIP_AMBIGUOUS = 'ambiguous';

    /** Find and replace are identical; applying it would change nothing. */
    public const SKIP_NO_CHANGE = 'no_change';

    /** The audit named a stage this document does not have. */
    public const SKIP_UNKNOWN_TARGET = 'unknown_target';

    protected $fillable = [
        'generation_stage_id',
        'target_stage_id',
        'target',
        'find',
        'replace',
        'reason',
        'status',
        'skip_reason',
        'priority',
    ];

    protected function casts(): array
    {
        return [
            'priority' => 'integer',
        ];
    }

    public function auditStage(): BelongsTo
    {
        return $this->belongsTo(GenerationStage::class, 'generation_stage_id');
    }

    public function targetStage(): BelongsTo
    {
        return $this->belongsTo(GenerationStage::class, 'target_stage_id');
    }

    public function wasApplied(): bool
    {
        return $this->status === self::STATUS_APPLIED;
    }

    public function scopeSkipped(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_SKIPPED);
    }

    /**
     * A skipped fix the audit ranked most serious. One of these is enough to
     * send the part back for a re-audit rather than on to a proofreader.
     */
    public function scopeCritical(Builder $query): Builder
    {
        return $query->where('priority', 1);
    }

    /**
     * How this reads on the proofreader's screen.
     */
    public function summary(): string
    {
        $head = str($this->find)->squish()->limit(60)->value();

        return $this->wasApplied()
            ? "Applied in {$this->target}: \"{$head}\""
            : "NOT applied in {$this->target} ({$this->skip_reason}): \"{$head}\"";
    }
}
