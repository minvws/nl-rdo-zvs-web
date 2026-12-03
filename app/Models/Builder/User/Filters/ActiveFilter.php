<?php

declare(strict_types=1);

namespace App\Models\Builder\User\Filters;

use App\Enums\UserActiveFilter;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Spatie\QueryBuilder\Filters\Filter;

use function is_string;

/**
 * Shows only active users unless the inactive or all option is chosen, so an unknown value falls back to the default.
 *
 * @implements Filter<User>
 */
class ActiveFilter implements Filter
{
    public function __invoke(Builder $query, mixed $value, string $property): void
    {
        $filterValue = is_string($value) ? UserActiveFilter::tryFrom($value) : null;

        match ($filterValue) {
            UserActiveFilter::INACTIVE => $query->where('active', false),
            UserActiveFilter::ALL => null,
            default => $query->where('active', true),
        };
    }
}
