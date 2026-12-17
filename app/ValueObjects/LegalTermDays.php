<?php

declare(strict_types=1);

namespace App\ValueObjects;

use function __;
use function abs;

/**
 * The days a petition is within or outside its legal term, counted from a reference date.
 * The deadline itself is still within the term.
 */
readonly class LegalTermDays
{
    private function __construct(
        public bool $isOutsideTerm,
        public int $days,
    ) {
    }

    public static function count(CalendarDate $deadline, CalendarDate $referenceDate): self
    {
        return new self(
            isOutsideTerm: $deadline->isBefore($referenceDate),
            days: abs($deadline->diffInDays($referenceDate)),
        );
    }

    public function label(): string
    {
        return $this->isOutsideTerm
            ? __('petition.days_outside_legal_term')
            : __('petition.days_within_legal_term');
    }
}
