<?php

declare(strict_types=1);

namespace Tests\Feature\Models;

use App\Enums\CustomDateLabel;
use App\Enums\PetitionEventType;
use App\Enums\PetitionVariant;
use App\Models\Decision;
use App\Models\Department;
use App\Models\Petition;
use App\Models\PetitionEvent;
use App\Models\PetitionStatusHistory;
use App\Models\PetitionTerm;
use App\Models\PetitionType;
use App\Models\PolicyDepartment;
use App\ValueObjects\CalendarDate;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\FeatureTestCase;
use Tests\Helpers\ConfigHelper;

use function now;

class PetitionTest extends FeatureTestCase
{
    #[Test]
    public function testPetitionStatusHistoriesRelationship(): void
    {
        $petition = Petition::factory()->create();

        $history = $petition->petitionStatusHistories()->create([
            'petition_status_id' => $petition->petition_status_id,
            'date' => now()->format('Y-m-d'),
        ]);

        $this->assertInstanceOf(PetitionStatusHistory::class, $history);
        $this->assertEquals($petition->id, $history->petition_id);
        $this->assertEquals(1, $petition->petitionStatusHistories->count());
    }

    #[Test]
    public function testPolicyDepartments(): void
    {
        $policyDepartment = PolicyDepartment::factory()->create();
        $petition = Petition::factory()
            ->hasAttached($policyDepartment)
            ->create();

        $this->assertEquals($policyDepartment->id, $petition->policyDepartments->first()->id);
    }

    #[Test]
    public function testRelatedPetitions(): void
    {
        $petition = Petition::factory()->create();
        $childPetition = Petition::factory()->create();
        $parentPetition = Petition::factory()->create();

        $petition->relatedPetitions()->attach($childPetition);
        $petition->relatedPetitions()->attach($parentPetition);

        $this->assertCount(2, $petition->relatedPetitions);

        $this->assertTrue($petition->relatedPetitions->contains($childPetition->id));
        $this->assertTrue($petition->relatedPetitions->contains($parentPetition->id));
    }

    public function testDaysPendingWhenDateOfCloseIsNull(): void
    {
        ConfigHelper::set('app.features.term_engine_v2', false);

        $petition = Petition::factory()
            ->create([
                'date_of_entry' => CalendarDate::today()->subDays(10)->format('Y-m-d'),
            ]);
        $this->assertEquals(10, $petition->daysPending);
    }

    public function testDaysPendingWhenDateOfCloseIsFilled(): void
    {
        ConfigHelper::set('app.features.term_engine_v2', false);

        $petition = Petition::factory()
            ->create([
                'date_of_entry' => CalendarDate::today()->subDays(15)->format('Y-m-d'),
            ]);

        $customDates = [
            'date' => $petition->date_of_entry->addDays(10)->format('Y-m-d'),
            'date_label' => CustomDateLabel::DATE_RULING->value,
        ];
        $petition->customDates()->create($customDates);
        $this->assertEquals(10, $petition->daysPending);
    }

    public function testDaysPendingForTermEngineV2WithoutFinalResult(): void
    {
        $petition = Petition::factory()
            ->create([
                'date_of_entry' => CalendarDate::today()->subDays(15)->format('Y-m-d'),
            ]);
        PetitionEvent::factory()
            ->for($petition)
            ->withType(PetitionEventType::RECEIPT_OF_OBJECTION)
            ->create(['date' => $petition->date_of_entry]);

        $this->assertEquals(15, $petition->daysPending);
    }

    public function testDaysPendingForTermEngineV2WithFinalResult(): void
    {
        $petition = Petition::factory()
            ->create([
                'date_of_entry' => CalendarDate::today()->subDays(15)->format('Y-m-d'),
            ]);
        PetitionEvent::factory()
            ->for($petition)
            ->withType(PetitionEventType::FINAL_RESULT)
            ->create(['date' => $petition->date_of_entry->addDays(10)]);

        $this->assertEquals(10, $petition->daysPending);
    }

    public function testLegalTermDaysIsNullWithoutADecisionDeadline(): void
    {
        $petition = Petition::factory()->create(['deadline_decision_period' => null]);

        $this->assertNull($petition->legalTermDays());
    }

    public function testLegalTermDaysCountsUpToTodayWithoutAFinalResult(): void
    {
        $petition = Petition::factory()
            ->create(['deadline_decision_period' => CalendarDate::today()->subDays(10)]);
        PetitionEvent::factory()
            ->for($petition)
            ->withType(PetitionEventType::RECEIPT_OF_OBJECTION)
            ->create();

        $this->assertEquals(10, $petition->legalTermDays()?->days);
    }

    public function testLegalTermDaysCountsUpToTheDateOfTheFinalResult(): void
    {
        $petition = Petition::factory()
            ->create(['deadline_decision_period' => CalendarDate::today()->subDays(10)]);
        PetitionEvent::factory()
            ->for($petition)
            ->withType(PetitionEventType::FINAL_RESULT)
            ->create(['date' => CalendarDate::today()->subDays(7)]);

        $this->assertEquals(3, $petition->legalTermDays()?->days);
    }

