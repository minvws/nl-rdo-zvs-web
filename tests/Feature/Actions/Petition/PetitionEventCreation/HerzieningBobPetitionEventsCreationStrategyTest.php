<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\Petition\PetitionEventCreation;

use App\Actions\Petition\PetitionEventCreation\HerzieningBobPetitionEventsCreationStrategy;
use App\Enums\Authorization\Permission;
use App\Enums\PetitionEventType;
use App\Enums\PetitionVariant;
use App\Enums\RevisedDecisionReason;
use App\Models\Department;
use App\Models\Petition;
use App\Models\PetitionEvent;
use App\Models\PetitionStatus;
use App\Models\PetitionType;
use App\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\FeatureTestCase;

use function app;
use function now;

final class HerzieningBobPetitionEventsCreationStrategyTest extends FeatureTestCase
{
    #[Test]
    public function testCreatesTheRevisedDecisionWithTheDecisionPeriodInDays(): void
    {
        $department = Department::factory()->create();
        $petitionType = PetitionType::factory()->recycle($department)->create(['type' => PetitionVariant::HERZIENING_BOB]);
        PetitionStatus::factory()->recycle($department)->for($petitionType)->create();
        $petition = Petition::factory()->recycle($department)->for($petitionType)->create();

        $user = User::factory()
            ->withPermissionsAndDepartment($department, Permission::PETITION_WRITE)
            ->fullyVerified()
            ->create();

        $dateOfEntry = now()->subDays(10)->toDateString();

        app(HerzieningBobPetitionEventsCreationStrategy::class)->create($petition, [
            'date_of_entry' => $dateOfEntry,
            'decision_period_weeks' => '8',
            'revised_decision_reason' => RevisedDecisionReason::COURT_RULING->value,
        ], $user);

        $events = $petition->petitionEvents()->get();
        $this->assertCount(1, $events);

        $event = $events->first();
        $this->assertInstanceOf(PetitionEvent::class, $event);
        $this->assertSame(PetitionEventType::RECEIPT_OF_REVISED_DECISION, $event->type);
        $this->assertSame($dateOfEntry, $event->date->toDateString());
        $this->assertSame(56, $event->duration);
        $this->assertSame(RevisedDecisionReason::COURT_RULING->value, $event->reasoning);
    }
}
