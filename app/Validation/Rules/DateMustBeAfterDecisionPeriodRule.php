<?php

declare(strict_types=1);

namespace App\Validation\Rules;

use App\Enums\PetitionEventType;
use App\Enums\TermType;
use App\Services\DerivedState;
use App\Services\ValidationResult;
use App\ValueObjects\CalendarDate;
use App\ValueObjects\PetitionEventData;

use function __;

/**
 * The event can only take place once the decision period has run out. Only petitions that start with a
 * revised decision are restricted, the other variants may register the event within the decision period.
 */
class DateMustBeAfterDecisionPeriodRule implements ValidationRuleInterface
{
    public function validate(PetitionEventData $event, DerivedState $state): ?ValidationResult
    {
        $isRevisedDecision = $state->getEvents()->contains(
            static fn(PetitionEventData $petitionEventData): bool => $petitionEventData->type === PetitionEventType::RECEIPT_OF_REVISED_DECISION,
        );

        if (!$isRevisedDecision) {
            return null;
        }

        $state->buildCalendar();
        $deadline = $state->deadlineDateForTerm(TermType::DECISION_PERIOD);

        if ($deadline instanceof CalendarDate && !$event->date->greaterThan($deadline)) {
            return new ValidationResult([
                'date' => __('term.validation.common.date_must_be_after_decision_period', [
                    'event' => $event->type->label(),
                    'deadline' => $deadline->format('d-m-Y'),
                ]),
            ]);
        }

        return null;
    }
}
