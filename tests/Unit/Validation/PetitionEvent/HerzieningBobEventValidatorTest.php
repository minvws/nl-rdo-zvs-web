<?php

declare(strict_types=1);

namespace Tests\Unit\Validation\PetitionEvent;

use App\Enums\PetitionEventType;
use App\Services\DerivedState;
use App\Validation\PetitionEvent\PetitionEventRules;
use App\ValueObjects\CalendarDate;
use App\ValueObjects\PetitionEventData;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HerzieningBobEventValidatorTest extends TestCase
{
    #[Test]
    public function testBntReceiptWithinTheDecisionPeriodIsRejected(): void
    {
        // 14 days from 2025-01-01: the decision period runs until 2025-01-15.
        $result = PetitionEventRules::validate(
            PetitionEventType::RECEIPT_APPEAL_NOT_TIMELY,
            $this->bnt('2025-01-15'),
            $this->state(),
        );

        $this->assertFalse($result->isValid());
        $this->assertArrayHasKey('date', $result->getErrors());
    }

    #[Test]
    public function testBntReceiptAfterTheDecisionPeriodIsAccepted(): void
    {
        $result = PetitionEventRules::validate(
            PetitionEventType::RECEIPT_APPEAL_NOT_TIMELY,
            $this->bnt('2025-01-16'),
            $this->state(),
        );

        $this->assertTrue($result->isValid());
    }

    #[Test]
    public function testTheRevisedDecisionMustBeUnique(): void
    {
        $result = PetitionEventRules::validate(
            PetitionEventType::RECEIPT_OF_REVISED_DECISION,
            new PetitionEventData(
                type: PetitionEventType::RECEIPT_OF_REVISED_DECISION,
                date: CalendarDate::create('2025-02-01'),
                createdAt: CarbonImmutable::now()->addSecond(),
                duration: 14,
            ),
            $this->state(),
        );

        $this->assertFalse($result->isValid());
    }

    private function bnt(string $date): PetitionEventData
    {
        return new PetitionEventData(
            type: PetitionEventType::RECEIPT_APPEAL_NOT_TIMELY,
            date: CalendarDate::create($date),
            createdAt: CarbonImmutable::now()->addSecond(),
        );
    }

    private function state(): DerivedState
    {
        return new DerivedState()->addEvents(new Collection([
            new PetitionEventData(
                type: PetitionEventType::RECEIPT_OF_REVISED_DECISION,
                date: CalendarDate::create('2025-01-01'),
                createdAt: CarbonImmutable::now(),
                duration: 14,
            ),
        ]));
    }
}
