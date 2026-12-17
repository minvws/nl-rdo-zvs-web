<?php

declare(strict_types=1);

namespace Tests\Unit\Validation\PetitionEvent;

use App\Enums\AdjournmentEndReason;
use App\Enums\PetitionEventType;
use App\Enums\TermType;
use App\Enums\UnspecifiedAdjournmentMode;
use App\Services\DerivedState;
use App\Validation\PetitionEvent\PetitionEventRules;
use App\ValueObjects\CalendarDate;
use App\ValueObjects\PetitionEventData;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

use function __;
use function lcfirst;

class AdjournmentValidatorTest extends TestCase
{
    #[Test]
    public function testValidAdjournment(): void
    {
        $events = Collection::make([
            new PetitionEventData(
                type: PetitionEventType::RECEIPT_OF_OBJECTION,
                date: CalendarDate::create('2025-01-02'),
                createdAt: CarbonImmutable::now(),
                duration: 5,
            ),
        ]);
        $state = new DerivedState()->addEvents($events);
        $state->buildCalendar();
        $decisionDay = null;
        foreach ($state->getCalendar() as $day) {
            if ($day->applicableTerm === TermType::DECISION_PERIOD->value) {
                $decisionDay = $day->date;
                break;
            }
        }
        $this->assertNotNull($decisionDay, 'Er is geen decision_period dag in de calendar');
        $event = new PetitionEventData(
            type: PetitionEventType::ADJOURNMENT,
            date: CalendarDate::create($decisionDay->toDateString()),
            createdAt: CarbonImmutable::now(),
        );
        $result = PetitionEventRules::validate(PetitionEventType::ADJOURNMENT, $event, $state);
        $this->assertTrue($result->isValid());
    }

    #[Test]
    public function testDateMustBeLatestEvent(): void
    {
        $events = Collection::make([
            new PetitionEventData(
                type: PetitionEventType::PRIMARY_DECISION,
                date: CalendarDate::create('2025-01-01'),
                createdAt: CarbonImmutable::now(),
            ),
            new PetitionEventData(
                type: PetitionEventType::RECEIPT_OF_OBJECTION,
                date: CalendarDate::create('2025-01-05'),
                createdAt: CarbonImmutable::now(),
            ),
        ]);
        $state = new DerivedState()->addEvents($events);
        $event = new PetitionEventData(
            type: PetitionEventType::ADJOURNMENT,
            date: CalendarDate::create('2025-01-03'),
            createdAt: CarbonImmutable::now(),
        );
        $result = PetitionEventRules::validate(PetitionEventType::ADJOURNMENT, $event, $state);
        $this->assertFalse($result->isValid());
        $this->assertArrayHasKey('date', $result->getErrors());
        $this->assertSame(
            __('term.validation.common.date_must_be_latest_event', ['event' => PetitionEventType::ADJOURNMENT->label()]),
            $result->getErrors()['date'],
        );
    }

    #[Test]
    public function testFailsWhenAdjournmentAlreadyExists(): void
    {
        $events = Collection::make([
            new PetitionEventData(
                type: PetitionEventType::PRIMARY_DECISION,
                date: CalendarDate::create('2025-01-01'),
                createdAt: CarbonImmutable::now(),
                duration: 42,
            ),
            new PetitionEventData(
                type: PetitionEventType::RECEIPT_OF_OBJECTION,
                date: CalendarDate::create('2025-01-05'),
                createdAt: CarbonImmutable::now(),
                duration: 42,
            ),
            new PetitionEventData(
                type: PetitionEventType::ADJOURNMENT,
                date: CalendarDate::create('2025-02-01'),
                createdAt: CarbonImmutable::now(),
            ),
        ]);
        $state = new DerivedState()->addEvents($events);
        $event = new PetitionEventData(
            type: PetitionEventType::ADJOURNMENT,
            date: CalendarDate::create('2025-02-10'),
            createdAt: CarbonImmutable::now(),
        );
        $result = PetitionEventRules::validate(PetitionEventType::ADJOURNMENT, $event, $state);
        $this->assertFalse($result->isValid());
        $this->assertArrayHasKey('general', $result->getErrors());
        $this->assertSame(
            __('term.validation.common.only_one_event_allowed', ['event' => PetitionEventType::ADJOURNMENT->label()]),
            $result->getErrors()['general'],
        );
    }

