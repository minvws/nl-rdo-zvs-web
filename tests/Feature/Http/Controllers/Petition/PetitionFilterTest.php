<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Controllers\Petition;

use App\Collections\UserCollection;
use App\Enums\AssignedUserFilterOption;
use App\Enums\AssignmentRole;
use App\Enums\Authorization\Permission;
use App\Enums\PetitionCriteria;
use App\Enums\RouteName;
use App\Models\Department;
use App\Models\Petition;
use App\Models\PetitionAssignment;
use App\Models\PetitionType;
use App\Models\User;
use App\Models\UserDepartmentFilter;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Tests\Feature\FeatureTestCase;

use function route;
use function sprintf;
use function str_contains;

class PetitionFilterTest extends FeatureTestCase
{
    public function testSavesFiltersWhenPostingToFilterRoute(): void
    {
        $department = Department::factory()->create([
            'name' => 'Test Department',
            'slug' => 'test-department',
            'abbreviation' => 'TD',
            'hide_column_defaults' => '',
        ]);

        $user = User::factory()
            ->withPermissionsAndDepartment($department, Permission::PETITION_READ)
            ->fullyVerified()
            ->create();

        $filterData = [
            'search' => 'test petition',
            'status' => 'active',
        ];

        $response = $this->beUser($user, true, $department)
            ->post(route(RouteName::DEPARTMENTS_PETITIONS_INDEX_FILTER, ['department' => $department]), [
                'filter' => $filterData,
            ]);

        $response->assertRedirect(route(RouteName::DEPARTMENTS_PETITIONS_INDEX, [
            'department' => $department,
            'filter' => $filterData,
        ]));

        $this->assertDatabaseHas('user_department_filters', [
            'user_id' => $user->id,
            'department_id' => $department->id,
            'filterable_type' => 'petition',
        ]);

        $savedFilter = UserDepartmentFilter::where('user_id', $user->id)
            ->where('department_id', $department->id)
            ->where('filterable_type', 'petition')
            ->first();

        $this->assertEquals($filterData, $savedFilter->filter_data);
    }

    public function testRedirectsToSavedFiltersWhenAccessingIndexWithoutFilterParameters(): void
    {
        $department = Department::factory()->create([
            'name' => 'Test Department',
            'slug' => 'test-department',
            'abbreviation' => 'TD',
            'hide_column_defaults' => '',
        ]);

        $user = User::factory()
            ->withPermissionsAndDepartment($department, Permission::PETITION_READ)
            ->fullyVerified()
            ->create();

        $savedFilterData = [
            'search' => 'saved search',
            'status' => 'pending',
        ];

        UserDepartmentFilter::create([
            'user_id' => $user->id,
            'department_id' => $department->id,
            'filterable_type' => 'petition',
            'filter_data' => $savedFilterData,
        ]);

        $response = $this->beUser($user, true, $department)
            ->get(route(RouteName::DEPARTMENTS_PETITIONS_INDEX, ['department' => $department]));

        $response->assertRedirect(route(RouteName::DEPARTMENTS_PETITIONS_INDEX, [
            'department' => $department,
            'filter' => $savedFilterData,
        ]));
    }

    public function testClearsSavedFiltersWhenAccessingIndexWithClearFiltersParameter(): void
    {
        // Arrange
        $department = Department::factory()->create([
            'name' => 'Test Department',
            'slug' => 'test-department',
            'abbreviation' => 'TD',
            'hide_column_defaults' => '',
        ]);

        $user = User::factory()
            ->withPermissionsAndDepartment($department, Permission::PETITION_READ)
            ->fullyVerified()
            ->create();

        UserDepartmentFilter::create([
            'user_id' => $user->id,
            'department_id' => $department->id,
            'filterable_type' => 'petition',
            'filter_data' => ['search' => 'test'],
        ]);

        // Verify filters exist before clearing
        $this->assertDatabaseHas('user_department_filters', [
            'user_id' => $user->id,
            'department_id' => $department->id,
            'filterable_type' => 'petition',
        ]);

        $response = $this->beUser($user, true, $department)
            ->get(route(RouteName::DEPARTMENTS_PETITIONS_INDEX, [
                'department' => $department,
                'filter' => 'clear',
            ]));

        $response->assertOk();

        $this->assertDatabaseMissing('user_department_filters', [
            'user_id' => $user->id,
            'department_id' => $department->id,
            'filterable_type' => 'petition',
        ]);
    }

