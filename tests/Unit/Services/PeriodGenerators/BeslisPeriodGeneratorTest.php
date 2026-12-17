<?php

declare(strict_types=1);

namespace Tests\Unit\Services\PeriodGenerators;

use App\Enums\DecisionPeriodType;
use App\Enums\PetitionEventType;
use App\Enums\SuspensionType;
use App\Enums\TermType;
use App\Services\PeriodGenerators\BeslisPeriodGenerator;
use App\ValueObjects\CalendarDate;
use App\ValueObjects\EventCalendar;
use App\ValueObjects\EventCalendarDay;
use App\ValueObjects\PetitionEventData;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Helpers\FakeLegalTermDeadlineCalculator;
use Tests\Helpers\InspectsEventCalendar;
use Tests\TestCase;

use function array_fill_keys;
use function collect;
use function count;
use function range;
use function sprintf;

class BeslisPeriodGeneratorTest extends TestCase
{
    use InspectsEventCalendar;

    protected function setUp(): void
    {
        parent::setUp();

        FakeLegalTermDeadlineCalculator::bind($this->app);
    }

    /**
     * @return array<string, array{list<PetitionEventData>}>
     */
    public static function withoutDecisionPeriodProvider(): array
    {
        return [
            'no receipt' => [
                [
                    self::event(PetitionEventType::PRIMARY_DECISION, '2025-01-01', 42),
                ],
            ],
            'only an extending event' => [
                [
                    self::event(PetitionEventType::ADJOURNMENT, '2025-01-01', 42),
                ],
            ],
            'a receipt without a term' => [
                [
                    self::event(PetitionEventType::RECEIPT_OF_OBJECTION, '2025-01-01', null),
                ],
            ],
            'a receipt with a term of zero days' => [
                [
                    self::event(PetitionEventType::RECEIPT_OF_OBJECTION, '2025-01-01', 0),
                    self::event(PetitionEventType::ADJOURNMENT, '2025-01-02', 42),
                ],
            ],
            'a receipt with a negative term' => [
                [
                    self::event(PetitionEventType::PETITION_RECEIVED, '2025-01-01', -1),
                ],
            ],
        ];
    }

    /**
     * @param list<PetitionEventData> $events
     */
    #[Test]
    #[DataProvider('withoutDecisionPeriodProvider')]
    public function testGeneratesNothingWithoutADecisionPeriod(array $events): void
    {
        $this->assertEmpty($this->generateCalendar($events)->all());
    }

    /**
     * @return array<string, array{PetitionEventType}>
     */
    public static function receiptTypeProvider(): array
    {
        return [
            'bezwaar' => [PetitionEventType::RECEIPT_OF_OBJECTION],
            'woo-verzoek' => [PetitionEventType::PETITION_RECEIVED],
            'klacht' => [PetitionEventType::RECEIPT_OF_COMPLAINT],
        ];
    }

    #[Test]
    #[DataProvider('receiptTypeProvider')]
    public function testEveryReceiptStartsTheDecisionPeriodTheDayAfter(PetitionEventType $receiptType): void
    {
        $calendar = $this->generateCalendar([
            self::event($receiptType, '2025-01-01', 2),
        ]);

        $this->assertSame(['2025-01-02', '2025-01-03'], $this->budgetDates($calendar, TermType::DECISION_PERIOD));
        $this->assertSame(['2025-01-03'], $this->deadlineDates($calendar, TermType::DECISION_PERIOD));
        $this->assertCount(2, $calendar->all());
    }

