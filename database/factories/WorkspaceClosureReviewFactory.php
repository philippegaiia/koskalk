<?php

namespace Database\Factories;

use App\Enums\WorkspaceClosureReviewOutcome;
use App\Models\Workspace;
use App\Models\WorkspaceClosureReview;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WorkspaceClosureReview>
 */
class WorkspaceClosureReviewFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => Workspace::factory(),
            'paid_access_ended_at' => now()->subDay(),
            'outcome' => WorkspaceClosureReviewOutcome::FollowUp,
        ];
    }
}