    #[Test]
    public function testDateCannotBeInObjectionPeriod(): void
    {
        // An adjournment may only be created during the decision period (beslistermijn)
        $events = Collection::make([
            new PetitionEventData(
                type: PetitionEventType::PRIMARY_DECISION,
                date: CalendarDate::create('2025-01-01'),
                createdAt: CarbonImmutable::now(),
                duration: 42,
            ),
            new PetitionEventData(
                type: PetitionEventType::RECEIPT_OF_OBJECTION,
                date: CalendarDate::create('2025-01-05'),
                createdAt: CarbonImmutable::now(),
                duration: 5,
            ),
        ]);
        $state = new DerivedState()->addEvents($events);
        $state->buildCalendar();

        $objectionDay = null;
        $lastEventDate = CalendarDate::create('2025-01-05');
        foreach ($state->getCalendar() as $day) {
            if ($day->applicableTerm === TermType::OBJECTION_PERIOD->value && $day->date->greaterThan($lastEventDate)) {
                $objectionDay = $day->date;
                break;
            }
        }
        $this->assertNotNull($objectionDay, 'Er is geen objection_period dag na het laatste event in de calendar');

        $event = new PetitionEventData(
            type: PetitionEventType::ADJOURNMENT,
            date: $objectionDay,
            createdAt: CarbonImmutable::now(),
        );
        $result = PetitionEventRules::validate(PetitionEventType::ADJOURNMENT, $event, $state);

        $this->assertFalse($result->isValid());
        $errors = $result->getErrors();
        $this->assertArrayHasKey('date', $errors);
        $this->assertSame(
            __('term.validation.common.date_must_be_in_term', [
                'event' => PetitionEventType::ADJOURNMENT->label(),
                'term' => lcfirst(__('term.decision_period.default')),
            ]),
            $errors['date'],
        );
    }

    #[Test]
    public function testPassesInTheTermOfACommitteeHearing(): void
    {
        // The statutory term ends on 2026-04-30, the committee hearing runs from 05-01 to Thursday 05-14.
        $state = new DerivedState()->addEvents(Collection::make([
            new PetitionEventData(
                type: PetitionEventType::RECEIPT_OF_OBJECTION,
                date: CalendarDate::create('2026-04-01'),
                createdAt: CarbonImmutable::now(),
                duration: 29,
            ),
            new PetitionEventData(
                type: PetitionEventType::COMMITTEE_HEARING_DETERMINED,
                date: CalendarDate::create('2026-04-10'),
                createdAt: CarbonImmutable::now(),
                duration: 14,
            ),
        ]));

        foreach (['2026-05-01' => true, '2026-05-14' => true, '2026-05-15' => false] as $date => $isValid) {
            $event = new PetitionEventData(
                type: PetitionEventType::ADJOURNMENT,
                date: CalendarDate::create($date),
                createdAt: CarbonImmutable::now(),
                duration: 42,
            );

            $this->assertSame($isValid, PetitionEventRules::validate(PetitionEventType::ADJOURNMENT, $event, $state)->isValid(), $date);
        }
    }