    /**
     * 2025-01-01 is a Wednesday; 01-04/05 and 01-11/12 are weekends.
     *
     * @return array<string, array{
     *     receipt: string,
     *     term: int,
     *     objectionPeriod: list<string>,
     *     suspendedDays: list<string>,
     *     frozenDays: list<string>,
     *     holidays: list<string>,
     *     budgetDays: list<string>,
     *     atwDays: list<string>,
     *     deadline: string,
     * }>
     */
    public static function statutoryTermProvider(): array
    {
        $case = static fn(array $overrides): array => [
            'receipt' => '2025-01-01',
            'term' => 2,
            'objectionPeriod' => [],
            'suspendedDays' => [],
            'frozenDays' => [],
            'holidays' => [],
            'budgetDays' => ['2025-01-02', '2025-01-03'],
            'atwDays' => [],
            'deadline' => '2025-01-03',
            ...$overrides,
        ];

        return [
            'term ending on a working day' => $case([]),
            'a term of a single day' => $case([
                'term' => 1,
                'budgetDays' => ['2025-01-02'],
                'deadline' => '2025-01-02',
            ]),
            'term ending on a Saturday moves to Monday' => $case([
                'term' => 3,
                'budgetDays' => self::dateRange('2025-01-02', '2025-01-04'),
                'atwDays' => ['2025-01-04', '2025-01-05'],
                'deadline' => '2025-01-06',
            ]),
            'term ending on a public holiday moves to the next day' => $case([
                'term' => 5,
                'holidays' => ['2025-01-06'],
                'budgetDays' => self::dateRange('2025-01-02', '2025-01-06'),
                'atwDays' => ['2025-01-06'],
                'deadline' => '2025-01-07',
            ]),
            'christmas days at the turn of the year' => $case([
                'receipt' => '2024-12-20',
                'term' => 5,
                'holidays' => ['2024-12-25', '2024-12-26'],
                'budgetDays' => self::dateRange('2024-12-21', '2024-12-25'),
                'atwDays' => ['2024-12-25', '2024-12-26'],
                'deadline' => '2024-12-27',
            ]),
            'a term crossing a leap day' => $case([
                'receipt' => '2024-02-27',
                'term' => 3,
                'budgetDays' => ['2024-02-28', '2024-02-29', '2024-03-01'],
                'deadline' => '2024-03-01',
            ]),
            'the default term of six weeks' => $case([
                'term' => 42,
                'budgetDays' => self::dateRange('2025-01-02', '2025-02-12'),
                'deadline' => '2025-02-12',
            ]),
            'a receipt after the objection period starts the day after the receipt' => $case([
                'receipt' => '2025-01-07',
                'objectionPeriod' => self::dateRange('2025-01-01', '2025-01-05'),
                'budgetDays' => ['2025-01-08', '2025-01-09'],
                'deadline' => '2025-01-09',
            ]),
            'a receipt during the objection period waits for it to finish' => $case([
                'receipt' => '2025-01-03',
                'objectionPeriod' => self::dateRange('2025-01-01', '2025-01-05'),
                'budgetDays' => ['2025-01-06', '2025-01-07'],
                'deadline' => '2025-01-07',
            ]),
            'a receipt on the last day of the objection period' => $case([
                'receipt' => '2025-01-05',
                'objectionPeriod' => self::dateRange('2025-01-01', '2025-01-05'),
                'budgetDays' => ['2025-01-06', '2025-01-07'],
                'deadline' => '2025-01-07',
            ]),
            'suspended days do not spend budget' => $case([
                'receipt' => '2025-01-05',
                'term' => 3,
                'suspendedDays' => ['2025-01-07', '2025-01-08'],
                'budgetDays' => ['2025-01-06', '2025-01-09', '2025-01-10'],
                'deadline' => '2025-01-10',
            ]),
            'suspended days before the term change nothing' => $case([
                'suspendedDays' => ['2024-12-30', '2024-12-31'],
            ]),
            'frozen days do not spend budget' => $case([
                'receipt' => '2025-01-05',
                'term' => 3,
                'frozenDays' => ['2025-01-07'],
                'budgetDays' => ['2025-01-06', '2025-01-08', '2025-01-09'],
                'deadline' => '2025-01-09',
            ]),
            'suspended and frozen days pushing the last day onto a weekend' => $case([
                'suspendedDays' => ['2025-01-02'],
                'frozenDays' => ['2025-01-03'],
                'budgetDays' => ['2025-01-04', '2025-01-05'],
                'atwDays' => ['2025-01-05'],
                'deadline' => '2025-01-06',
            ]),
        ];
    }

