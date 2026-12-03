<?php

declare(strict_types=1);

namespace App\Enums;

use function __;

enum RevisedDecisionReason: string
{
    case COURT_RULING = 'court_ruling';
    case EX_OFFICIO = 'ex_officio';

    public function label(): string
    {
        return __('revised_decision_reason.' . $this->value);
    }
}
