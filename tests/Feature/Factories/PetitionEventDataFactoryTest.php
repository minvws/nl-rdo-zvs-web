<?php

declare(strict_types=1);

namespace Tests\Feature\Factories;

use App\Enums\AdjournmentEndReason;
use App\Enums\PetitionEventType;
use App\Factories\PetitionEventDataFactory;
use App\Models\Petition;
use App\Models\PetitionEvent;
use App\ValueObjects\PetitionEventData;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\FeatureTestCase;

class PetitionEventDataFactoryTest extends FeatureTestCase
{
    #[Test]
    public function mapsPetitionEventModelToPetitionEventData(): void
    {
        $event = new PetitionEvent();
        $event->type = PetitionEventType::UNSPECIFIED_ADJOURNMENT_END;
        $event->date = CarbonImmutable::now()->toDateString();
        $event->created_at = CarbonImmutable::now()->subDay();
        $event->duration = 15;
        $event->penalties = [
            ['amount' => 2, 'duration' => 10],
            ['amount' => 4, 'duration' => 20],
        ];
        $event->suspension_type = null;
        $event->result_type = null;
        $event->hearing_form = null;
        $event->reasoning = AdjournmentEndReason::Withdrawal->value;

        $data = PetitionEventDataFactory::fromModel($event);

        $this->assertInstanceOf(PetitionEventData::class, $data);

        $arr = $data->toArray();

        $this->assertSame([
            ['amount' => 2, 'duration' => 10],
            ['amount' => 4, 'duration' => 20],
        ], $arr['penalties']);
        $this->assertInstanceOf(CarbonImmutable::class, $arr['created_at']);
        $this->assertArrayNotHasKey('hearing_form', $arr);
        $this->assertSame(AdjournmentEndReason::Withdrawal->value, $arr['reasoning']);
    }

    #[Test]
    public function mapsNullPenaltiesToEmptyArray(): void
    {
        $event = new PetitionEvent();
        $event->type = PetitionEventType::cases()[0];
        $event->date = CarbonImmutable::now()->toDateString();
        $event->created_at = CarbonImmutable::now();
        $event->duration = null;
        $event->penalties = null;

        $data = PetitionEventDataFactory::fromModel($event);

        $arr = $data->toArray();

        $this->assertSame([], $arr['penalties'] ?? []);
        $this->assertInstanceOf(CarbonImmutable::class, $arr['created_at']);
    }

    #[Test]
    public function itRoundTripsTheWithdrawalDurationThroughTheDatabase(): void
    {
        $petition = Petition::factory()->create();

        $stored = PetitionEvent::query()->create([
            'petition_id' => $petition->id,
            'type' => PetitionEventType::UNSPECIFIED_ADJOURNMENT->value,
            'date' => CarbonImmutable::now()->toDateString(),
            'duration' => 42,
            'withdrawal_duration' => 21,
        ]);

        $data = PetitionEventDataFactory::fromModel($stored->refresh());

        $this->assertSame(42, $data->duration);
        $this->assertSame(21, $data->withdrawalDuration);
    }

    #[Test]
    public function itRoundTripsTheCourtRulingReferenceThroughTheDatabase(): void
    {
        $petition = Petition::factory()->create();

        $stored = PetitionEvent::query()->create([
            'petition_id' => $petition->id,
            'type' => PetitionEventType::RECEIPT_APPEAL_NOT_TIMELY->value,
            'date' => CarbonImmutable::now()->toDateString(),
            'court_ruling_reference' => 'ECLI:NL:RBDHA:2025:1234',
        ]);

        $data = PetitionEventDataFactory::fromModel($stored->refresh());

        $this->assertSame('ECLI:NL:RBDHA:2025:1234', $data->courtRulingReference);
    }
}
