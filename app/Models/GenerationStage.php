<?php

namespace App\Models;

use App\Enums\StageKey;
use App\Enums\StageStatus;
use App\Traits\HasPublicId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One step of a long-form document, and the record that it was paid for.
 *
 * The invariant worth stating: a stage marked `done` is never run again. That
 * is what makes an interrupted book resumable rather than a second $43, and
 * every method here is written to protect it.
 */
class GenerationStage extends Model
{
    use HasFactory, HasPublicId;

    protected $fillable = [
        'generation_task_id',
        'key',
        'sequence',
        'status',
        'prompt_snapshot',
        'output',
        'final_output',
        'ledger',
        'audit_report',
        'usage',
        'attempts',
        'error',
        'auto_approved_at',
        'check_results',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'key' => StageKey::class,
            'status' => StageStatus::class,
            'sequence' => 'integer',
            'attempts' => 'integer',
            'usage' => 'array',
            'check_results' => 'array',
            'auto_approved_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(GenerationTask::class, 'generation_task_id');
    }

    public function fixes(): HasMany
    {
        return $this->hasMany(AuditFix::class);
    }

    /**
     * Fixes aimed at this stage's text, whichever audit asked for them.
     */
    public function incomingFixes(): HasMany
    {
        return $this->hasMany(AuditFix::class, 'target_stage_id');
    }

    /**
     * The text to publish: corrected if it has been, original otherwise.
     *
     * Always read through this rather than touching either column. Reading
     * `output` directly ships the uncorrected draft; writing fixes into it
     * destroys the evidence a proofreader needs to judge a correction they
     * did not make.
     */
    public function readerText(): string
    {
        return (string) ($this->final_output ?? $this->output ?? '');
    }

    public function isDone(): bool
    {
        return $this->status === StageStatus::Done;
    }

    /**
     * Left `running` long enough that the worker holding it must be gone.
     *
     * A killed worker leaves a row that looks exactly like work in progress,
     * so the clock is the only thing that can tell them apart.
     */
    public function isStranded(int $afterSeconds): bool
    {
        return $this->status->mayBeStranded()
            && $this->started_at !== null
            && $this->started_at->lt(now()->subSeconds($afterSeconds));
    }

    /**
     * What this stage cost, from the usage it recorded.
     */
    public function costUsd(): float
    {
        return (float) ($this->usage['cost_usd'] ?? 0);
    }

    public function scopeUnfinished(Builder $query): Builder
    {
        return $query->whereIn('status', [StageStatus::Pending, StageStatus::Running, StageStatus::Failed]);
    }

    public function scopeOfKind(Builder $query, StageKey $key): Builder
    {
        return $query->where('key', $key);
    }

    /**
     * Stages in the order they are written.
     */
    public function scopeInOrder(Builder $query): Builder
    {
        return $query->orderBy('id');
    }
}
