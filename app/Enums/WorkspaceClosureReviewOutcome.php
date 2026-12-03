<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum WorkspaceClosureReviewOutcome: string implements HasLabel
{
    case FollowUp = 'follow_up';
    case RecommendClosure = 'recommend_closure';

    public function getLabel(): string
    {
        return match ($this) {
            self::FollowUp => 'Follow-up planned',
            self::RecommendClosure => 'Closure recommended',
        };
    }
}