    public function testHandlesClearingFilterValuesWithoutRedirectLoop(): void
    {
        $department = Department::factory()->create([
            'name' => 'Test Department',
            'slug' => 'test-department',
            'abbreviation' => 'TD',
            'hide_column_defaults' => '',
        ]);

        $user = User::factory()
            ->withPermissionsAndDepartment($department, Permission::PETITION_READ)
            ->fullyVerified()
            ->create();

        UserDepartmentFilter::create([
            'user_id' => $user->id,
            'department_id' => $department->id,
            'filterable_type' => 'petition',
            'filter_data' => ['search' => 'test', 'status' => 'active'],
        ]);

        $this->assertDatabaseHas('user_department_filters', [
            'user_id' => $user->id,
            'department_id' => $department->id,
            'filterable_type' => 'petition',
        ]);

        $response = $this->beUser($user, true, $department)
            ->get(route(RouteName::DEPARTMENTS_PETITIONS_INDEX, [
                'department' => $department,
                'filter' => ['search' => '', 'status' => ''],
            ]));

        $response->assertOk();

        $this->assertDatabaseMissing('user_department_filters', [
            'user_id' => $user->id,
            'department_id' => $department->id,
            'filterable_type' => 'petition',
        ]);
    }

    public function testShowsIndexWithoutFiltersWhenNoSavedFiltersExist(): void
    {
        $department = Department::factory()->create([
            'name' => 'Test Department',
            'slug' => 'test-department',
            'abbreviation' => 'TD',
            'hide_column_defaults' => '',
        ]);

        $user = User::factory()
            ->withPermissionsAndDepartment($department, Permission::PETITION_READ)
            ->fullyVerified()
            ->create();

        $response = $this->beUser($user, true, $department)
            ->get(route(RouteName::DEPARTMENTS_PETITIONS_INDEX, ['department' => $department]));

        $response->assertOk();
        $response->assertViewIs('petition.index');
    }

    public function testIgnoresParticularityFilterThatNoLongerOccursInTheDepartment(): void
    {
        $department = Department::factory()->create(['hide_column_defaults' => '']);
        $petition = Petition::factory()->recycle($department)->create();

        $user = User::factory()
            ->withPermissionsAndDepartment($department, Permission::PETITION_READ)
            ->fullyVerified()
            ->create();

        $response = $this->beUser($user, true, $department)
            ->get(route(RouteName::DEPARTMENTS_PETITIONS_INDEX, [
                'department' => $department,
                'filter' => [
                    PetitionCriteria::PARTICULARITIES->value => 'IB',
                    PetitionCriteria::SEARCH->value => $petition->number,
                ],
            ]));

        $response->assertOk();
        $response->assertViewHas(
            'petitions',
            static fn(Collection $petitions): bool => $petitions->pluck('id')->map->toString()->all()
                === [$petition->id->toString()],
        );
        $response->assertViewHas(
            'paginator',
            static fn(LengthAwarePaginator $paginator): bool => !str_contains(
                $paginator->url(1),
                PetitionCriteria::PARTICULARITIES->value,
            ),
        );
    }

    public function testAppliesParticularityFilterThatOccursInTheDepartment(): void
    {
        $department = Department::factory()->create(['hide_column_defaults' => '']);
        $matchingPetition = Petition::factory()->recycle($department)->create();
        Petition::factory()->recycle($department)->create();

        $relatedDepartment = Department::factory()->create();
        $relatedPetitionType = PetitionType::factory()->recycle($relatedDepartment)->create([
            'particularity_label' => 'IB',
        ]);
        $matchingPetition->relatedPetitions()->attach(
            Petition::factory()->recycle($relatedDepartment)->recycle($relatedPetitionType)->create(),
        );

        $user = User::factory()
            ->withPermissionsAndDepartment($department, Permission::PETITION_READ)
            ->fullyVerified()
            ->create();

        $response = $this->beUser($user, true, $department)
            ->get(route(RouteName::DEPARTMENTS_PETITIONS_INDEX, [
                'department' => $department,
                'filter' => [PetitionCriteria::PARTICULARITIES->value => 'IB'],
            ]));

        $response->assertOk();
        $response->assertViewHas(
            'petitions',
            static fn(Collection $petitions): bool => $petitions->pluck('id')->map->toString()->all()
                === [$matchingPetition->id->toString()],
        );
    }

