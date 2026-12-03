<?php

declare(strict_types=1);

namespace App\Models\Builder\Petition\Filters;

use App\Models\Petition;
use App\ValueObjects\CalendarDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use Spatie\QueryBuilder\Filters\Filter;

use function is_string;
use function sprintf;

/**
 * Filters on the creation date as the user sees it, so the day boundaries are taken in the
 * display timezone instead of in UTC.
 *
 * @implements Filter<Petition>
 */
class CreatedAtFilter implements Filter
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

        $timezone = Config::string('app.display_timezone');
        $day = $date->format(CalendarDate::DEFAULT_STRING_FORMAT);
        $boundary = $this->operator === '>='
            ? CarbonImmutable::parse(sprintf('%s 00:00:00', $day), $timezone)
            : CarbonImmutable::parse(sprintf('%s 23:59:59.999999', $day), $timezone);

        $query->where($query->getModel()->qualifyColumn('created_at'), $this->operator, $boundary->utc());
    }
}
