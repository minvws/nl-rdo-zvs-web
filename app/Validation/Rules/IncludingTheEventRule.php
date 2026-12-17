<?php

declare(strict_types=1);

namespace App\Validation\Rules;

use App\Services\DerivedState;
use App\Services\ValidationResult;
use App\ValueObjects\PetitionEventData;

/**
 * Runs its rules on the calendar that the event itself makes, for an event that changes the term it
 * must fall in. Returns the first failure.
 *
 * The term the event makes must not depend on what the request sent, or an event could stretch its own
 * limit: give the statutory number of days the event makes and the calendar is built with those.
 */
readonly class IncludingTheEventRule implements ValidationRuleInterface
{
    /**
     * @param list<ValidationRuleInterface> $rules
     */
    public function __construct(
        private array $rules,
        private ?int $statutoryDuration = null,
    ) {
    }

    public function validate(PetitionEventData $event, DerivedState $state): ?ValidationResult
    {
        $stateWithTheEvent = $state->withEvent(
            $this->statutoryDuration === null ? $event : $event->withDuration($this->statutoryDuration),
        );

        foreach ($this->rules as $rule) {
            $result = $rule->validate($event, $stateWithTheEvent);

            if ($result !== null) {
                return $result;
            }
        }

        return null;
    }
}
