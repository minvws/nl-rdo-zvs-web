<?php

declare(strict_types=1);

namespace App\Validation\Rules;

use App\Enums\DecisionPeriodType;
use App\Enums\TermType;
use App\Services\DerivedState;
use App\Services\ValidationResult;
use App\ValueObjects\EventCalendarDay;
use App\ValueObjects\PetitionEventData;

use function __;
use function in_array;

/**
 * An event that can only be added while the statutory decision term is running, such as a
 * "verdaging" (art. 7:10 lid 3 Awb, art. 4.4 lid 2 Woo). A "commissiezitting" makes that term
 * longer, so its days count as statutory. The last day is the last statutory day, or the labelled
 * original last day when ending an unspecified adjournment replaced the statutory days after it.
 */
readonly class DateMustNotBeAfterStatutoryTermRule implements ValidationRuleInterface
{
    public function validate(PetitionEventData $event, DerivedState $state): ?ValidationResult
    {
        $state->buildCalendar();

        $lastStatutoryDay = $state->getCalendar()
            ->filter(static fn(EventCalendarDay $day): bool => $day->isOriginalDeadline
                || ($day->applicableTerm === TermType::DECISION_PERIOD->value
                    && in_array($day->decisionPeriodType, [DecisionPeriodType::STATUTORY, DecisionPeriodType::COMMITTEE_HEARING], true)))
            ->sortByDesc(static fn(EventCalendarDay $day): string => $day->date->toDateString())
            ->first();

        if (!$lastStatutoryDay instanceof EventCalendarDay || !$event->date->greaterThan($lastStatutoryDay->date)) {
            return null;
        }

        return new ValidationResult([
            'date' => __('term.validation.common.date_after_statutory_term', [
                'event' => $event->type->label(),
            ]),
        ]);
    }
}