    /**
     * @param list<string> $objectionPeriod
     * @param list<string> $suspendedDays
     * @param list<string> $frozenDays
     * @param list<string> $holidays
     * @param list<string> $budgetDays
     * @param list<string> $atwDays
     */
    #[Test]
    #[DataProvider('statutoryTermProvider')]
    public function testStatutoryTerm(
        string $receipt,
        int $term,
        array $objectionPeriod,
        array $suspendedDays,
        array $frozenDays,
        array $holidays,
        array $budgetDays,
        array $atwDays,
        string $deadline,
    ): void {
        FakeLegalTermDeadlineCalculator::bind($this->app, $holidays);

        $calendar = new EventCalendar();
        foreach ($objectionPeriod as $date) {
            $calendar->upsertDay(CalendarDate::create($date), ['applicableTerm' => TermType::OBJECTION_PERIOD->value]);
        }
        foreach ($suspendedDays as $date) {
            $calendar->upsertDay(CalendarDate::create($date), ['suspensionType' => SuspensionType::SUSPENSION]);
        }
        foreach ($frozenDays as $date) {
            $calendar->upsertDay(CalendarDate::create($date), ['isUnspecifiedAdjournment' => true]);
        }

        $calendar = $this->generateCalendar([
            self::event(PetitionEventType::RECEIPT_OF_OBJECTION, $receipt, $term),
        ], $calendar);

        $decisionPeriod = TermType::DECISION_PERIOD;
        $this->assertSame($budgetDays, $this->budgetDates($calendar, $decisionPeriod));
        $this->assertSame([$budgetDays[0]], $this->firstDayOfBudgetDates($calendar, $decisionPeriod));
        $this->assertSame($atwDays, $this->atwDates($calendar, $decisionPeriod));
        $this->assertSame([$deadline], $this->deadlineDates($calendar, $decisionPeriod));
        $this->assertSame([$deadline], $this->lastDayOfBudgetDates($calendar, $decisionPeriod));

        // The decision period runs without gaps up to the deadline; days that do not spend budget
        // before the first budget day still belong to it.
        $decisionPeriodDays = $this->datesWhere(
            $calendar,
            static fn(EventCalendarDay $day): bool => $day->applicableTerm === $decisionPeriod->value,
        );
        $this->assertSame(self::dateRange($decisionPeriodDays[0], $deadline), $decisionPeriodDays);
        $this->assertLessThanOrEqual($budgetDays[0], $decisionPeriodDays[0]);
        $this->assertSame(
            count($this->datesWhere(
                $calendar,
                static fn(EventCalendarDay $day): bool => $day->suspensionType instanceof SuspensionType
                    && $day->applicableTerm === $decisionPeriod->value,
            )),
            $calendar->totalDaysSuspended,
        );

        foreach ($objectionPeriod as $date) {
            $this->assertSame(TermType::OBJECTION_PERIOD->value, $calendar->findDay(CalendarDate::create($date))?->applicableTerm);
        }
    }

    #[Test]
    public function testHerzieningBobDeadlineIsNotMovedToAWorkingDay(): void
    {
        // 2025-01-01 is a Wednesday, so a term of 3 days ends on Saturday 2025-01-04
        $calendar = $this->generateCalendar([
            self::event(PetitionEventType::RECEIPT_OF_REVISED_DECISION, '2025-01-01', 3),
        ]);

        $this->assertSame(self::dateRange('2025-01-02', '2025-01-04'), $this->budgetDates($calendar, TermType::DECISION_PERIOD));
        $this->assertSame([], $this->atwDates($calendar, TermType::DECISION_PERIOD));
        $this->assertSame(['2025-01-04'], $this->deadlineDates($calendar, TermType::DECISION_PERIOD));
    }

    #[Test]
    public function testHerzieningBobDeadlineIsNotMovedOverAPublicHoliday(): void
    {
        FakeLegalTermDeadlineCalculator::bind($this->app, ['2025-01-06']);

        $calendar = $this->generateCalendar([
            self::event(PetitionEventType::RECEIPT_OF_REVISED_DECISION, '2025-01-01', 5),
        ]);

        $this->assertSame([], $this->atwDates($calendar, TermType::DECISION_PERIOD));
        $this->assertSame(['2025-01-06'], $this->deadlineDates($calendar, TermType::DECISION_PERIOD));
    }

    /**
     * @return array<string, array{PetitionEventType, DecisionPeriodType}>
     */
    public static function extendingEventTypeProvider(): array
    {
        return [
            'verdaging' => [PetitionEventType::ADJOURNMENT, DecisionPeriodType::ADJOURNMENT],
            'commissiezitting' => [PetitionEventType::COMMITTEE_HEARING_DETERMINED, DecisionPeriodType::COMMITTEE_HEARING],
        ];
    }

