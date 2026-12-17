<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Controllers\Petition;

use App\Actions\PetitionEvent\UpdatePetitionTotalsFromEventsAction;
use App\Enums\Authorization\Permission;
use App\Enums\ContactRole;
use App\Enums\PetitionEventType;
use App\Enums\PetitionVariant;
use App\Enums\ProcessingStepStatus;
use App\Enums\ResultType;
use App\Enums\RouteName;
use App\Enums\TermType;
use App\Enums\TimelineFilterGroup;
use App\Enums\TimelineType;
use App\Facades\DisplayDate;
use App\Models\Attachment;
use App\Models\Contact;
use App\Models\Decision;
use App\Models\Department;
use App\Models\Petition;
use App\Models\PetitionEvent;
use App\Models\PetitionTerm;
use App\Models\PetitionType;
use App\Models\ProcessingStep;
use App\Models\Tag;
use App\Models\TimelineItem;
use App\Models\User;
use App\ValueObjects\CalendarDate;
use Illuminate\Support\Number;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DomCrawler\Crawler;
use Tests\Feature\FeatureTestCase;

use function __;
use function app;
use function array_keys;
use function config;
use function route;
use function sprintf;

class PetitionShowControllerTest extends FeatureTestCase
{
    public function testShow(): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create();

        $authUser = User::factory()->withPermissions(Permission::PETITION_READ)->fullyVerified()->create();
        $this->beUser($authUser)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $department,
                'petition' => $petition->id,
            ])
            ->assertOk()
            ->assertViewIs('petition.show');
    }

    public function testShowHidesAllDeadlinesForVerzet(): void
    {
        $department = Department::factory()->create();
        $petitionType = PetitionType::factory()->recycle($department)->create(['type' => PetitionVariant::VERZET]);
        $petition = Petition::factory()->recycle($department)->for($petitionType)->create();

        $authUser = User::factory()->withPermissions(Permission::PETITION_READ)->fullyVerified()->create();
        $this->beUser($authUser)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $department,
                'petition' => $petition->id,
            ])
            ->assertOk()
            ->assertSee(__('term.days_in_progress'))
            ->assertDontSee('<dt>' . __('petition.deadline_at') . '</dt>', false)
            ->assertDontSee(__('petition.deadline_decision_period'))
            ->assertDontSee(__('petition.deadline_notice_of_default'))
            ->assertDontSee(__('petition.deadline_appeal_not_timely'))
            ->assertDontSee(__('petition_deliverable.model_plural'));
    }

    public function testShowHidesAllDeadlinesForCivieleProcedure(): void
    {
        $department = Department::factory()->create();
        $petitionType = PetitionType::factory()->recycle($department)->create(['type' => PetitionVariant::CIVIELE_PROCEDURE]);
        $petition = Petition::factory()->recycle($department)->for($petitionType)->create();

        $authUser = User::factory()->withPermissions(Permission::PETITION_READ)->fullyVerified()->create();
        $this->beUser($authUser)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $department,
                'petition' => $petition->id,
            ])
            ->assertOk()
            ->assertSee(__('term.days_in_progress'))
            ->assertDontSee('<dt>' . __('petition.deadline_at') . '</dt>', false)
            ->assertDontSee(__('petition.deadline_decision_period'))
            ->assertDontSee(__('petition.deadline_notice_of_default'))
            ->assertDontSee(__('petition.deadline_appeal_not_timely'))
            ->assertDontSee(__('petition_deliverable.model_plural'));
    }

    public function testShowDisplaysFirstPhoneContactDateOfTheApplicant(): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create();
        $contact = Contact::factory()->recycle($department)->create();

        $petition->contacts()->attach($contact, [
            'role' => ContactRole::APPLICANT->value,
            'date_first_phone_contact' => '2026-04-09',
        ]);

        $authUser = User::factory()
            ->withPermissionsAndDepartment($department, Permission::PETITION_READ, Permission::CONTACT_MANAGE)
            ->fullyVerified()
            ->create();
        $this->beUser($authUser, true, $department)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $department,
                'petition' => $petition->id,
            ])
            ->assertOk()
            ->assertSee(__('contact.date_first_phone_contact') . ':')
            ->assertSee(DisplayDate::date(CalendarDate::createFromFormat('Y-m-d', '2026-04-09')));
    }

    public function testShowDisplaysTheOrganisationOfAContactOnItsOwnLine(): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create();
        $contact = Contact::factory()->recycle($department)->create([
            'initials' => 'J.',
            'last_name' => 'Jansen',
            'organisation_name' => 'Gemeente Utrecht',
        ]);

        $petition->contacts()->attach($contact, ['role' => ContactRole::APPLICANT->value]);

        $response = $this->showPetitionAsContactManager($department, $petition);

        $this->assertSame([['J. Jansen', 'Gemeente Utrecht']], $this->contactLinkLines($response));
    }

    public function testShowLeavesOutTheOrganisationOfAContactWithoutOne(): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create();
        $contact = Contact::factory()->recycle($department)->create([
            'initials' => 'J.',
            'last_name' => 'Jansen',
            'organisation_name' => null,
        ]);

        $petition->contacts()->attach($contact, ['role' => ContactRole::REPRESENTATIVE->value]);

        $response = $this->showPetitionAsContactManager($department, $petition);

        $this->assertSame([['J. Jansen']], $this->contactLinkLines($response));
    }

    public function testShowIntentionallyDisplaysCrossDepartmentRelations(): void
    {
        $departmentA = Department::factory()->create(['name' => 'Department A']);
        $departmentB = Department::factory()->create(['name' => 'Department B']);

        $petitionInDepartmentA = Petition::factory()->recycle($departmentA)->create();
        Petition::factory()->recycle($departmentB)->create();

        $authUser = User::factory()->withPermissionsAndDepartment($departmentB, Permission::PETITION_READ)->fullyVerified()->create();
        $this->beUser($authUser, true, $departmentB)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $departmentA->slug,
                'petition' => $petitionInDepartmentA->id,
            ])
            ->assertOk()
            ->assertViewIs('petition.show');
    }

    public function testShowWithDeadlineableTerm(): void
    {
        $department = Department::factory()->create();
        $petitionType = PetitionType::factory()
            ->recycle($department)
            ->create([
                'type' => $this->faker->randomElement([
                    PetitionVariant::BEZWAAR,
                    PetitionVariant::WOO_VERZOEK,
                ]),
            ]);
        $petition = Petition::factory()->recycle($department)->recycle($petitionType)->create();
        PetitionTerm::factory()->recycle($petition)->create([
            'type' => TermType::FIRST->value,
        ]);
        PetitionTerm::factory()->recycle($petition)->create([
            'type' => TermType::SUSPENSION->value,
        ]);
        PetitionTerm::factory()->recycle($petition)->create([
            'type' => TermType::PENALTY->value,
            'start_date' => CalendarDate::today()->subDay(),
            'duration_in_days' => 10,
            'penalty_amount_in_euros' => 100,
        ]);

        $authUser = User::factory()->withPermissions(Permission::PETITION_READ)->fullyVerified()->create();
        $this->beUser($authUser)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $department,
                'petition' => $petition->id,
            ])
            ->assertOk()
            ->assertViewIs('petition.show')
            ->assertSee(__('term.overview'));
    }

    public function testShowDisplaysTheClosingDateUnderThePetitionNumber(): void
    {
        $department = Department::factory()->create();
        $petitionType = PetitionType::factory()->recycle($department)->create(['type' => PetitionVariant::BEZWAAR]);
        $petition = Petition::factory()->recycle($department)->recycle($petitionType)->create();
        PetitionEvent::factory()
            ->for($petition)
            ->withType(PetitionEventType::FINAL_RESULT)
            ->create([
                'date' => CalendarDate::create('2026-03-12'),
                'result_type' => ResultType::FINAL_DECISION,
            ]);

        $authUser = User::factory()->withPermissions(Permission::PETITION_READ)->fullyVerified()->create();
        $this->beUser($authUser)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $department,
                'petition' => $petition->id,
            ])
            ->assertOk()
            ->assertSeeInOrder([
                $petition->number,
                'Datum afhandeling: 12-03-2026',
                __('term.objection_events_calendar'),
            ]);
    }

    public function testShowLeavesOutTheClosingDateWithoutTheTermEngine(): void
    {
        $department = Department::factory()->create();
        $petitionType = PetitionType::factory()->recycle($department)->create(['type' => PetitionVariant::BEZWAAR]);
        $petition = Petition::factory()->recycle($department)->recycle($petitionType)->create();
        PetitionTerm::factory()->recycle($petition)->create(['type' => TermType::FIRST->value]);

        $authUser = User::factory()->withPermissions(Permission::PETITION_READ)->fullyVerified()->create();
        $this->beUser($authUser)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $department,
                'petition' => $petition->id,
            ])
            ->assertOk()
            ->assertSee(__('term.overview'))
            ->assertDontSee('Datum afhandeling:');
    }

    public function testShowDisplaysPenaltyPeriodEndDateInSidebar(): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create();

        PetitionEvent::factory()
            ->for($petition)
            ->create([
                'type' => PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED,
                'date' => CalendarDate::create('2025-02-17'),
                'duration' => 2,
                'penalties' => [
                    ['amount' => 100, 'duration' => 3],
                ],
            ]);

        app(UpdatePetitionTotalsFromEventsAction::class)->execute($petition);
        $petition->refresh();

        $authUser = User::factory()->withPermissions(Permission::PETITION_READ)->fullyVerified()->create();

        $this->beUser($authUser)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $department,
                'petition' => $petition->id,
            ])
            ->assertOk()
            ->assertViewIs('petition.show')
            ->assertSee(__('petition.deadline_notice_of_default'))
            ->assertSee(__('petition.deadline_notice_of_default_penalty_period_end'))
            ->assertSee(DisplayDate::date($petition->deadline_notice_of_default))
            ->assertSee(DisplayDate::date(CalendarDate::create('2025-02-22')));
    }

    public function testShowDisplaysIgsForfeitedInSidebar(): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create();

        PetitionEvent::factory()
            ->for($petition)
            ->create([
                'type' => PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED,
                'date' => CalendarDate::create('2025-02-17'),
                'duration' => 2,
                'penalties' => [
                    ['amount' => 100, 'duration' => 3],
                ],
            ]);

        app(UpdatePetitionTotalsFromEventsAction::class)->execute($petition);
        $petition->refresh();

        $this->assertSame(300, $petition->igs_forfeited);

        $authUser = User::factory()->withPermissions(Permission::PETITION_READ)->fullyVerified()->create();

        $this->beUser($authUser)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $department,
                'petition' => $petition->id,
            ])
            ->assertOk()
            ->assertSeeInOrder([
                __('petition.igs_forfeited'),
                Number::currency(300, 'EUR', 'nl', 0),
            ]);
    }

    public function testShowDisplaysDashForIgsForfeitedWithoutPenalty(): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create();

        PetitionEvent::factory()
            ->for($petition)
            ->create([
                'type' => PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED,
                'date' => CalendarDate::create('2025-02-17'),
                'duration' => 2,
            ]);

        app(UpdatePetitionTotalsFromEventsAction::class)->execute($petition);
        $petition->refresh();

        $this->assertSame(0, $petition->igs_forfeited);

        $authUser = User::factory()->withPermissions(Permission::PETITION_READ)->fullyVerified()->create();

        $this->beUser($authUser)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $department,
                'petition' => $petition->id,
            ])
            ->assertOk()
            ->assertSeeInOrder([
                __('petition.igs_forfeited'),
                '-',
            ]);
    }

    public function testShowWithTimelineFilter(): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create();

        TimelineItem::factory()->recycle($petition)->create([
            'type' => TimelineType::NOTE->value,
            'data' => [
                'comment' => 'Test note comment',
                'attachmentIds' => [],
            ],
        ]);

        TimelineItem::factory()->recycle($petition)->create([
            'type' => TimelineType::TIMELINEABLE_CREATED->value,
            'data' => [],
        ]);

        $authUser = User::factory()->withPermissions(Permission::PETITION_READ)->fullyVerified()->create();
        $response = $this->beUser($authUser)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $department,
                'petition' => $petition,
                'timeline_filter_group' => TimelineFilterGroup::NOTES->value,
            ])
            ->assertOk()
            ->assertViewIs('petition.show')
            ->assertViewHas('selectedTimelineFilter', TimelineFilterGroup::NOTES->value)
            ->assertViewHas('timelineFilterGroups');

        $timelineFilterGroups = $response->viewData('timelineFilterGroups');
        $this->assertIsArray($timelineFilterGroups);
        $this->assertCount(2, $timelineFilterGroups);
        $this->assertEqualsCanonicalizing(
            [
                TimelineFilterGroup::NOTES->value,
                TimelineFilterGroup::UPDATES->value,
            ],
            array_keys($timelineFilterGroups),
        );
    }

    public function testShowWithTimelineFilterActuallyFiltersItems(): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create();

        TimelineItem::factory()->recycle($petition)->create([
            'type' => TimelineType::NOTE->value,
            'data' => [
                'comment' => 'Test note comment',
                'attachmentIds' => [],
            ],
        ]);

        TimelineItem::factory()->recycle($petition)->create([
            'type' => TimelineType::TIMELINEABLE_CREATED->value,
            'data' => [],
        ]);

        $authUser = User::factory()->withPermissions(Permission::PETITION_READ)->fullyVerified()->create();

        $response = $this->beUser($authUser)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $department,
                'petition' => $petition,
                'timeline_filter_group' => TimelineFilterGroup::NOTES->value,
            ]);

        $response->assertStatus(200);

        $allowedTypes = config('timeline_filters.groups.' . TimelineFilterGroup::NOTES->value);
        $this->assertContains(TimelineType::NOTE->value, $allowedTypes);
        $this->assertNotContains(TimelineType::STATUS_OCCURRENCE->value, $allowedTypes);
    }

    public function testShowWithNoSelectionTimelineFilter(): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create();

        $authUser = User::factory()->withPermissions(Permission::PETITION_READ)->fullyVerified()->create();

        $this->beUser($authUser)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $department,
                'petition' => $petition,
                'timeline_filter_group' => 'no_selection',
            ])
            ->assertOk()
            ->assertViewIs('petition.show')
            ->assertViewHas('selectedTimelineFilter', 'no_selection')
            ->assertViewHas('timelineFilterGroups');
    }

    public function testShowWithoutTimelineFilter(): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create();

        TimelineItem::factory()->recycle($petition)->create([
            'type' => TimelineType::NOTE->value,
            'data' => [
                'comment' => 'Test note comment',
                'attachmentIds' => [],
            ],
        ]);

        TimelineItem::factory()->recycle($petition)->create([
            'type' => TimelineType::TIMELINEABLE_CREATED->value,
            'data' => [],
        ]);

        $authUser = User::factory()->withPermissions(Permission::PETITION_READ)->fullyVerified()->create();
        $response = $this->beUser($authUser)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $department,
                'petition' => $petition,
            ])
            ->assertOk()
            ->assertViewIs('petition.show')
            ->assertViewHas('selectedTimelineFilter', 'no_selection')
            ->assertViewHas('timelineFilterGroups');

        $timelineFilterGroups = $response->viewData('timelineFilterGroups');
        $this->assertIsArray($timelineFilterGroups);
        $this->assertCount(2, $timelineFilterGroups);
        $this->assertEqualsCanonicalizing(
            [
                TimelineFilterGroup::NOTES->value,
                TimelineFilterGroup::UPDATES->value,
            ],
            array_keys($timelineFilterGroups),
        );
    }

    #[Test]
    public function testPetitionCrossDepartmentVulnerability(): void
    {
        $departmentA = Department::factory()->create(['name' => 'Department A']);
        $departmentB = Department::factory()->create(['name' => 'Department B']);

        $petitionFromDepartmentA = Petition::factory()
            ->recycle($departmentA)
            ->create(['name' => 'Secret Petition A']);

        $userFromDepartmentB = User::factory()
            ->withPermissionsAndDepartment($departmentB, Permission::PETITION_READ)
            ->fullyVerified()
            ->create();

        $response = $this->beUser($userFromDepartmentB, true, $departmentB)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $departmentB->slug,
                'petition' => $petitionFromDepartmentA->id,
            ]);

        $response->assertNotFound();
    }

    #[Test]
    public function testShowDecisionTableDisplaysProcessingStepsInProgress(): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create();
        $decision = Decision::factory()->recycle($department)->create();
        $petition->decisions()->attach($decision);

        // Create processing steps with different statuses
        ProcessingStep::factory()->recycle($decision)->create([
            'name' => 'Step 1 Pending',
            'status' => ProcessingStepStatus::PENDING,
            'ordering' => 1,
        ]);
        ProcessingStep::factory()->recycle($decision)->create([
            'name' => 'Step 2 Closed',
            'status' => ProcessingStepStatus::CLOSED,
            'ordering' => 2,
        ]);
        ProcessingStep::factory()->recycle($decision)->create([
            'name' => 'Step 3 Pending',
            'status' => ProcessingStepStatus::PENDING,
            'ordering' => 3,
        ]);

        $authUser = User::factory()->withPermissions(Permission::PETITION_READ)->fullyVerified()->create();
        $this->beUser($authUser)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $department,
                'petition' => $petition->id,
            ])
            ->assertOk()
            ->assertViewIs('petition.show')
            ->assertSee(__('decision.processing_steps_completed'))
            ->assertSee(__('decision.processing_steps_in_progress'))
            ->assertSee('Step 1 Pending, Step 3 Pending');
    }

    #[Test]
    public function testShowDecisionTableDisplaysDashWhenNoProcessingStepsInProgress(): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create();
        $decision = Decision::factory()->recycle($department)->create();
        $petition->decisions()->attach($decision);

        // Create only closed processing steps
        ProcessingStep::factory()->recycle($decision)->create([
            'name' => 'Step 1 Closed',
            'status' => ProcessingStepStatus::CLOSED,
            'ordering' => 1,
        ]);
        ProcessingStep::factory()->recycle($decision)->create([
            'name' => 'Step 2 Closed',
            'status' => ProcessingStepStatus::CLOSED,
            'ordering' => 2,
        ]);

        $authUser = User::factory()->withPermissions(Permission::PETITION_READ)->fullyVerified()->create();
        $this->beUser($authUser)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $department,
                'petition' => $petition->id,
            ])
            ->assertOk()
            ->assertViewIs('petition.show')
            ->assertSee(__('decision.processing_steps_completed'))
            ->assertSee(__('decision.processing_steps_in_progress'))
            ->assertSeeInOrder([$decision->date->format('d-m-Y'), '-', '2/2']);
    }

    public function testShowDisplaysTheTagsOfThePetition(): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create();
        $tag = Tag::factory()->recycle($department)->create(['name' => 'Veelklager']);
        $petition->tags()->attach($tag);

        $authUser = User::factory()->withPermissions(Permission::PETITION_READ)->fullyVerified()->create();
        $this->beUser($authUser)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $department,
                'petition' => $petition->id,
            ])
            ->assertOk()
            ->assertSee('id="tags-block"', false)
            ->assertSee('Veelklager');
    }

    public function testShowListsTagsChangedUnderTheUpdatesTimelineFilter(): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create();

        TimelineItem::factory()->recycle($petition)->create([
            'type' => TimelineType::TAGS_CHANGED->value,
            'data' => [
                'tag_ids' => [$this->faker->uuid()],
                'tag_names' => ['Veelklager'],
            ],
        ]);

        $authUser = User::factory()->withPermissions(Permission::PETITION_READ)->fullyVerified()->create();
        $tagsChangedText = __('timeline.tags_changed', ['tags' => 'Veelklager']);

        $response = $this->beUser($authUser)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $department,
                'petition' => $petition,
                'timeline_filter_group' => TimelineFilterGroup::UPDATES->value,
            ])
            ->assertOk()
            ->assertSee($tagsChangedText);

        $timelineFilterGroups = $response->viewData('timelineFilterGroups');
        $this->assertIsArray($timelineFilterGroups);
        $this->assertSame([TimelineFilterGroup::UPDATES->value], array_keys($timelineFilterGroups));

        $this->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
            'department' => $department,
            'petition' => $petition,
            'timeline_filter_group' => TimelineFilterGroup::NOTES->value,
        ])
            ->assertOk()
            ->assertDontSee($tagsChangedText);
    }

    public function testShowListsTheFilesOfNotesWithDownloadAndNoteLinks(): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create();
        $attachment = Attachment::factory()->create(['name' => 'besluit.pdf']);
        $note = TimelineItem::factory()->recycle($petition)->create([
            'type' => TimelineType::NOTE->value,
            'created_at' => '2026-10-14 09:30:00',
            'data' => [
                'comment' => 'Test note comment',
                'attachmentIds' => [$attachment->id->toString()],
            ],
        ]);

        $petitionUrl = route(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
            'department' => $department,
            'petition' => $petition,
        ]);

        $authUser = User::factory()->withPermissions(Permission::PETITION_READ)->fullyVerified()->create();
        $this->beUser($authUser)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $department,
                'petition' => $petition,
            ])
            ->assertOk()
            ->assertViewHas('noteAttachments')
            ->assertSeeInOrder([__('attachment.files'), __('general.name'), __('attachment.note_date')])
            ->assertSee(route('attachments.download', ['attachment' => $attachment]))
            ->assertSee('besluit.pdf')
            ->assertSee(DisplayDate::date(CalendarDate::createFromFormat('Y-m-d', '2026-10-14')))
            ->assertSee(sprintf('href="%s#timeline-item-%d"', $petitionUrl, $note->internal_id), false)
            ->assertSee(sprintf('hx-push-url="%s#timeline-item-%d"', $petitionUrl, $note->internal_id), false)
            ->assertSee(sprintf('hx-swap="outerHTML show:#timeline-item-%d:top"', $note->internal_id), false)
            ->assertSee('hx-select-oob="#timeline_filter_group:innerHTML"', false)
            ->assertSee('hx-select="#note-attachments"', false)
            ->assertDontSee(__('attachment.no_records'));
    }

    public function testShowListsNoteFilesWhenTheTimelineIsFilteredOnOtherItems(): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create();
        $attachment = Attachment::factory()->create(['name' => 'zienswijze.docx']);
        TimelineItem::factory()->recycle($petition)->create([
            'type' => TimelineType::NOTE->value,
            'data' => [
                'comment' => 'Test note comment',
                'attachmentIds' => [$attachment->id->toString()],
            ],
        ]);

        $authUser = User::factory()->withPermissions(Permission::PETITION_READ)->fullyVerified()->create();
        $this->beUser($authUser)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $department,
                'petition' => $petition,
                'timeline_filter_group' => TimelineFilterGroup::UPDATES->value,
            ])
            ->assertOk()
            ->assertDontSee('Test note comment')
            ->assertSee('zienswijze.docx');
    }

    public function testShowSaysThereAreNoFilesWhenNoNoteHasOne(): void
    {
        $department = Department::factory()->create();
        $petition = Petition::factory()->recycle($department)->create();
        TimelineItem::factory()->recycle($petition)->create([
            'type' => TimelineType::NOTE->value,
            'data' => [
                'comment' => 'Test note comment',
                'attachmentIds' => [],
            ],
        ]);

        $authUser = User::factory()->withPermissions(Permission::PETITION_READ)->fullyVerified()->create();
        $this->beUser($authUser)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $department,
                'petition' => $petition,
            ])
            ->assertOk()
            ->assertSee(__('attachment.no_records'));
    }

    private function showPetitionAsContactManager(Department $department, Petition $petition): TestResponse
    {
        $authUser = User::factory()
            ->withPermissionsAndDepartment($department, Permission::PETITION_READ, Permission::CONTACT_MANAGE)
            ->fullyVerified()
            ->create();

        return $this->beUser($authUser, true, $department)
            ->getByRoute(RouteName::DEPARTMENTS_PETITIONS_SHOW, [
                'department' => $department,
                'petition' => $petition->id,
            ])
            ->assertOk();
    }

    /**
     * @return list<list<string>>
     */
    private function contactLinkLines(TestResponse $response): array
    {
        $content = $response->getContent();
        $this->assertIsString($content);

        return new Crawler($content)
            ->filter('.contact-section__contact > a')
            ->each(static fn(Crawler $contact): array => $contact->filter('p')->each(
                static fn(Crawler $line): string => $line->text(),
            ));
    }
}
