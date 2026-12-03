<?php

namespace App\Policies;

use App\Models\User;

class WorkspaceClosureReviewPolicy
{
    public function review(User $user): bool
    {
        return $user->is_admin;
    }
}
