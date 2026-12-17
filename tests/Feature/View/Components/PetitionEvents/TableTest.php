<?php

declare(strict_types=1);

namespace Tests\Feature\View\Components\PetitionEvents;

use App\Enums\PetitionEventType;
use App\Enums\PetitionVariant;
use App\Models\Petition;
use App\Models\PetitionType;
use App\ValueObjects\CalendarDate;
use App\ValueObjects\PetitionEventData;
use App\ValueObjects\WizardEventCollection;
use App\View\Components\PetitionEvents\Table;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ViewErrorBag;
use Tests\Feature\FeatureTestCase;

class TableTest extends FeatureTestCase
{
    public function testReceiptOfAppealNotTimelyShowsTheCourtRulingReferenceWithItsLabel(): void
    {
        $html = $this->renderTable(new PetitionEventData(
            type: PetitionEventType::RECEIPT_APPEAL_NOT_TIMELY,
            date: CalendarDate::create('2026-04-15'),
            createdAt: CarbonImmutable::now(),
            courtRulingReference: 'ECLI:NL:RBDHA:2026:1234',
        ));

        $this->assertStringContainsString('Kenmerk: ECLI:NL:RBDHA:2026:1234', $html);
    }

    public function testReceiptOfAppealNotTimelyWithoutCourtRulingReferenceShowsNoReference(): void
    {
        $html = $this->renderTable(new PetitionEventData(
            type: PetitionEventType::RECEIPT_APPEAL_NOT_TIMELY,
            date: CalendarDate::create('2026-04-15'),
            createdAt: CarbonImmutable::now(),
        ));

        $this->assertStringNotContainsString('Kenmerk:', $html);
    }

    public function testOtherReasoningIsShownWithoutLabel(): void
    {
        $html = $this->renderTable(new PetitionEventData(
            type: PetitionEventType::FINAL_RESULT,
            date: CalendarDate::create('2026-04-15'),
            createdAt: CarbonImmutable::now(),
            reasoning: 'Een toelichting',
        ));

        $this->assertStringContainsString('Een toelichting', $html);
        $this->assertStringNotContainsString('Kenmerk:', $html);
    }

    private function renderTable(PetitionEventData $event): string
    {
        $petitionType = PetitionType::factory()->create(['type' => PetitionVariant::BEZWAAR]);
        $petition = Petition::factory()->for($petitionType)->create();
        View::share('errors', new ViewErrorBag());

        return (string) $this->component(Table::class, [
            'events' => new WizardEventCollection(new Collection([$event])),
            'petition' => $petition,
        ]);
    }
}
