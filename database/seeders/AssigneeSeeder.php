<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\Petition\PetitionAssignUserAction;
use App\Enums\AssignmentRole;
use App\Enums\Authorization\DepartmentRole;
use App\Models\Department;
use App\Models\Petition;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

use function count;
use function intdiv;
use function sprintf;

/**
 * Creates assignees with a random name per department, some of them inactive, and assigns them to the seeded
 * petitions. The petitions of a department cycle through every combination the assignee filter has to handle.
 */
class AssigneeSeeder extends Seeder
{
    public const int ACTIVE_PER_DEPARTMENT = 4;
    public const int INACTIVE_PER_DEPARTMENT = 2;

    /**
     * Each entry is the primary assignee and the "achtervang" of a petition: an active or inactive assignee, or none.
     */
    public const array ASSIGNMENT_CYCLE = [
        [true, null],
        [true, true],
        [false, null],
        [true, false],
        [false, true],
        [null, null],
    ];

    /** @var list<User> */
    private array $activeAssignees = [];

    /** @var list<User> */
    private array $inactiveAssignees = [];

    public function __construct(
        private readonly PetitionAssignUserAction $petitionAssignUserAction,
    ) {
    }

    public function run(): void
    {
        $admin = User::query()->where('email', 'admin@minvws.nl')->firstOrFail();

        Department::query()->orderBy('slug')->each(function (Department $department) use ($admin): void {
            $this->activeAssignees = $this->createAssignees($department, self::ACTIVE_PER_DEPARTMENT);
            $this->inactiveAssignees = $this->createAssignees($department, self::INACTIVE_PER_DEPARTMENT, false);

            Petition::query()
                ->where('department_id', $department->id)
                ->orderBy('name')
                ->get()
                ->each(function (Petition $petition, int $index) use ($admin): void {
                    $this->assignPetition($petition, $index, $admin);
                });
        });
    }

    /**
     * @return list<User>
     */
    private function createAssignees(Department $department, int $count, bool $active = true): array
    {
        $assignees = [];

        for ($number = 1; $number <= $count; $number++) {
            $assignee = User::factory()
                ->fullyVerified()
                ->active($active)
                ->create([
                    'email' => sprintf(
                        '%s-%s-%d@minvws.nl',
                        $department->slug,
                        $active ? 'behandelaar' : 'behandelaar-inactief',
                        $number,
                    ),
                    'password' => Hash::make('admin'),
                ]);
            $assignee->departments()->attach($department, ['role' => DepartmentRole::WRITE]);

            $assignees[] = $assignee;
        }

        return $assignees;
    }

    /**
     * Every pass through the cycle moves on to the next assignee, so all of them end up with petitions.
     */
    private function assignPetition(Petition $petition, int $index, User $admin): void
    {
        [$primaryIsActive, $secondaryIsActive] = self::ASSIGNMENT_CYCLE[$index % count(self::ASSIGNMENT_CYCLE)];
        $round = intdiv($index, count(self::ASSIGNMENT_CYCLE));

        $this->assign($petition, $admin, AssignmentRole::PRIMARY, $this->pickAssignee($primaryIsActive, $round));
        $secondary = $this->pickAssignee($secondaryIsActive, $round + 1);

        $this->assign($petition, $admin, AssignmentRole::SECONDARY, $secondary);
    }

    private function pickAssignee(?bool $isActive, int $round): ?User
    {
        if ($isActive === null) {
            return null;
        }

        $assignees = $isActive ? $this->activeAssignees : $this->inactiveAssignees;

        return $assignees[$round % count($assignees)];
    }

    private function assign(Petition $petition, User $admin, AssignmentRole $assignmentRole, ?User $assignee): void
    {
        if (!$assignee instanceof User) {
            return;
        }

        $this->petitionAssignUserAction->execute($petition, $admin, $assignee->id, $assignmentRole);
    }
}