    public function testLegalTermDaysIsNullForAFinalResultWithinTheTerm(): void
    {
        $petition = Petition::factory()
            ->create(['deadline_decision_period' => CalendarDate::today()->subDays(10)]);
        PetitionEvent::factory()
            ->for($petition)
            ->withType(PetitionEventType::FINAL_RESULT)
            ->create(['date' => CalendarDate::today()->subDays(10)]);

        $this->assertNull($petition->legalTermDays());
    }

    #[Test]
    public function testCreateModelAndSyncDecisionRelation(): void
    {
        $decision = Decision::factory()->create();
        $petition = Petition::factory()->create();

        $petition->decisions()->sync([$decision->id->toString()]);

        $this->assertDatabaseHas('decision_petition', [
            'decision_id' => $decision->id,
            'petition_id' => $petition->id,
        ]);
    }

    #[Test]
    public function testFindDecisionsForPetition(): void
    {
        $department = Department::factory()->create();
        $decisions = Decision::factory()->count(2)->recycle($department)->create();
        $unrelatedDecisions = Decision::factory()->count(2)->recycle($department)->create();
        $petition = Petition::factory()->recycle($department)->create();

        $petition->decisions()->sync(
            $decisions->map->id->map->toString()->toArray(),
        );

        $retrievedDecisions = $petition->decisions;

        $this->assertCount(2, $retrievedDecisions);
        $this->assertNotContains($unrelatedDecisions, $retrievedDecisions);
        $this->assertInstanceOf(Collection::class, $retrievedDecisions);
    }

    public function testTermsV2(): void
    {
        // config is gebruikt in Model, dat moet uiteindelijk weg
        ConfigHelper::set('app.features.term_engine_v2', false);
        $petition = Petition::factory()->create();
        $this->assertFalse($petition->isTermEngineConverted());

        PetitionTerm::factory()->recycle($petition)->create();

        $this->assertFalse($petition->isTermEngineConverted());

        PetitionEvent::factory()->recycle($petition)->create();

        $this->assertTrue($petition->isTermEngineConverted());
    }

    public function testTermsV2OnlyAppliesToNewPetitionsThatAreNoAppeal(): void
    {
        ConfigHelper::set('app.features.term_engine_v2', true);

        foreach ([PetitionVariant::BEZWAAR, PetitionVariant::KLACHT, PetitionVariant::WOO_VERZOEK] as $variant) {
            $petitionType = PetitionType::factory()->create(['type' => $variant]);
            $newPetition = Petition::factory()->for($petitionType)->create();
            $this->assertTrue($newPetition->isTermEngineConverted(), $variant->value);

            $existingPetition = Petition::query()->findOrFail($newPetition->id);
            $this->assertFalse($existingPetition->isTermEngineConverted(), $variant->value);
        }

        $appealType = PetitionType::factory()->create(['type' => PetitionVariant::BEROEP]);
        $newAppeal = Petition::factory()->for($appealType)->create();
        $this->assertFalse($newAppeal->isTermEngineConverted());

        $verzetType = PetitionType::factory()->create(['type' => PetitionVariant::VERZET]);
        $verzet = Petition::factory()->for($verzetType)->create();
        $this->assertTrue(Petition::query()->findOrFail($verzet->id)->isTermEngineConverted());

        $civieleProcedureType = PetitionType::factory()->create(['type' => PetitionVariant::CIVIELE_PROCEDURE]);
        $civieleProcedure = Petition::factory()->for($civieleProcedureType)->create();
        $this->assertTrue(Petition::query()->findOrFail($civieleProcedure->id)->isTermEngineConverted());
    }

    #[Test]
    public function testEffectiveDeadlineAtFallsBackToTheCalculatedDeadline(): void
    {
        $petition = Petition::factory()->create([
            'deadline_at' => CalendarDate::create('01-03-2026'),
            'deadline_override_at' => null,
            'deadline_override_reason' => null,
        ]);

        $this->assertFalse($petition->hasDeadlineOverride());
        $this->assertSame('01-03-2026', $petition->effective_deadline_at->format('d-m-Y'));
    }

    #[Test]
    public function testEffectiveDeadlineAtUsesTheOverrideWhenItIsSet(): void
    {
        $petition = Petition::factory()->create([
            'deadline_at' => CalendarDate::create('01-03-2026'),
            'deadline_override_at' => CalendarDate::create('15-04-2026'),
            'deadline_override_reason' => 'Afspraak met verzoeker',
        ]);

        $this->assertTrue($petition->hasDeadlineOverride());
        $this->assertSame('15-04-2026', $petition->effective_deadline_at->format('d-m-Y'));
    }

    #[Test]
    public function testEffectiveDeadlineAtIsNullWhenNeitherDateIsSet(): void
    {
        $petition = Petition::factory()->create([
            'deadline_at' => null,
            'deadline_override_at' => null,
        ]);

        $this->assertNull($petition->effective_deadline_at);
    }
}