    #[Test]
    #[DataProvider('extendingEventTypeProvider')]
    public function testExtendingEventStartsAfterTheStatutoryTerm(
        PetitionEventType $extendingEvent,
        DecisionPeriodType $expectedType,
    ): void {
        // Statutory 01-02 to Tuesday 01-07, the extension registered on 01-03 runs from 01-08 to Monday 01-13.
        $calendar = $this->generateCalendar([
            self::event(PetitionEventType::RECEIPT_OF_OBJECTION, '2025-01-01', 6),
            self::event($extendingEvent, '2025-01-03', 6),
        ]);

        $this->assertDecisionPeriodTypes([
            '2025-01-02' => DecisionPeriodType::STATUTORY,
            '2025-01-03' => DecisionPeriodType::STATUTORY,
            '2025-01-07' => DecisionPeriodType::STATUTORY,
            '2025-01-08' => $expectedType,
            '2025-01-13' => $expectedType,
        ], $calendar);
        $this->assertSame(['2025-01-02', '2025-01-08'], $this->firstDayOfBudgetDates($calendar, TermType::DECISION_PERIOD));
        $this->assertSame(['2025-01-07', '2025-01-13'], $this->lastDayOfBudgetDates($calendar, TermType::DECISION_PERIOD));
        $this->assertSame(self::dateRange('2025-01-02', '2025-01-13'), $this->budgetDates($calendar, TermType::DECISION_PERIOD));
        $this->assertSame(['2025-01-13'], $this->deadlines($calendar));
        $this->assertSame([], $this->originalDeadlines($calendar));
    }

    #[Test]
    public function testVerdagingRegisteredDuringTheStatutoryTermStartsWhenItEnds(): void
    {
        // The example of the issue: the statutory term ends on Monday 2026-04-20 and the verdaging
        // registered on 2026-04-11 runs from 04-21 up to and including Monday 2026-06-01.
        $calendar = $this->generateCalendar([
            self::event(PetitionEventType::RECEIPT_OF_OBJECTION, '2026-03-09', 42),
            self::event(PetitionEventType::ADJOURNMENT, '2026-04-11', 42),
        ]);

        $this->assertDecisionPeriodTypes([
            '2026-04-11' => DecisionPeriodType::STATUTORY,
            '2026-04-20' => DecisionPeriodType::STATUTORY,
            '2026-04-21' => DecisionPeriodType::ADJOURNMENT,
            '2026-06-01' => DecisionPeriodType::ADJOURNMENT,
        ], $calendar);
        $this->assertSame(['2026-03-10', '2026-04-21'], $this->firstDayOfBudgetDates($calendar, TermType::DECISION_PERIOD));
        $this->assertSame(['2026-06-01'], $this->deadlines($calendar));
    }

    #[Test]
    public function testAfspraakEndsOnTheAgreedDate(): void
    {
        // Statutory 01-02 to Tuesday 01-07. Agreed on 01-03 that the term runs to Friday 01-17.
        $calendar = $this->generateCalendar([
            self::event(PetitionEventType::RECEIPT_OF_OBJECTION, '2025-01-01', 6),
            self::event(PetitionEventType::MEETING_SCHEDULED, '2025-01-03', 14),
        ]);

        $this->assertDecisionPeriodTypes([
            '2025-01-07' => DecisionPeriodType::STATUTORY,
            '2025-01-08' => DecisionPeriodType::MEETING_SCHEDULED,
            '2025-01-17' => DecisionPeriodType::MEETING_SCHEDULED,
        ], $calendar);
        $this->assertSame(['2025-01-02', '2025-01-08'], $this->firstDayOfBudgetDates($calendar, TermType::DECISION_PERIOD));
        $this->assertSame(['2025-01-07', '2025-01-17'], $this->lastDayOfBudgetDates($calendar, TermType::DECISION_PERIOD));
        $this->assertSame(['2025-01-17'], $this->deadlines($calendar));
        $this->assertNull($calendar->findDay(CalendarDate::create('2025-01-18')));
    }

    #[Test]
    public function testAgreedDateOnASaturdayIsNotMovedByTheAtw(): void
    {
        $calendar = $this->generateCalendar([
            self::event(PetitionEventType::RECEIPT_OF_OBJECTION, '2025-01-01', 6),
            self::event(PetitionEventType::MEETING_SCHEDULED, '2025-01-03', 15),
        ]);

        $this->assertSame([], $this->atwDates($calendar, TermType::DECISION_PERIOD));
        $this->assertSame(['2025-01-18'], $this->deadlines($calendar));
        $this->assertNull($calendar->findDay(CalendarDate::create('2025-01-19')));
    }

    #[Test]
    public function testVerdagingAfterAnAgreedDateOnASaturdayStartsOnSunday(): void
    {
        // The agreed date is Saturday 01-18, so the verdaging takes Sunday 01-19 to Tuesday 01-21.
        $calendar = $this->generateCalendar([
            self::event(PetitionEventType::RECEIPT_OF_OBJECTION, '2025-01-01', 6),
            self::event(PetitionEventType::MEETING_SCHEDULED, '2025-01-03', 15),
            self::event(PetitionEventType::ADJOURNMENT, '2025-01-06', 3),
        ]);

        $this->assertSame([], $this->atwDates($calendar, TermType::DECISION_PERIOD));
        $this->assertDecisionPeriodTypes([
            '2025-01-18' => DecisionPeriodType::MEETING_SCHEDULED,
            '2025-01-19' => DecisionPeriodType::ADJOURNMENT,
            '2025-01-21' => DecisionPeriodType::ADJOURNMENT,
        ], $calendar);
        $this->assertSame(['2025-01-21'], $this->deadlines($calendar));
    }

