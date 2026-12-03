<?php

namespace App\Models;

use App\Enums\WorkspaceClosureReviewOutcome;
use App\Models\Concerns\HasPublicId;
use Database\Factories\WorkspaceClosureReviewFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'workspace_id', 'paid_access_ended_at', 'reviewed_by_user_id',
    'outcome', 'last_contacted_on', 'follow_up_on', 'notes',
    'deletion_approved_at', 'deletion_approved_by_user_id',
])]
class WorkspaceClosureReview extends Model
{
    /** @use HasFactory<WorkspaceClosureReviewFactory> */
    use HasFactory;

    use HasPublicId;

    protected function casts(): array
    {
        return [
            'paid_access_ended_at' => 'datetime',
            'outcome' => WorkspaceClosureReviewOutcome::class,
            'last_contacted_on' => 'date',
            'follow_up_on' => 'date',
            'deletion_approved_at' => 'datetime',
        ];
    }
}
