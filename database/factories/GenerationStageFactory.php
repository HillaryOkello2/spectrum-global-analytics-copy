<?php

namespace Database\Factories;

use App\Enums\StageKey;
use App\Enums\StageStatus;
use App\Models\GenerationStage;
use App\Models\GenerationTask;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GenerationStage>
 */
class GenerationStageFactory extends Factory
{
    protected $model = GenerationStage::class;

    public function definition(): array
    {
        return [
            'generation_task_id' => GenerationTask::factory(),
            'key' => StageKey::Draft,
            'sequence' => 0,
            'status' => StageStatus::Pending,
            'attempts' => 0,
        ];
    }

    public function done(string $output = 'The written document.'): static
    {
        return $this->state(fn () => [
            'status' => StageStatus::Done,
            'output' => $output,
            'attempts' => 1,
            'started_at' => now()->subMinutes(5),
            'completed_at' => now(),
            'usage' => ['cost_usd' => 1.25, 'output_tokens' => 20000],
        ]);
    }

    public function running(): static
    {
        return $this->state(fn () => [
            'status' => StageStatus::Running,
            'attempts' => 1,
            'started_at' => now(),
        ]);
    }

    public function chapter(int $number): static
    {
        return $this->state(fn () => ['key' => StageKey::Chapter, 'sequence' => $number]);
    }
}