    #[Test]
    public function testAgreedDateNotAfterTheStatutoryTermChangesNothing(): void
    {
        // The statutory term ends on Tuesday 01-07; the agreed date is 01-07 itself.
        $calendar = $this->generateCalendar([
            self::event(PetitionEventType::RECEIPT_OF_OBJECTION, '2025-01-01', 6),
            self::event(PetitionEventType::MEETING_SCHEDULED, '2025-01-03', 4),
        ]);

        $this->assertDecisionPeriodTypes(['2025-01-07' => DecisionPeriodType::STATUTORY], $calendar);
        $this->assertSame(['2025-01-07'], $this->deadlines($calendar));
        $this->assertNull($calendar->findDay(CalendarDate::create('2025-01-08')));
    }

    #[Test]
    public function testAgreedDateIsTheDayAfterTheStatutoryTerm(): void
    {
        $calendar = $this->generateCalendar([
            self::event(PetitionEventType::RECEIPT_OF_OBJECTION, '2025-01-01', 6),
            self::event(PetitionEventType::MEETING_SCHEDULED, '2025-01-03', 5),
        ]);

        $this->assertDecisionPeriodTypes(['2025-01-08' => DecisionPeriodType::MEETING_SCHEDULED], $calendar);
        $this->assertSame(['2025-01-08'], $this->deadlines($calendar));
    }

    #[Test]
    public function testSuspendedDaysMoveTheAgreedDate(): void
    {
        $calendar = new EventCalendar();
        $calendar->upsertDay(CalendarDate::create('2025-01-08'), ['suspensionType' => SuspensionType::SUSPENSION]);

        $calendar = $this->generateCalendar([
            self::event(PetitionEventType::RECEIPT_OF_OBJECTION, '2025-01-01', 6),
            self::event(PetitionEventType::MEETING_SCHEDULED, '2025-01-03', 7),
        ], $calendar);

        $this->assertFalse($calendar->findDay(CalendarDate::create('2025-01-08'))->isBudgetDay);
        $this->assertDecisionPeriodTypes(['2025-01-08' => DecisionPeriodType::MEETING_SCHEDULED], $calendar);
        $this->assertSame(['2025-01-02', '2025-01-09'], $this->firstDayOfBudgetDates($calendar, TermType::DECISION_PERIOD));
        // The agreed Friday 01-10 moves one day to Saturday 01-11, and the ATW does not move it further.
        $this->assertSame(['2025-01-11'], $this->deadlines($calendar));
    }

    #[Test]
    public function testVerdagingAfterAnAfspraakStartsTheDayAfterTheAgreedDate(): void
    {
        // The agreed date is Friday 01-17, so the verdaging takes 01-18 to Monday 01-20.
        $calendar = $this->generateCalendar([
            self::event(PetitionEventType::RECEIPT_OF_OBJECTION, '2025-01-01', 6),
            self::event(PetitionEventType::MEETING_SCHEDULED, '2025-01-03', 14),
            self::event(PetitionEventType::ADJOURNMENT, '2025-01-10', 3),
        ]);

        $this->assertDecisionPeriodTypes([
            '2025-01-17' => DecisionPeriodType::MEETING_SCHEDULED,
            '2025-01-18' => DecisionPeriodType::ADJOURNMENT,
            '2025-01-20' => DecisionPeriodType::ADJOURNMENT,
        ], $calendar);
        $this->assertSame(['2025-01-02', '2025-01-08', '2025-01-18'], $this->firstDayOfBudgetDates($calendar, TermType::DECISION_PERIOD));
        $this->assertSame(['2025-01-20'], $this->deadlines($calendar));
    }

    #[Test]
    public function testExtendingEventWithoutDurationAddsNoDays(): void
    {
        $calendar = $this->generateCalendar([
            self::event(PetitionEventType::RECEIPT_OF_OBJECTION, '2025-01-01', 5),
            self::event(PetitionEventType::ADJOURNMENT, '2025-01-02', null),
        ]);

        $this->assertDecisionPeriodTypes(['2025-01-06' => DecisionPeriodType::STATUTORY], $calendar);
        $this->assertTrue($calendar->findDay(CalendarDate::create('2025-01-06'))->isDeadline);
        $this->assertNull($calendar->findDay(CalendarDate::create('2025-01-07')));
    }

