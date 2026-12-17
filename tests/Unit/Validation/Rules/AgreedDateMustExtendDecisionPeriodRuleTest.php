<?php

declare(strict_types=1);

namespace Tests\Unit\Validation\Rules;

use App\Enums\PetitionEventType;
use App\Services\DerivedState;
use App\Services\ValidationResult;
use App\Validation\Rules\AgreedDateMustExtendDecisionPeriodRule;
use App\ValueObjects\CalendarDate;
use App\ValueObjects\PetitionEventData;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Helpers\FakeLegalTermDeadlineCalculator;
use Tests\TestCase;

use function __;
use function collect;

class AgreedDateMustExtendDecisionPeriodRuleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Hemelvaartsdag
        FakeLegalTermDeadlineCalculator::bind($this->app, ['2026-05-14']);
    }

    /**
     * A Woo-verzoek received on 2026-04-01: the statutory term ends on Wednesday 04-29.
     *
     * @return array<string, array{string, ?string}>
     */
    public static function agreedDateProvider(): array
    {
        return [
            'before the last day' => ['2026-04-20', '29-04-2026'],
            'on the last day' => ['2026-04-29', '29-04-2026'],
            'the working day after the last day' => ['2026-04-30', null],
        ];
    }

    #[Test]
    #[DataProvider('agreedDateProvider')]
    public function testAgreedDateMustBeAfterTheLastDayArt415Lid2Awb(string $agreedDate, ?string $lastDay): void
    {
        $result = $this->validate($agreedDate, []);

        $this->assertSame($lastDay === null ? null : $this->notAfter($lastDay), $result?->getErrors());
    }

    #[Test]
    public function testAgreedDateMustBeAfterTheEndOfAVerdaging(): void
    {
        // The verdaging moves the last day to Wednesday 05-13.
        $verdaging = $this->event(PetitionEventType::ADJOURNMENT, '2026-04-05', 14);

        $this->assertSame($this->notAfter('13-05-2026'), $this->validate('2026-05-06', [$verdaging])?->getErrors());
        $this->assertNull($this->validate('2026-05-27', [$verdaging]));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonWorkingDayProvider(): array
    {
        return [
            'a Saturday' => ['2026-05-09'],
            'a Sunday' => ['2026-05-10'],
            'a public holiday' => ['2026-05-14'],
        ];
    }

    #[Test]
    #[DataProvider('nonWorkingDayProvider')]
    public function testAgreedDateMustBeAWorkingDayBecauseTheAtwDoesNotMoveIt(string $agreedDate): void
    {
        $this->assertSame(
            ['term_deadline' => __('term.validation.common.agreed_date_not_a_working_day')],
            $this->validate($agreedDate, [])?->getErrors(),
        );
    }

    #[Test]
    public function testPassesWithoutADecisionPeriod(): void
    {
        $result = new AgreedDateMustExtendDecisionPeriodRule()->validate(
            $this->event(PetitionEventType::MEETING_SCHEDULED, '2026-04-08', 1),
            new DerivedState()->addEvents(collect([])),
        );

        $this->assertNull($result);
    }

    /**
     * @param list<PetitionEventData> $otherEvents
     */
    private function validate(string $agreedDate, array $otherEvents): ?ValidationResult
    {
        $agreementDate = CalendarDate::create('2026-04-08');

        return new AgreedDateMustExtendDecisionPeriodRule()->validate(
            $this->event(PetitionEventType::MEETING_SCHEDULED, '2026-04-08', $agreementDate->diffInDays(CalendarDate::create($agreedDate))),
            new DerivedState()->addEvents(collect([
                $this->event(PetitionEventType::PETITION_RECEIVED, '2026-04-01', 28),
                ...$otherEvents,
            ])),
        );
    }

    /**
     * @return array<string, string>
     */
    private function notAfter(string $lastDay): array
    {
        return ['term_deadline' => __('term.validation.common.agreed_date_not_after_decision_period', ['deadline' => $lastDay])];
    }

    private function event(PetitionEventType $type, string $date, int $duration): PetitionEventData
    {
        return new PetitionEventData(
            type: $type,
            date: CalendarDate::create($date),
            createdAt: CarbonImmutable::now(),
            duration: $duration,
        );
    }
}
