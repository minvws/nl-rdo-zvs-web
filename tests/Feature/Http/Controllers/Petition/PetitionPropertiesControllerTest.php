<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Controllers\Petition;

use App\Actions\PetitionEvent\UpdatePetitionTotalsFromEventsAction;
use App\Enums\Authorization\Permission;
use App\Enums\OptionalFormFieldSetting;
use App\Enums\PetitionEventType;
use App\Enums\PetitionVariant;
use App\Enums\ResultType;
use App\Enums\RouteName;
use App\Facades\DisplayDate;
use App\Models\Department;
use App\Models\Petition;
use App\Models\PetitionEvent;
use App\Models\PetitionType;
use App\Models\User;
use App\ValueObjects\CalendarDate;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\FeatureTestCase;
use Tests\Helpers\ConfigHelper;

use function __;
use function app;
use function sprintf;

class PetitionPropertiesControllerTest extends FeatureTestCase
{
    public function testEdit(): void
    {
        $department = Department::factory()
            ->create();
        $petition = Petition::factory()->recycle($department)
            ->create();

        $authUser = User::factory()
            ->withPermissionsAndDepartment($department, Permission::PETITION_WRITE)
            ->fullyVerified()
            ->create();
        $this->beUser($authUser, true, $department)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_EDIT, [
                'department' => $department,
                'petition' => $petition,
            ])
            ->assertOk()
            ->assertViewIs('form');
    }

    public function testEditMustHaveValidUuidInRoute(): void
    {
        $department = Department::factory()
            ->create();
        $authUser = User::factory()->withPermissionsAndDepartment($department, Permission::PETITION_WRITE)->fullyVerified()->create();
        $this->beUser($authUser, true, $department)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_EDIT, [
                'department' => $department,
                'petition' => $this->faker()->word(),
            ])
            ->assertStatus(404);
    }

    public function testEditNotFound(): void
    {
        $authUser = User::factory()->withPermissionsAndDepartment(null, Permission::PETITION_WRITE)->fullyVerified()->create();
        $this->beUser($authUser, true, null)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_EDIT, [
                'department' => $this->faker->slug(),
                'petition' => $this->faker->uuid(),
            ])
            ->assertNotFound();
    }

    public function testShow(): void
    {
        $department = Department::factory()
            ->create();
        $petition = Petition::factory()
            ->recycle($department)
            ->create();

        $authUser = User::factory()->withPermissionsAndDepartment(
            $petition->department,
            Permission::PETITION_READ,
        )->fullyVerified()->create();
        $this->beUser($authUser, true, $petition->department)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_SHOW, [
                'department' => $department,
                'petition' => $petition,
            ])
            ->assertOk()
            ->assertViewIs('petition.properties.show');
    }

    public function testShowForNonExisting(): void
    {
        $department = Department::factory()
            ->create();
        $authUser = User::factory()->withPermissions(Permission::PETITION_READ)->fullyVerified()->create();
        $this->beUser($authUser)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_SHOW, [
                'department' => $department,
                'petition' => $this->faker->uuid(),
            ])
            ->assertNotFound();
    }

    public function testUpdate(): void
    {
        $department = Department::factory()
            ->create();
        $petition = Petition::factory()
            ->recycle($department)
            ->create();

        $name = $this->faker->name();
        $dateOfEntry = $this->faker->calendarDate();
        $dateAppealedDecision = $this->faker->calendarDate();
        $description = $this->faker->optional()->text();

        ConfigHelper::set(sprintf('petition_variant.%s.optional_form_fields', $petition->petitionType->type->value), [
            'name' => OptionalFormFieldSetting::REQUIRED,
            'description' => OptionalFormFieldSetting::OPTIONAL,
            'date_appealed_decision' => OptionalFormFieldSetting::OPTIONAL,
            'decision_period_weeks' => OptionalFormFieldSetting::EXCLUDED,
            'revised_decision_reason' => OptionalFormFieldSetting::EXCLUDED,
            'petition_category_id' => OptionalFormFieldSetting::EXCLUDED,
        ]);

        $authUser = User::factory()->withPermissionsAndDepartment($department, Permission::PETITION_WRITE)->fullyVerified()->create();
        $this->beUser($authUser, true, $department)
            ->postByRoute(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_UPDATE, [
                'department' => $department,
                'petition' => $petition,
            ], [
                'name' => $name,
                'date_of_entry' => $dateOfEntry->format('Y-m-d'),
                'description' => $description,
                'date_appealed_decision' => $dateAppealedDecision->format('Y-m-d'),
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertDatabaseHas(Petition::class, [
            'name' => $name,
            'date_of_entry' => $dateOfEntry->format('Y-m-d'),
            'date_appealed_decision' => $dateAppealedDecision->format('Y-m-d'),
            'description' => $description,
        ]);
    }

    public function testUpdateWithDisabledFields(): void
    {
        $department = Department::factory()
            ->create();
        $petition = Petition::factory()
            ->recycle($department)
            ->create();

        $dateOfEntry = $this->faker->calendarDate();

        ConfigHelper::set(sprintf('petition_variant.%s.optional_form_fields', $petition->petitionType->type->value), [
            'name' => OptionalFormFieldSetting::EXCLUDED,
            'description' => OptionalFormFieldSetting::EXCLUDED,
            'date_appealed_decision' => OptionalFormFieldSetting::EXCLUDED,
            'decision_period_weeks' => OptionalFormFieldSetting::EXCLUDED,
            'revised_decision_reason' => OptionalFormFieldSetting::EXCLUDED,
            'petition_category_id' => OptionalFormFieldSetting::REQUIRED,
        ]);

        $authUser = User::factory()->withPermissionsAndDepartment($department, Permission::PETITION_WRITE)->fullyVerified()->create();
        $this->beUser($authUser, true, $department)
            ->postByRoute(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_UPDATE, [
                'department' => $department,
                'petition' => $petition,
            ], [
                'date_of_entry' => $dateOfEntry->format('Y-m-d'),
                'petition_category_id' => $petition->petition_category_id->toString(),
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertDatabaseHas(Petition::class, [
            'name' => $petition->petitionCategory->name,
            'date_of_entry' => $dateOfEntry->format('Y-m-d'),
            'description' => $petition->description,
        ]);
    }

    public function testUpdateWithErrorsAndHxTarget(): void
    {
        $department = Department::factory()
            ->create();
        $petition = Petition::factory()
            ->recycle($department)
            ->create();
        $hxTarget = $this->faker->slug(1);

        $authUser = User::factory()->withPermissionsAndDepartment($department, Permission::PETITION_WRITE)->fullyVerified()->create();
        $this->beUser($authUser, true, $department)
            ->postByRoute(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_UPDATE, [
                'department' => $department,
                'petition' => $petition,
            ], [
                'hx-target' => $hxTarget,
            ])
            ->assertSessionHasErrors('date_of_entry')
            ->assertRedirectToRoute(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_EDIT, [
                'department' => $department,
                'petition' => $petition,
                'hx-target' => $hxTarget,
            ]);
    }

    public function testUpdateWithHtmx(): void
    {
        $department = Department::factory()
            ->create();
        $petition = Petition::factory()
            ->recycle($department)
            ->create();
        $name = $this->faker->word();

        ConfigHelper::set(sprintf('petition_variant.%s.optional_form_fields', $petition->petitionType->type->value), [
            'name' => OptionalFormFieldSetting::REQUIRED,
            'description' => OptionalFormFieldSetting::OPTIONAL,
            'date_appealed_decision' => OptionalFormFieldSetting::OPTIONAL,
            'decision_period_weeks' => OptionalFormFieldSetting::EXCLUDED,
            'revised_decision_reason' => OptionalFormFieldSetting::EXCLUDED,
            'petition_category_id' => OptionalFormFieldSetting::EXCLUDED,
        ]);

        $authUser = User::factory()
            ->withPermissionsAndDepartment($department, Permission::PETITION_WRITE, Permission::PETITION_READ)
            ->fullyVerified()
            ->create();
        $this->beUser($authUser, true, $department)
            ->postByRouteAsHtmx(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_UPDATE, [
                'department' => $department,
                'petition' => $petition,
            ], [
                'name' => $name,
                'date_of_entry' => $petition->date_of_entry->format('Y-m-d'),
                'description' => $petition->description,
            ])
            ->assertViewIs('petition.properties.show');

        $petition->refresh();
        $this->assertEquals($name, $petition->name);
    }

    public function testUpdateWithHtmxForNonExisting(): void
    {
        $department = Department::factory()
            ->create();
        $authUser = User::factory()->withPermissions(Permission::PETITION_WRITE)->fullyVerified()->create();
        $this->beUser($authUser)
            ->postByRouteAsHtmx(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_UPDATE, [
                'department' => $department,
                'petition' => $this->faker->uuid(),
            ], [
                'name' => $this->faker->name(),
                'date_of_entry' => $this->faker->calendarDate()->format('Y-m-d'),
                'description' => $this->faker->sentence(),
            ])
            ->assertNotFound();
    }

    public function testUpdateStoresTheDeadlineOverride(): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create();

        $this->configureOptionalFormFields($petition);

        $authUser = User::factory()->withPermissionsAndDepartment($department, Permission::PETITION_WRITE)->fullyVerified()->create();
        $this->beUser($authUser, true, $department)
            ->postByRoute(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_UPDATE, [
                'department' => $department,
                'petition' => $petition,
            ], [
                'name' => $this->faker->name(),
                'date_of_entry' => $petition->date_of_entry->format('Y-m-d'),
                'deadline_override_at' => '2026-06-30',
                'deadline_override_reason' => 'Afspraak met verzoeker',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $petition->refresh();

        $this->assertSame('2026-06-30', $petition->deadline_override_at->format('Y-m-d'));
        $this->assertSame('Afspraak met verzoeker', $petition->deadline_override_reason);
    }

    public function testUpdateClearsTheReasonWhenTheOverrideDateIsEmptied(): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create([
            'deadline_override_at' => '2026-06-30',
            'deadline_override_reason' => 'Afspraak met verzoeker',
        ]);

        $this->configureOptionalFormFields($petition);

        $authUser = User::factory()->withPermissionsAndDepartment($department, Permission::PETITION_WRITE)->fullyVerified()->create();
        $this->beUser($authUser, true, $department)
            ->postByRoute(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_UPDATE, [
                'department' => $department,
                'petition' => $petition,
            ], [
                'name' => $this->faker->name(),
                'date_of_entry' => $petition->date_of_entry->format('Y-m-d'),
                'deadline_override_at' => '',
                'deadline_override_reason' => 'Afspraak met verzoeker',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $petition->refresh();

        $this->assertNull($petition->deadline_override_at);
        $this->assertNull($petition->deadline_override_reason);
    }

    public function testUpdateRejectsAnOverrideDateWithoutAReason(): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create([
            'deadline_override_at' => null,
            'deadline_override_reason' => null,
        ]);

        $this->configureOptionalFormFields($petition);

        $authUser = User::factory()->withPermissionsAndDepartment($department, Permission::PETITION_WRITE)->fullyVerified()->create();
        $this->beUser($authUser, true, $department)
            ->postByRoute(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_UPDATE, [
                'department' => $department,
                'petition' => $petition,
            ], [
                'name' => $this->faker->name(),
                'date_of_entry' => $petition->date_of_entry->format('Y-m-d'),
                'deadline_override_at' => '2026-06-30',
                'deadline_override_reason' => '',
            ])
            ->assertSessionHasErrors('deadline_override_reason');

        $petition->refresh();

        $this->assertNull($petition->deadline_override_at);
    }

    public function testEditShowsTheDeadlineOverrideFieldsWhenDeadlinesAreEnabled(): void
    {
        ['department' => $department, 'petition' => $petition, 'user' => $user] = $this->createPetitionSetupOfType(
            PetitionVariant::BEZWAAR,
        );

        $this->beUser($user, true, $department)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_EDIT, [
                'department' => $department,
                'petition' => $petition,
            ])
            ->assertOk()
            ->assertSee('name="deadline_override_at"', false)
            ->assertSee('name="deadline_override_reason"', false);
    }

    public function testEditHidesTheDeadlineOverrideFieldsWhenDeadlinesAreDisabledForVerzet(): void
    {
        ['department' => $department, 'petition' => $petition, 'user' => $user] = $this->createPetitionSetupOfType(PetitionVariant::VERZET);

        $this->beUser($user, true, $department)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_EDIT, [
                'department' => $department,
                'petition' => $petition,
            ])
            ->assertOk()
            ->assertDontSee('name="deadline_override_at"', false)
            ->assertDontSee('name="deadline_override_reason"', false);
    }

    public function testUpdateIgnoresTheDeadlineOverrideWhenDeadlinesAreDisabledForVerzet(): void
    {
        ['department' => $department, 'petition' => $petition, 'user' => $user] = $this->createPetitionSetupOfType(PetitionVariant::VERZET);

        $this->configureOptionalFormFields($petition);

        $this->beUser($user, true, $department)
            ->postByRoute(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_UPDATE, [
                'department' => $department,
                'petition' => $petition,
            ], [
                'name' => $this->faker->name(),
                'date_of_entry' => $petition->date_of_entry->format('Y-m-d'),
                'deadline_override_at' => '2026-06-30',
                'deadline_override_reason' => 'Afspraak met verzoeker',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $petition->refresh();

        $this->assertNull($petition->deadline_override_at);
        $this->assertNull($petition->deadline_override_reason);
    }

    public function testEditHidesTheDeadlineOverrideFieldsWhenDeadlinesAreDisabledForCivieleProcedure(): void
    {
        ['department' => $department, 'petition' => $petition, 'user' => $user] = $this->createPetitionSetupOfType(
            PetitionVariant::CIVIELE_PROCEDURE,
        );

        $this->beUser($user, true, $department)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_EDIT, [
                'department' => $department,
                'petition' => $petition,
            ])
            ->assertOk()
            ->assertDontSee('name="deadline_override_at"', false)
            ->assertDontSee('name="deadline_override_reason"', false);
    }

    public function testUpdateIgnoresTheDeadlineOverrideWhenDeadlinesAreDisabledForCivieleProcedure(): void
    {
        ['department' => $department, 'petition' => $petition, 'user' => $user] = $this->createPetitionSetupOfType(
            PetitionVariant::CIVIELE_PROCEDURE,
        );

        $this->configureOptionalFormFields($petition);

        $this->beUser($user, true, $department)
            ->postByRoute(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_UPDATE, [
                'department' => $department,
                'petition' => $petition,
            ], [
                'name' => $this->faker->name(),
                'date_of_entry' => $petition->date_of_entry->format('Y-m-d'),
                'deadline_override_at' => '2026-06-30',
                'deadline_override_reason' => 'Afspraak met verzoeker',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $petition->refresh();

        $this->assertNull($petition->deadline_override_at);
        $this->assertNull($petition->deadline_override_reason);
    }

    /**
     * @return array{department: Department, petition: Petition, user: User}
     */
    private function createPetitionSetupOfType(PetitionVariant $variant): array
    {
        $department = Department::factory()->create();
        $petitionType = PetitionType::factory()->recycle($department)->create(['type' => $variant]);
        $petition = Petition::factory()->recycle($department)->for($petitionType)->create();
        $user = User::factory()->withPermissionsAndDepartment($department, Permission::PETITION_WRITE)->fullyVerified()->create();

        return ['department' => $department, 'petition' => $petition, 'user' => $user];
    }

    public function testShowRendersTheOverrideAlongsideTheCalculatedDeadline(): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create([
            'deadline_at' => '2026-03-01',
            'deadline_override_at' => '2026-06-30',
            'deadline_override_reason' => 'Afspraak met verzoeker',
        ]);

        $authUser = User::factory()->withPermissionsAndDepartment(
            $petition->department,
            Permission::PETITION_READ,
        )->fullyVerified()->create();

        $this->beUser($authUser, true, $petition->department)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_SHOW, [
                'department' => $department,
                'petition' => $petition,
            ])
            ->assertOk()
            ->assertSee('30-06-2026')
            ->assertSee('Afspraak met verzoeker')
            ->assertSee('01-03-2026');
    }

    public function testShowRendersOnlyTheCalculatedDeadlineWithoutAnOverride(): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create([
            'deadline_at' => '2026-03-01',
            'deadline_override_at' => null,
            'deadline_override_reason' => null,
        ]);

        $authUser = User::factory()->withPermissionsAndDepartment(
            $petition->department,
            Permission::PETITION_READ,
        )->fullyVerified()->create();

        $this->beUser($authUser, true, $petition->department)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_SHOW, [
                'department' => $department,
                'petition' => $petition,
            ])
            ->assertOk()
            ->assertSee('01-03-2026')
            ->assertDontSee(__('petition.deadline_calculated'));
    }

    private function configureOptionalFormFields(Petition $petition): void
    {
        ConfigHelper::set(sprintf('petition_variant.%s.optional_form_fields', $petition->petitionType->type->value), [
            'name' => OptionalFormFieldSetting::REQUIRED,
            'description' => OptionalFormFieldSetting::OPTIONAL,
            'date_appealed_decision' => OptionalFormFieldSetting::OPTIONAL,
            'decision_period_weeks' => OptionalFormFieldSetting::EXCLUDED,
            'revised_decision_reason' => OptionalFormFieldSetting::EXCLUDED,
            'petition_category_id' => OptionalFormFieldSetting::EXCLUDED,
        ]);
    }

    #[TestWith([ResultType::FINAL_DECISION])]
    #[TestWith([ResultType::FORWARDED])]
    public function testShowStopsCountingOnTheDateTheCaseWasHandled(ResultType $resultType): void
    {
        CarbonImmutable::setTestNow('2025-06-01');
        $petition = Petition::factory()->create([
            'date_of_entry' => '2025-01-01',
            'deadline_decision_period' => '2025-03-01',
        ]);
        PetitionEvent::factory()->for($petition)->create([
            'type' => PetitionEventType::FINAL_RESULT,
            'date' => '2025-03-11',
            'result_type' => $resultType,
        ]);

        $this->showProperties($petition)
            ->assertSeeInOrder(['<dt>' . __('term.days_in_progress') . '</dt>', '<dd>69</dd>'], false)
            ->assertSeeInOrder(['<dt>' . __('petition.days_outside_legal_term') . '</dt>', '<dd>10</dd>'], false);
    }

    public function testShowKeepsCountingUntilTodayWhileTheCaseWithEventsIsOpen(): void
    {
        CarbonImmutable::setTestNow('2025-06-01');
        $petition = Petition::factory()->create(['deadline_decision_period' => '2025-05-22']);
        PetitionEvent::factory()->for($petition)->create();

        $this->showProperties($petition)
            ->assertSeeInOrder(['<dt>' . __('petition.days_outside_legal_term') . '</dt>', '<dd>10</dd>'], false);
    }

    public function testShowOnlyTheDaysInProgressForACaseHandledWithinTheTerm(): void
    {
        CarbonImmutable::setTestNow('2025-06-01');
        $petition = Petition::factory()->create();
        PetitionEvent::factory()->for($petition)->create([
            'type' => PetitionEventType::RECEIPT_OF_OBJECTION,
            'date' => '2025-01-02',
            'duration' => 42,
        ]);
        PetitionEvent::factory()->for($petition)->create([
            'type' => PetitionEventType::FINAL_RESULT,
            'date' => '2025-01-20',
            'duration' => null,
            'result_type' => ResultType::FINAL_DECISION,
        ]);
        app(UpdatePetitionTotalsFromEventsAction::class)->execute($petition);

        $this->showProperties($petition->refresh())
            ->assertSeeInOrder(['<dt>' . __('term.days_in_progress') . '</dt>', '<dd>18</dd>'], false)
            ->assertDontSee(__('petition.days_within_legal_term'))
            ->assertDontSee(__('petition.days_outside_legal_term'));
    }

    public function testShowDisplaysTheDateOfTheReceiptEvent(): void
    {
        $petition = Petition::factory()->create(['date_of_entry' => '2025-01-01']);
        PetitionEvent::factory()->for($petition)->create([
            'type' => PetitionEventType::RECEIPT_OF_OBJECTION,
            'date' => '2025-02-03',
        ]);

        $this->showProperties($petition)
            ->assertSee(DisplayDate::date(CalendarDate::create('2025-02-03')))
            ->assertDontSee(DisplayDate::date(CalendarDate::create('2025-01-01')));
    }

    #[TestWith([PetitionEventType::RECEIPT_OF_OBJECTION])]
    #[TestWith([PetitionEventType::PRIMARY_DECISION])]
    public function testDateOfEntryCannotBeChangedWithTermEngineV2(PetitionEventType $eventType): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create(['date_of_entry' => '2025-01-01']);
        PetitionEvent::factory()->for($petition)->create([
            'type' => $eventType,
            'date' => '2025-01-01',
        ]);
        ConfigHelper::set(sprintf('petition_variant.%s.optional_form_fields', $petition->petitionType->type->value), [
            'name' => OptionalFormFieldSetting::OPTIONAL,
            'description' => OptionalFormFieldSetting::OPTIONAL,
            'date_appealed_decision' => OptionalFormFieldSetting::EXCLUDED,
            'decision_period_weeks' => OptionalFormFieldSetting::EXCLUDED,
            'revised_decision_reason' => OptionalFormFieldSetting::EXCLUDED,
            'petition_category_id' => OptionalFormFieldSetting::OPTIONAL,
        ]);
        $authUser = User::factory()
            ->withPermissionsAndDepartment($department, Permission::PETITION_READ, Permission::PETITION_WRITE)
            ->fullyVerified()
            ->create();
        $parameters = ['department' => $department, 'petition' => $petition];

        $this->beUser($authUser, true, $department)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_EDIT, $parameters)
            ->assertOk()
            ->assertDontSee('name="date_of_entry"', false);

        $this->beUser($authUser, true, $department)
            ->postByRoute(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_UPDATE, $parameters, [
                'name' => 'name',
                'petition_category_id' => $petition->petition_category_id->toString(),
                'date_of_entry' => '2025-02-03',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame('2025-01-01', $petition->refresh()->date_of_entry->toDateString());

        // The timeline item of this update has no date of entry.
        $this->beUser($authUser, true, $department)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, $parameters)
            ->assertOk();
    }

    private function showProperties(Petition $petition): TestResponse
    {
        $authUser = User::factory()
            ->withPermissionsAndDepartment($petition->department, Permission::PETITION_READ)
            ->fullyVerified()
            ->create();

        return $this->beUser($authUser, true, $petition->department)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_SHOW, [
                'department' => $petition->department,
                'petition' => $petition,
            ])
            ->assertOk();
    }
}
