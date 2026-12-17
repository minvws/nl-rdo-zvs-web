<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Controllers;

use App\Enums\Authorization\Permission;
use App\Enums\RouteName;
use App\Models\Department;
use App\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\FeatureTestCase;

use function route;

class OldInputAfterValidationErrorTest extends FeatureTestCase
{
    #[Test]
    public function createDecisionFormKeepsInput(): void
    {
        $department = Department::factory()->create();
        $user = User::factory()
            ->withPermissionsAndDepartment($department, Permission::DECISION_WRITE)
            ->fullyVerified()
            ->create();
        $input = [
            'name' => 'Ingevoerde naam',
            'reference' => 'Ingevoerd kenmerk',
            'date' => '2026-01-31',
            'reviewbatch' => 'Ingevoerde batch',
            'url' => 'abc',
        ];

        $response = $this->beUser($user, true, $department)
            ->from(route(RouteName::DEPARTMENTS_DECISIONS_CREATE, ['department' => $department]))
            ->followingRedirects()
            ->postByRoute(RouteName::DEPARTMENTS_DECISIONS_STORE, ['department' => $department], $input);

        $response->assertOk();
        foreach ($input as $value) {
            $response->assertSee('value="' . $value . '"', false);
        }
    }
}