    #[Test]
    public function testExtendingEventWithoutDurationDoesNotStopLaterOnes(): void
    {
        $calendar = $this->generateCalendar([
            self::event(PetitionEventType::RECEIPT_OF_OBJECTION, '2025-01-01', 2),
            self::event(PetitionEventType::ADJOURNMENT, '2025-01-02', null),
            self::event(PetitionEventType::COMMITTEE_HEARING_DETERMINED, '2025-01-03', 2),
        ]);

        $this->assertDecisionPeriodTypes([
            '2025-01-03' => DecisionPeriodType::STATUTORY,
            '2025-01-04' => DecisionPeriodType::COMMITTEE_HEARING,
            '2025-01-05' => DecisionPeriodType::COMMITTEE_HEARING,
        ], $calendar);
        $this->assertSame(['2025-01-06'], $this->deadlines($calendar));
    }

    /**
     * 2025-01-01 is a Wednesday. A statutory term of 3 days ends on Saturday 01-04.
     *
     * @return array<string, array{list<string>, list<string>, string, list<string>, string}>
     */
    public static function statutoryLastDayOnANonWorkingDayProvider(): array
    {
        return [
            'a weekend' => [[], ['2025-01-04', '2025-01-05'], '2025-01-06', ['2025-01-07', '2025-01-08'], '2025-01-08'],
            'a weekend followed by a public holiday' => [
                ['2025-01-06'],
                ['2025-01-04', '2025-01-05', '2025-01-06'],
                '2025-01-07',
                ['2025-01-08', '2025-01-09'],
                '2025-01-09',
            ],
        ];
    }

    /**
     * @param list<string> $holidays
     * @param list<string> $atwDays
     * @param list<string> $verdagingDays
     */
    #[Test]
    #[DataProvider('statutoryLastDayOnANonWorkingDayProvider')]
    public function testVerdagingStartsAfterTheNextWorkingDay(
        array $holidays,
        array $atwDays,
        string $statutoryLastDay,
        array $verdagingDays,
        string $deadline,
    ): void {
        FakeLegalTermDeadlineCalculator::bind($this->app, $holidays);

        $calendar = $this->generateCalendar([
            self::event(PetitionEventType::RECEIPT_OF_OBJECTION, '2025-01-01', 3),
            self::event(PetitionEventType::ADJOURNMENT, '2025-01-03', 2),
        ]);

        $this->assertSame($atwDays, $this->atwDates($calendar, TermType::DECISION_PERIOD));
        $this->assertDecisionPeriodTypes([
            ...array_fill_keys([...$atwDays, $statutoryLastDay], DecisionPeriodType::STATUTORY),
            ...array_fill_keys($verdagingDays, DecisionPeriodType::ADJOURNMENT),
        ], $calendar);
        $this->assertSame(['2025-01-02', $verdagingDays[0]], $this->firstDayOfBudgetDates($calendar, TermType::DECISION_PERIOD));
        $this->assertSame([$statutoryLastDay, $deadline], $this->lastDayOfBudgetDates($calendar, TermType::DECISION_PERIOD));
        $this->assertSame([$deadline], $this->deadlines($calendar));
    }

    #[Test]
    public function testHerzieningBobExtensionStartsRightAfterTheStatutoryLastDay(): void
    {
        // The statutory term ends on Saturday 01-04 and does not move, so the verdaging takes 01-05 and 01-06.
        $calendar = $this->generateCalendar([
            self::event(PetitionEventType::RECEIPT_OF_REVISED_DECISION, '2025-01-01', 3),
            self::event(PetitionEventType::ADJOURNMENT, '2025-01-03', 2),
        ]);

        $this->assertSame([], $this->atwDates($calendar, TermType::DECISION_PERIOD));
        $this->assertDecisionPeriodTypes([
            '2025-01-04' => DecisionPeriodType::STATUTORY,
            '2025-01-05' => DecisionPeriodType::ADJOURNMENT,
            '2025-01-06' => DecisionPeriodType::ADJOURNMENT,
        ], $calendar);
        $this->assertSame(['2025-01-06'], $this->deadlines($calendar));
    }

