<?php

declare(strict_types=1);

namespace App\Enums;

use function __;

/**
 * The options of the assignee filter on the petition overview that are not a single user.
 */
enum AssignedUserFilterOption: string
{
    case NONE = 'none';
    case INACTIVE = 'inactive';

    public function label(): string
    {
        return match ($this) {
            self::NONE => __('petition.filter.unassigned'),
            self::INACTIVE => __('petition.filter.all_inactive_assigned_users'),
        };
    }
}
