<?php

declare(strict_types=1);

namespace Tests\Feature\View\Components;

use App\Enums\PetitionEventType;
use App\Enums\PetitionVariant;
use App\Enums\ResultType;
use App\Enums\TermType;
use App\Models\Petition;
use App\Models\PetitionEvent;
use App\Models\PetitionTerm;
use App\Models\PetitionType;
use App\ValueObjects\CalendarDate;
use App\View\Components\Petition\ClosingDate;
use Illuminate\Testing\TestComponent;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\FeatureTestCase;

class ClosingDateTest extends FeatureTestCase
{
    #[DataProvider('outcomes')]
    public function testShowsTheDateOfTheOutcome(PetitionVariant $variant, ResultType $resultType): void
    {
        $petition = $this->petitionOfType($variant);
        PetitionEvent::factory()
            ->for($petition)
            ->withType(PetitionEventType::FINAL_RESULT)
            ->create([
                'date' => CalendarDate::create('2026-03-12'),
                'result_type' => $resultType,
            ]);

        $this->renderComponent($petition)
            ->assertSee('Datum afhandeling: 12-03-2026');
    }

    /**
     * @return array<string, array{PetitionVariant, ResultType}>
     */
    public static function outcomes(): array
    {
        return [
            'bezwaar decided' => [PetitionVariant::BEZWAAR, ResultType::FINAL_DECISION],
            'bezwaar withdrawn' => [PetitionVariant::BEZWAAR, ResultType::WITHDRAWN],
            'bezwaar forwarded' => [PetitionVariant::BEZWAAR, ResultType::FORWARDED],
            'herziening bob' => [PetitionVariant::HERZIENING_BOB, ResultType::REVISED_OBJECTION_DECISION],
            'klacht' => [PetitionVariant::KLACHT, ResultType::OTHER],
            'verzet' => [PetitionVariant::VERZET, ResultType::FINAL_DECISION],
            'civiele procedure' => [PetitionVariant::CIVIELE_PROCEDURE, ResultType::FINAL_DECISION],
            'woo-verzoek' => [PetitionVariant::WOO_VERZOEK, ResultType::RECONSIDERED],
        ];
    }

    public function testSaysTheDecisionIsNotTakenWhenThereIsNoOutcomeYet(): void
    {
        $petition = $this->petitionOfType(PetitionVariant::BEZWAAR);
        PetitionEvent::factory()->for($petition)->withType(PetitionEventType::PRIMARY_DECISION)->create();

        $this->renderComponent($petition)
            ->assertSee('Datum afhandeling: nog in behandeling');
    }

    public function testRendersNothingWithoutTheTermEngine(): void
    {
        $petition = $this->petitionOfType(PetitionVariant::BEZWAAR);
        PetitionTerm::factory()->recycle($petition)->create(['type' => TermType::FIRST->value]);

        $this->assertNull(new ClosingDate($petition->refresh())->render());
    }

    private function petitionOfType(PetitionVariant $variant): Petition
    {
        $petitionType = PetitionType::factory()->create(['type' => $variant]);

        return Petition::factory()->for($petitionType)->create();
    }

    private function renderComponent(Petition $petition): TestComponent
    {
        return $this->component(ClosingDate::class, ['petition' => $petition->refresh()]);
    }
}