    public function testGroupsAssignedUsersIntoActiveAndInactiveSortedByName(): void
    {
        $department = Department::factory()->create(['hide_column_defaults' => '']);
        $this->assignPetitionInDepartment($department, User::factory()->create(['name' => 'Bert Actief']));
        $this->assignPetitionInDepartment($department, User::factory()->create(['name' => 'Anna Actief']));
        $this->assignPetitionInDepartment($department, User::factory()->inactive()->create(['name' => 'Carla Inactief']));
        $this->assignPetitionInDepartment(
            Department::factory()->create(),
            User::factory()->inactive()->create(['name' => 'Dirk Andere Afdeling']),
        );

        $user = User::factory()
            ->withPermissionsAndDepartment($department, Permission::PETITION_READ)
            ->fullyVerified()
            ->create();

        $response = $this->beUser($user, true, $department)
            ->get(route(RouteName::DEPARTMENTS_PETITIONS_INDEX, ['department' => $department]));

        $response->assertOk();
        $response->assertViewHas(
            'activeAssignedUsers',
            static fn(UserCollection $users): bool => $users->pluck('name')->all() === ['Anna Actief', 'Bert Actief'],
        );
        $response->assertViewHas(
            'inactiveAssignedUsers',
            static fn(UserCollection $users): bool => $users->pluck('name')->all() === ['Carla Inactief'],
        );
        $response->assertSeeInOrder([
            'Alle inactieve behandelaren',
            '<optgroup label="Actieve behandelaren">',
            'Anna Actief',
            'Bert Actief',
            '<optgroup label="Inactieve behandelaren">',
            'Carla Inactief',
        ], false);
        $response->assertDontSee('Dirk Andere Afdeling');
    }

    public function testLeavesOutAnEmptyAssignedUserGroup(): void
    {
        $department = Department::factory()->create(['hide_column_defaults' => '']);
        $this->assignPetitionInDepartment($department, User::factory()->create(['name' => 'Anna Actief']));

        $user = User::factory()
            ->withPermissionsAndDepartment($department, Permission::PETITION_READ)
            ->fullyVerified()
            ->create();

        $response = $this->beUser($user, true, $department)
            ->get(route(RouteName::DEPARTMENTS_PETITIONS_INDEX, ['department' => $department]));

        $response->assertOk();
        $response->assertSee('<optgroup label="Actieve behandelaren">', false);
        $response->assertDontSee('<optgroup label="Inactieve behandelaren">', false);
    }

    public function testKeepsTheInactiveAssignedUsersOptionWhenNoAssigneeIsInactiveAnymore(): void
    {
        $department = Department::factory()->create(['hide_column_defaults' => '']);
        $this->assignPetitionInDepartment($department, User::factory()->create());

        $user = User::factory()
            ->withPermissionsAndDepartment($department, Permission::PETITION_READ)
            ->fullyVerified()
            ->create();

        $response = $this->beUser($user, true, $department)
            ->get(route(RouteName::DEPARTMENTS_PETITIONS_INDEX, [
                'department' => $department,
                'filter' => [PetitionCriteria::ASSIGNED_USER->value => AssignedUserFilterOption::INACTIVE->value],
            ]));

        $response->assertOk();
        $response->assertViewHas('petitions', static fn(Collection $petitions): bool => $petitions->isEmpty());
        $this->assertMatchesRegularExpression(
            sprintf('/value="%s"\s+selected/', AssignedUserFilterOption::INACTIVE->value),
            (string) $response->getContent(),
        );
    }

    public function testFiltersOnAllInactiveAssignedUsers(): void
    {
        $department = Department::factory()->create(['hide_column_defaults' => '']);
        $this->assignPetitionInDepartment($department, User::factory()->create());
        $petitionOfInactiveAssignee = $this->assignPetitionInDepartment($department, User::factory()->inactive()->create());

        $user = User::factory()
            ->withPermissionsAndDepartment($department, Permission::PETITION_READ)
            ->fullyVerified()
            ->create();

        $response = $this->beUser($user, true, $department)
            ->get(route(RouteName::DEPARTMENTS_PETITIONS_INDEX, [
                'department' => $department,
                'filter' => [PetitionCriteria::ASSIGNED_USER->value => AssignedUserFilterOption::INACTIVE->value],
            ]));

        $response->assertOk();
        $response->assertViewHas(
            'petitions',
            static fn(Collection $petitions): bool => $petitions->pluck('id')->map->toString()->all()
                === [$petitionOfInactiveAssignee->id->toString()],
        );
        $this->assertMatchesRegularExpression(
            sprintf('/value="%s"\s+selected/', AssignedUserFilterOption::INACTIVE->value),
            (string) $response->getContent(),
        );
    }

    private function assignPetitionInDepartment(Department $department, User $assignee): Petition
    {
        $petition = Petition::factory()->recycle($department)->create();
        PetitionAssignment::factory()->create([
            'petition_id' => $petition->id,
            'user_id' => $assignee->id,
            'assignment_role' => AssignmentRole::PRIMARY,
        ]);

        return $petition;
    }
}
