<?php

declare(strict_types=1);

namespace App\Actions\Petition\PetitionEventCreation;

use App\Actions\Petition\Contracts\PetitionEventsCreationStrategyInterface;
use App\Actions\PetitionEvent\PetitionEventsPersistenceAction;
use App\Enums\PetitionEventType;
use App\Enums\RevisedDecisionReason;
use App\Models\Petition;
use App\Models\User;
use App\ValueObjects\CalendarDate;
use Carbon\CarbonImmutable;
use Throwable;
use Webmozart\Assert\Assert;

readonly class HerzieningBobPetitionEventsCreationStrategy implements PetitionEventsCreationStrategyInterface
{
    public function __construct(
        private PetitionEventsPersistenceAction $petitionEventsPersistenceAction,
    ) {
    }

    /**
     * The decision period is entered in weeks and counts from the day after the date of receipt.
     * The reason is stored as the reasoning of the event.
     *
     * @param array<string, mixed> $attributes
     *
     * @throws Throwable
     */
    public function create(Petition $petition, array $attributes, User $user): void
    {
        $dateOfEntry = $attributes['date_of_entry'];
        Assert::string($dateOfEntry);
        $dateOfEntry = CalendarDate::createFromFormat('Y-m-d', $dateOfEntry);

        $weeks = $attributes['decision_period_weeks'];
        Assert::integerish($weeks);

        $reason = $attributes['revised_decision_reason'];
        Assert::string($reason);

        $this->petitionEventsPersistenceAction->execute($petition, [
            [
                'date' => $dateOfEntry->toDateString(),
                'type' => PetitionEventType::RECEIPT_OF_REVISED_DECISION->value,
                'duration' => (int) $weeks * 7,
                'reasoning' => RevisedDecisionReason::from($reason)->value,
                'created_at' => CarbonImmutable::now(),
            ],
        ], $user);
    }
}
