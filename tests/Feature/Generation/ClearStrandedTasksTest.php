<?php

use App\Enums\StageKey;
use App\Enums\StageStatus;
use App\Enums\TaskStatus;
use App\Enums\Workflow;
use App\Models\Component;
use App\Models\GenerationStage;
use App\Models\GenerationTask;
use App\Models\Topic;

function strandedTask(TaskStatus $status, int $minutesAgo, string $code = 'ES'): GenerationTask
{
    $task = GenerationTask::factory()
        ->for(Topic::factory()->for(Component::factory()->longForm(Workflow::Single)->state(['code' => $code])))
        ->create(['status' => $status]);

    $task->forceFill(['updated_at' => now()->subMinutes($minutesAgo)])->saveQuietly();

    return $task;
}

it('fails a task nothing has touched', function (): void {
    $task = strandedTask(TaskStatus::QaRunning, 90);

    $this->artisan('generation:clear-stranded')
        ->expectsConfirmation('Mark 1 task(s) failed?', 'yes')
        ->assertSuccessful();

    expect($task->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->last_error)->toContain('Abandoned');
});

it('leaves a task alone while it is still moving', function (): void {
    $task = strandedTask(TaskStatus::Generating, 3);

    $this->artisan('generation:clear-stranded')->assertSuccessful();

    expect($task->refresh()->status)->toBe(TaskStatus::Generating);
});

/**
 * A book chapter can take half an hour inside one stage without the task row
 * being written to. Reading only the task would fail work that is running,
 * and paid for, right now.
 */
it('counts a stage being written as the task being alive', function (): void {
    $task = strandedTask(TaskStatus::Generating, 120);

    GenerationStage::factory()->create([
        'generation_task_id' => $task->id,
        'key' => StageKey::Chapter,
        'status' => StageStatus::Running,
    ]);

    $this->artisan('generation:clear-stranded')->assertSuccessful();

    expect($task->refresh()->status)->toBe(TaskStatus::Generating);
});

it('never touches a document a human has', function (): void {
    $task = strandedTask(TaskStatus::AwaitingProofreading, 500);

    $this->artisan('generation:clear-stranded')->assertSuccessful();

    expect($task->refresh()->status)->toBe(TaskStatus::AwaitingProofreading);
});

it('can be held to one component', function (): void {
    $keep = strandedTask(TaskStatus::Queued, 90, 'ES');
    $clear = strandedTask(TaskStatus::Queued, 90, 'BS');

    $this->artisan('generation:clear-stranded --component=BS')
        ->expectsConfirmation('Mark 1 task(s) failed?', 'yes')
        ->assertSuccessful();

    expect($clear->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($keep->refresh()->status)->toBe(TaskStatus::Queued);
});

it('changes nothing on a dry run', function (): void {
    $task = strandedTask(TaskStatus::Queued, 90);

    $this->artisan('generation:clear-stranded --dry-run')->assertSuccessful();

    expect($task->refresh()->status)->toBe(TaskStatus::Queued);
});

/**
 * The point of the command: a stranded task counts against max_concurrent
 * for ever, and enough of them stop the scheduler starting anything, with
 * nothing in the output to say why.
 */
it('frees the concurrency gate it was holding', function (): void {
    strandedTask(TaskStatus::Queued, 90);

    $inFlight = fn () => GenerationTask::whereIn('status', ['queued', 'generating', 'qa_running', 'revising'])
        ->whereHas('topic.component', fn ($q) => $q->longForm())->count();

    expect($inFlight())->toBe(1);

    $this->artisan('generation:clear-stranded')
        ->expectsConfirmation('Mark 1 task(s) failed?', 'yes')
        ->assertSuccessful();

    expect($inFlight())->toBe(0);
});