    #[Test]
    public function testTheLastDayOfAnExtensionMovesToAWorkingDay(): void
    {
        // The statutory term ends on Friday 01-03; the committee hearing takes Saturday 01-04, which moves to Monday 01-06.
        $calendar = $this->generateCalendar([
            self::event(PetitionEventType::RECEIPT_OF_OBJECTION, '2025-01-01', 2),
            self::event(PetitionEventType::COMMITTEE_HEARING_DETERMINED, '2025-01-02', 1),
        ]);

        $this->assertFalse($calendar->findDay(CalendarDate::create('2025-01-03'))->isATW);
        $this->assertSame(['2025-01-04', '2025-01-05'], $this->atwDates($calendar, TermType::DECISION_PERIOD));
        $this->assertDecisionPeriodTypes([
            '2025-01-04' => DecisionPeriodType::COMMITTEE_HEARING,
            '2025-01-06' => DecisionPeriodType::COMMITTEE_HEARING,
        ], $calendar);
        $this->assertSame(['2025-01-06'], $this->deadlines($calendar));
    }

    #[Test]
    public function testCommissiezittingRegisteredAfterAVerdagingStillFollowsTheStatutoryTermArt710Lid1Awb(): void
    {
        // Statutory 01-02 to Tuesday 01-07, the committee hearing 01-08 and Thursday 01-09. The
        // verdaging follows on 01-10 to Sunday 01-12, which moves to Monday 01-13.
        $calendar = $this->generateCalendar([
            self::event(PetitionEventType::RECEIPT_OF_OBJECTION, '2025-01-01', 6),
            self::event(PetitionEventType::COMMITTEE_HEARING_DETERMINED, '2025-01-09', 2),
            self::event(PetitionEventType::ADJOURNMENT, '2025-01-03', 3),
        ]);

        $this->assertDecisionPeriodTypes([
            '2025-01-07' => DecisionPeriodType::STATUTORY,
            '2025-01-08' => DecisionPeriodType::COMMITTEE_HEARING,
            '2025-01-09' => DecisionPeriodType::COMMITTEE_HEARING,
            '2025-01-10' => DecisionPeriodType::ADJOURNMENT,
            '2025-01-13' => DecisionPeriodType::ADJOURNMENT,
        ], $calendar);
        $this->assertSame(['2025-01-02', '2025-01-08', '2025-01-10'], $this->firstDayOfBudgetDates($calendar, TermType::DECISION_PERIOD));
        $this->assertSame(['2025-01-13'], $this->deadlines($calendar));
    }

    #[Test]
    public function testCommissiezittingRegisteredAfterTheStatutoryTermStillExtendsItArt710Lid1Awb(): void
    {
        // Statutory 01-02 to Tuesday 01-07, the committee hearing registered on 01-10 takes 01-08 to Monday 01-13.
        $calendar = $this->generateCalendar([
            self::event(PetitionEventType::RECEIPT_OF_OBJECTION, '2025-01-01', 6),
            self::event(PetitionEventType::COMMITTEE_HEARING_DETERMINED, '2025-01-10', 6),
        ]);

        $this->assertDecisionPeriodTypes([
            '2025-01-08' => DecisionPeriodType::COMMITTEE_HEARING,
            '2025-01-13' => DecisionPeriodType::COMMITTEE_HEARING,
        ], $calendar);
        $this->assertSame(['2025-01-13'], $this->deadlines($calendar));
    }

    #[Test]
    public function testCommissiezittingMakesTwelveWeeksWithoutAtwAfterSixWeeksArt710Lid1Awb(): void
    {
        FakeLegalTermDeadlineCalculator::bind($this->app, ['2026-04-27']);

        // Six weeks end on Koningsdag, Monday 2026-04-27. Twelve weeks run on without a stop and end
        // on Monday 2026-06-08, not on Tuesday 06-09.
        $calendar = $this->generateCalendar([
            self::event(PetitionEventType::RECEIPT_OF_OBJECTION, '2026-03-16', 42),
            self::event(PetitionEventType::COMMITTEE_HEARING_DETERMINED, '2026-04-01', 42),
        ]);

        $this->assertSame([], $this->atwDates($calendar, TermType::DECISION_PERIOD));
        $this->assertDecisionPeriodTypes([
            '2026-04-27' => DecisionPeriodType::STATUTORY,
            '2026-04-28' => DecisionPeriodType::COMMITTEE_HEARING,
            '2026-06-08' => DecisionPeriodType::COMMITTEE_HEARING,
        ], $calendar);
        $this->assertSame(['2026-06-08'], $this->deadlines($calendar));
    }

