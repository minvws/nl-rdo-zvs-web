<?php

declare(strict_types=1);

namespace Tests\Unit\Enums;

use App\Enums\PetitionVariant;
use PHPUnit\Framework\Attributes\Test;
use Tests\Helpers\ConfigHelper;
use Tests\TestCase;

class PetitionVariantTest extends TestCase
{
    #[Test]
    public function testDefaultEnabledVariants(): void
    {
        ConfigHelper::set('app.features.petition_variants.verzet', false);
        ConfigHelper::set('app.features.petition_variants.civiele_procedure', false);
        ConfigHelper::set('app.features.petition_variants.herziening_bob', true);

        $this->assertFalse(PetitionVariant::VERZET->isEnabled());
        $this->assertFalse(PetitionVariant::CIVIELE_PROCEDURE->isEnabled());
        $this->assertTrue(PetitionVariant::HERZIENING_BOB->isEnabled());
        $this->assertTrue(PetitionVariant::BEZWAAR->isEnabled());

        $this->assertNotContains(PetitionVariant::VERZET, PetitionVariant::enabled());
        $this->assertNotContains(PetitionVariant::CIVIELE_PROCEDURE, PetitionVariant::enabled());
        $this->assertContains(PetitionVariant::HERZIENING_BOB, PetitionVariant::enabled());
    }

    #[Test]
    public function testVariantsCanBeToggledByConfig(): void
    {
        ConfigHelper::set('app.features.petition_variants.verzet', true);
        ConfigHelper::set('app.features.petition_variants.herziening_bob', false);

        $this->assertTrue(PetitionVariant::VERZET->isEnabled());
        $this->assertFalse(PetitionVariant::HERZIENING_BOB->isEnabled());
        $this->assertContains(PetitionVariant::VERZET, PetitionVariant::enabled());
        $this->assertNotContains(PetitionVariant::HERZIENING_BOB, PetitionVariant::enabled());
    }

    #[Test]
    public function testVariantsWithoutFeatureFlagAreAlwaysEnabled(): void
    {
        foreach ([PetitionVariant::BEROEP, PetitionVariant::BEZWAAR, PetitionVariant::WOO_VERZOEK, PetitionVariant::KLACHT] as $variant) {
            $this->assertTrue($variant->isEnabled());
        }
    }
}
