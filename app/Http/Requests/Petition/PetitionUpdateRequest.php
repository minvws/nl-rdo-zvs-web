<?php

declare(strict_types=1);

namespace App\Http\Requests\Petition;

use App\Config\Config;
use App\Enums\OptionalFormFieldSetting;
use App\Enums\RouteName;
use App\Models\Department;
use App\Models\Petition;
use App\Models\User;
use App\Rules\CalendarDateRule;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Routing\Route;
use Illuminate\Validation\Rule;
use Override;
use Ramsey\Uuid\UuidInterface;
use Webmozart\Assert\Assert;

use function route;
use function sprintf;

class PetitionUpdateRequest extends PetitionCreateRequest
{
    /**
     * @return array<string, mixed>
     */
     #[Override]
    public function rules(#[CurrentUser] User $user): array
    {
        return [
            'petition_category_id' => [
                $this->getFieldSetting('petition_category_id'),
                'uuid',
            ],
            'name' => [
                $this->getFieldSetting('name'),
                'string',
                'max:255',
            ],
            // With term engine v2, date of entry is not editable. This can be simplified when converting to v2 only.
            'date_of_entry' => $this->isTermEngineConverted() ? ['exclude'] : [
                'required',
                new CalendarDateRule(),
            ],
            'date_appealed_decision' => [
                $this->getFieldSetting('date_appealed_decision'),
                new CalendarDateRule(),
            ],
            'description' => [
                $this->getFieldSetting('description'),
                'string',
            ],
            'team_id' => [
                'nullable',
                'uuid',
                Rule::exists('teams', 'id')->where('department_id', $this->getDepartmentId()->toString()),
            ],
            'deadline_override_at' => [
                'nullable',
                new CalendarDateRule(),
            ],
            'deadline_override_reason' => [
                'nullable',
                'required_with:deadline_override_at',
                'string',
                'max:255',
            ],
        ];
    }

    #[Override]
    protected function prepareForValidation(): void
    {
        $overrideDate = $this->input('deadline_override_at');

        if ($this->deadlinesEnabled() && $overrideDate !== null && $overrideDate !== '') {
            return;
        }

        $this->merge([
            'deadline_override_at' => null,
            'deadline_override_reason' => null,
        ]);
    }

    #[Override]
    protected function getRedirectUrl(): string
    {
        $route = $this->getRoute();

        $parameters = [
            'department' => $route->parameter('department'),
            'petition' => $route->parameter('petition'),
        ];
        if ($this->request->has('hx-target')) {
            $parameters['hx-target'] = $this->request->get('hx-target');
        }

        return route(RouteName::DEPARTMENTS_PETITIONS_PROPERTIES_EDIT, $parameters);
    }

    private function getFieldSetting(string $field): string
    {
        $route = $this->getRoute();

        $petition = $route->parameter('petition');
        Assert::isInstanceOf($petition, Petition::class);

        $petitionTypeConfiguration = Config::array(
            sprintf('petition_variant.%s.optional_form_fields', $petition->petitionType->type->value),
        );
        Assert::keyExists($petitionTypeConfiguration, $field);
        Assert::isInstanceOf($petitionTypeConfiguration[$field], OptionalFormFieldSetting::class);

        return $petitionTypeConfiguration[$field]->getValidationRule();
    }

    private function isTermEngineConverted(): bool
    {
        $petition = $this->getRoute()->parameter('petition');
        Assert::isInstanceOf($petition, Petition::class);

        return $petition->isTermEngineConverted();
    }

    private function deadlinesEnabled(): bool
    {
        $petition = $this->getRoute()->parameter('petition');
        Assert::isInstanceOf($petition, Petition::class);

        return Config::boolean(sprintf('petition_variant.%s.petition_deadlines_enabled', $petition->petitionType->type->value));
    }

    private function getDepartmentId(): UuidInterface
    {
        $department = $this->route('department');
        Assert::isInstanceOf($department, Department::class);

        return $department->id;
    }

    private function getRoute(): Route
    {
        $route = $this->route();
        Assert::isInstanceOf($route, Route::class);

        return $route;
    }
}
