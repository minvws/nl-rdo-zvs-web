<?php

declare(strict_types=1);

namespace App\Models\Builder\Petition\Filters;

use App\Models\Petition;
use App\ValueObjects\CalendarDate;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Spatie\QueryBuilder\Filters\Filter;

use function is_string;

/**
 * @implements Filter<Petition>
 */
class DateOfEntryFilter implements Filter
{
    public function __construct(private readonly string $operator)
    {
    }

    public function __invoke(Builder $query, mixed $value, string $property = ''): void
    {
        if (!is_string($value)) {
            return;
        }

        try {
            $date = CalendarDate::createFromFormat(CalendarDate::DEFAULT_STRING_FORMAT, $value);
        } catch (InvalidArgumentException) {
            return;
        }

        $query->where(
            $query->getModel()->qualifyColumn('date_of_entry'),
            $this->operator,
            $date->format(CalendarDate::DEFAULT_STRING_FORMAT),
        );
    }
}
