<?php

declare(strict_types=1);

namespace App\Validation\Rules;

use App\Enums\TermType;
use App\Facades\LegalTermDeadlineCalculator;
use App\Services\DerivedState;
use App\Services\ValidationResult;
use App\ValueObjects\CalendarDate;
use App\ValueObjects\PetitionEventData;

use function __;

/**
 * The agreed date of an "afspraak" can only postpone the decision (art. 4:15 lid 2 onder a, 7:10 lid
 * 4 and 9:11 lid 3 Awb), so it must come after the current last day of the decision period. The
 * Algemene termijnenwet does not move a date the parties agreed on, so it must be a working day.
 */
readonly class AgreedDateMustExtendDecisionPeriodRule implements ValidationRuleInterface
{
    public function validate(PetitionEventData $event, DerivedState $state): ?ValidationResult
    {
        $agreedDate = $event->date->addDays($event->duration ?? 0);
        $lastDay = $state->buildCalendar()->deadlineDateForTerm(TermType::DECISION_PERIOD);

        if ($lastDay instanceof CalendarDate && !$agreedDate->greaterThan($lastDay)) {
            return new ValidationResult([
                'term_deadline' => __('term.validation.common.agreed_date_not_after_decision_period', [
                    'deadline' => $lastDay->format('d-m-Y'),
                ]),
            ]);
        }

        if (LegalTermDeadlineCalculator::isWeekendOrHoliday($agreedDate)) {
            return new ValidationResult([
                'term_deadline' => __('term.validation.common.agreed_date_not_a_working_day'),
            ]);
        }

        return null;
    }
}
