<?php

declare(strict_types=1);

namespace App\Actions\Petition\TermCreation;

use App\Actions\Petition\Contracts\TermCreationStrategyInterface;
use App\Enums\PetitionVariant;
use LogicException;

use function sprintf;

readonly class TermCreationStrategyResolver
{
    public function __construct(
        private BeroepTermCreationStrategy $beroepStrategy,
        private BezwaarTermCreationStrategy $bezwaarStrategy,
        private WooVerzoekTermCreationStrategy $wooVerzoekStrategy,
        private KlachtTermCreationStrategy $klachtStrategy,
    ) {
    }

    public function resolve(PetitionVariant $type): TermCreationStrategyInterface
    {
        return match ($type) {
            PetitionVariant::BEROEP => $this->beroepStrategy,
            PetitionVariant::BEZWAAR => $this->bezwaarStrategy,
            PetitionVariant::WOO_VERZOEK => $this->wooVerzoekStrategy,
            PetitionVariant::KLACHT => $this->klachtStrategy,
            PetitionVariant::VERZET,
            PetitionVariant::CIVIELE_PROCEDURE,
            PetitionVariant::HERZIENING_BOB => throw new LogicException(
                sprintf('%s runs on the term engine V2 and has no V1 terms.', $type->value),
            ),
        };
    }
}