    #[Test]
    public function testFailsAfterTheStatutoryTermInTheTermOfAnUnspecifiedAdjournment(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-05-20'));

        // The statutory term ends on 2026-05-13. Ending the unspecified adjournment on 05-14 adds a
        // term up to 05-27; a verdaging sent in it comes after the statutory term (HR 2021:709).
        $state = new DerivedState()
            ->withUnspecifiedAdjournmentMode(UnspecifiedAdjournmentMode::CONTINUES_TERMS)
            ->addEvents(Collection::make([
                new PetitionEventData(
                    type: PetitionEventType::PRIMARY_DECISION,
                    date: CalendarDate::create('2026-02-01'),
                    createdAt: CarbonImmutable::now(),
                    duration: 42,
                ),
                new PetitionEventData(
                    type: PetitionEventType::RECEIPT_OF_OBJECTION,
                    date: CalendarDate::create('2026-04-01'),
                    createdAt: CarbonImmutable::now(),
                    duration: 42,
                ),
                new PetitionEventData(
                    type: PetitionEventType::UNSPECIFIED_ADJOURNMENT,
                    date: CalendarDate::create('2026-04-20'),
                    createdAt: CarbonImmutable::now(),
                    duration: 14,
                    withdrawalDuration: 7,
                ),
                new PetitionEventData(
                    type: PetitionEventType::UNSPECIFIED_ADJOURNMENT_END,
                    date: CalendarDate::create('2026-05-14'),
                    createdAt: CarbonImmutable::now(),
                    reasoning: AdjournmentEndReason::Event->value,
                ),
            ]));
        $event = new PetitionEventData(
            type: PetitionEventType::ADJOURNMENT,
            date: CalendarDate::create('2026-05-18'),
            createdAt: CarbonImmutable::now(),
            duration: 14,
        );

        $this->assertSame(
            ['date' => __('term.validation.common.date_after_statutory_term', ['event' => PetitionEventType::ADJOURNMENT->label()])],
            PetitionEventRules::validate(PetitionEventType::ADJOURNMENT, $event, $state)->getErrors(),
        );
    }

    #[Test]
    public function testFailsAfterTheStatutoryTermInTheTermOfAnAfspraak(): void
    {
        // The statutory term ends on 2026-04-29 and the afspraak runs to 05-06 (art. 4.4 lid 2 Woo).
        $state = new DerivedState()->addEvents(Collection::make([
            new PetitionEventData(
                type: PetitionEventType::PETITION_RECEIVED,
                date: CalendarDate::create('2026-04-01'),
                createdAt: CarbonImmutable::now(),
                duration: 28,
            ),
            new PetitionEventData(
                type: PetitionEventType::MEETING_SCHEDULED,
                date: CalendarDate::create('2026-04-08'),
                createdAt: CarbonImmutable::now(),
                duration: 28,
            ),
        ]));

        foreach (['2026-04-29' => true, '2026-04-30' => false] as $date => $isValid) {
            $event = new PetitionEventData(
                type: PetitionEventType::ADJOURNMENT,
                date: CalendarDate::create($date),
                createdAt: CarbonImmutable::now(),
                duration: 14,
            );

            $this->assertSame($isValid, PetitionEventRules::validate(PetitionEventType::ADJOURNMENT, $event, $state)->isValid(), $date);
        }
    }

    #[Test]
    public function testDateMustBeInDecisionPeriod(): void
    {
        $events = Collection::make([
            new PetitionEventData(
                type: PetitionEventType::PRIMARY_DECISION,
                date: CalendarDate::create('2025-01-01'),
                createdAt: CarbonImmutable::now(),
                duration: 42,
            ),
            new PetitionEventData(
                type: PetitionEventType::RECEIPT_OF_OBJECTION,
                date: CalendarDate::create('2025-01-05'),
                createdAt: CarbonImmutable::now(),
                duration: 5,
            ),
        ]);
        $state = new DerivedState()->addEvents($events);
        $state->buildCalendar();

        // The first day after the decision period ends: no term is active anymore.
        $lastDecisionDay = null;
        foreach ($state->getCalendar() as $day) {
            if ($day->applicableTerm === TermType::DECISION_PERIOD->value) {
                $lastDecisionDay = $day->date;
            }
        }
        $this->assertNotNull($lastDecisionDay, 'Er is geen decision_period dag in de calendar');

        $event = new PetitionEventData(
            type: PetitionEventType::ADJOURNMENT,
            date: $lastDecisionDay->addDay(),
            createdAt: CarbonImmutable::now(),
        );
        $result = PetitionEventRules::validate(PetitionEventType::ADJOURNMENT, $event, $state);

        $this->assertFalse($result->isValid());
        $errors = $result->getErrors();
        $this->assertArrayHasKey('date', $errors);
        $this->assertSame(
            __('term.validation.common.date_must_be_in_term', [
                'event' => PetitionEventType::ADJOURNMENT->label(),
                'term' => lcfirst(__('term.decision_period.default')),
            ]),
            $errors['date'],
        );
    }
}
