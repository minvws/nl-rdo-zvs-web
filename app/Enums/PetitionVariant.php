<?php

declare(strict_types=1);

namespace App\Enums;

use App\Config\Config;

use function array_filter;
use function array_values;

enum PetitionVariant: string
{
    case BEROEP = 'beroep';
    case BEZWAAR = 'bezwaar';
    case WOO_VERZOEK = 'woo_verzoek';
    case KLACHT = 'klacht';
    case VERZET = 'verzet';
    case CIVIELE_PROCEDURE = 'civiele_procedure';
    case HERZIENING_BOB = 'herziening_bob';

    /**
     * Whether this variant can be used for new petition types, see the app.features.petition_variants config.
     * Existing petition types of a disabled variant keep working.
     */
    public function isEnabled(): bool
    {
        return Config::boolean('app.features.petition_variants.' . $this->value);
    }

    /**
     * @return list<self>
     */
    public static function enabled(): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn (self $variant): bool => $variant->isEnabled(),
        ));
    }
}
