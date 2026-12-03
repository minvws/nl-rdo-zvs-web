<?php

declare(strict_types=1);

namespace App\Enums;

use function __;

enum UserActiveFilter: string
{
    case ACTIVE = 'active';
    case INACTIVE = 'inactive';
    case ALL = 'all';

    public function label(): string
    {
        return match ($this) {
            self::ACTIVE => __('user.filter.active.active'),
            self::INACTIVE => __('user.filter.active.inactive'),
            self::ALL => __('user.filter.active.all'),
        };
    }
}