    #[Test]
    public function testSuspendedAndFrozenDaysShiftTheVerdagingLikeTheStatutoryTerm(): void
    {
        $calendar = new EventCalendar();
        $calendar->upsertDay(CalendarDate::create('2025-01-04'), ['suspensionType' => SuspensionType::SUSPENSION]);
        $calendar->upsertDay(CalendarDate::create('2025-01-05'), ['suspensionType' => SuspensionType::SUSPENSION]);
        $calendar->upsertDay(CalendarDate::create('2025-01-07'), ['isUnspecifiedAdjournment' => true]);

        // The statutory days are 01-02 and 01-03, the verdaging days 01-06, 01-08 and 01-09.
        $calendar = $this->generateCalendar([
            self::event(PetitionEventType::RECEIPT_OF_OBJECTION, '2025-01-01', 2),
            self::event(PetitionEventType::ADJOURNMENT, '2025-01-02', 3),
        ], $calendar);

        $this->assertSame(['2025-01-09'], $this->deadlines($calendar));
        $this->assertSame(2, $calendar->totalDaysSuspended);
        $this->assertDecisionPeriodTypes([
            '2025-01-03' => DecisionPeriodType::STATUTORY,
            '2025-01-04' => DecisionPeriodType::ADJOURNMENT,
            '2025-01-07' => DecisionPeriodType::ADJOURNMENT,
            '2025-01-09' => DecisionPeriodType::ADJOURNMENT,
        ], $calendar);
        $this->assertSame(
            ['2025-01-02', '2025-01-03', '2025-01-06', '2025-01-08', '2025-01-09'],
            $this->budgetDates($calendar, TermType::DECISION_PERIOD),
        );
        $this->assertSame(['2025-01-02', '2025-01-06'], $this->firstDayOfBudgetDates($calendar, TermType::DECISION_PERIOD));
    }

    #[Test]
    public function testExtendingEventInTheObjectionPeriodStartsAfterTheStatutoryTerm(): void
    {
        $calendar = new EventCalendar();
        foreach (range(1, 5) as $day) {
            $calendar->upsertDay(CalendarDate::create(sprintf('2025-01-%02d', $day)), [
                'applicableTerm' => TermType::OBJECTION_PERIOD->value,
            ]);
        }

        // The statutory term runs from 01-06 to 01-08, the committee hearing takes 01-09 and Friday 01-10.
        $calendar = $this->generateCalendar([
            self::event(PetitionEventType::RECEIPT_OF_OBJECTION, '2025-01-01', 3),
            self::event(PetitionEventType::COMMITTEE_HEARING_DETERMINED, '2025-01-04', 2),
        ], $calendar);

        $this->assertSame(TermType::OBJECTION_PERIOD->value, $calendar->findDay(CalendarDate::create('2025-01-05'))->applicableTerm);
        $this->assertDecisionPeriodTypes([
            '2025-01-06' => DecisionPeriodType::STATUTORY,
            '2025-01-08' => DecisionPeriodType::STATUTORY,
            '2025-01-09' => DecisionPeriodType::COMMITTEE_HEARING,
            '2025-01-10' => DecisionPeriodType::COMMITTEE_HEARING,
        ], $calendar);
        $this->assertSame(['2025-01-10'], $this->deadlines($calendar));
    }

    /**
     * @param array<int, PetitionEventData> $events
     */
    private function generateCalendar(array $events, ?EventCalendar $calendar = null): EventCalendar
    {
        $calendar ??= new EventCalendar();

        new BeslisPeriodGenerator()->generate(collect($events), $calendar);

        return $calendar;
    }

    private static function event(PetitionEventType $type, string $date, ?int $duration): PetitionEventData
    {
        return new PetitionEventData(
            type: $type,
            date: CalendarDate::create($date),
            createdAt: CarbonImmutable::now(),
            duration: $duration,
        );
    }

    /**
     * @return list<string>
     */
    private function deadlines(EventCalendar $calendar): array
    {
        return $this->datesWhere($calendar, static fn(EventCalendarDay $day): bool => $day->isDeadline);
    }

    /**
     * @return list<string>
     */
    private function originalDeadlines(EventCalendar $calendar): array
    {
        return $this->datesWhere($calendar, static fn(EventCalendarDay $day): bool => $day->isOriginalDeadline);
    }

    /**
     * @param array<string, DecisionPeriodType> $expectedTypes
     */
    private function assertDecisionPeriodTypes(array $expectedTypes, EventCalendar $calendar): void
    {
        foreach ($expectedTypes as $date => $expectedType) {
            $day = $calendar->findDay(CalendarDate::create($date));

            $this->assertSame(TermType::DECISION_PERIOD->value, $day?->applicableTerm, $date);
            $this->assertSame($expectedType, $day->decisionPeriodType, $date);
        }
    }
}
