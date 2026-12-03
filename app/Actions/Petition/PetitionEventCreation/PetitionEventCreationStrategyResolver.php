<?php

declare(strict_types=1);

namespace App\Actions\Petition\PetitionEventCreation;

use App\Actions\Petition\Contracts\PetitionEventsCreationStrategyInterface;
use App\Enums\PetitionVariant;

readonly class PetitionEventCreationStrategyResolver
{
    public function __construct(
        private BeroepPetitionEventsCreationStrategy $beroepStrategy,
        private ObjectionPetitionEventsCreationStrategy $bezwaarStrategy,
        private WooVerzoekPetitionEventsCreationStrategy $wooVerzoekStrategy,
        private KlachtPetitionEventsCreationStrategy $klachtStrategy,
        private VerzetPetitionEventsCreationStrategy $verzetStrategy,
        private CivieleProcedurePetitionEventsCreationStrategy $civieleProcedureStrategy,
        private HerzieningBobPetitionEventsCreationStrategy $herzieningBobStrategy,
    ) {
    }

    public function resolve(PetitionVariant $type): PetitionEventsCreationStrategyInterface
    {
        return match ($type) {
            PetitionVariant::BEROEP => $this->beroepStrategy,
            PetitionVariant::BEZWAAR => $this->bezwaarStrategy,
            PetitionVariant::WOO_VERZOEK => $this->wooVerzoekStrategy,
            PetitionVariant::KLACHT => $this->klachtStrategy,
            PetitionVariant::VERZET => $this->verzetStrategy,
            PetitionVariant::CIVIELE_PROCEDURE => $this->civieleProcedureStrategy,
            PetitionVariant::HERZIENING_BOB => $this->herzieningBobStrategy,
        };
    }
}
