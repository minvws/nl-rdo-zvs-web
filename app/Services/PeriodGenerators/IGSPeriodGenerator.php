<?php

declare(strict_types=1);

namespace App\Services\PeriodGenerators;

use App\Enums\PetitionEventType;
use App\Enums\TermType;
use App\Enums\UnspecifiedAdjournmentMode;
use App\Facades\LegalTermDeadlineCalculator;
use App\ValueObjects\CalendarDate;
use App\ValueObjects\EventCalendar;
use App\ValueObjects\PenaltyData;
use App\ValueObjects\PetitionEventData;
use Illuminate\Support\Collection;

class IGSPeriodGenerator implements PeriodGeneratorInterface
{
    public function __construct(
        private readonly UnspecifiedAdjournmentMode $unspecifiedAdjournmentMode = UnspecifiedAdjournmentMode::FREEZES_TERMS,
    ) {
    }

    /**
     * @param Collection<int, PetitionEventData> $events
     */
    public function generate(Collection $events, EventCalendar $calendar): void
    {
        $withdrawalCount = $events->filter(
            static fn(PetitionEventData $event): bool => $event->type === PetitionEventType::NOTICE_OF_DEFAULT_WITHDRAWN,
        )->count();

        $activeIGSEvents = $events->filter(
            static fn(PetitionEventData $event): bool => $event->type === PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED,
        )->sortBy(
            static fn(PetitionEventData $event): string => $event->createdAt->toDateTimeString(),
        )->skip($withdrawalCount)->values();

        if ($activeIGSEvents->isEmpty()) {
            return;
        }

        $decisionDeadline = $this->findDecisionPeriodDeadline($events, $calendar);
        $appealDecisionDates = $events->filter(
            static fn(PetitionEventData $event): bool => $event->type === PetitionEventType::APPEAL_DECISION_NOT_TIMELY,
        )->map(static fn(PetitionEventData $event): CalendarDate => $event->date);

        foreach ($activeIGSEvents as $igsEvent) {
            $this->processIGSEvent($igsEvent, $calendar, $decisionDeadline, $appealDecisionDates);
        }
    }

    /**
     * @param Collection<int, CalendarDate> $appealDecisionDates
     */
    private function processIGSEvent(
        PetitionEventData $event,
        EventCalendar $calendar,
        ?CalendarDate $decisionDeadline,
        Collection $appealDecisionDates,
    ): void {
        if ($decisionDeadline instanceof CalendarDate && $event->date->lessThanOrEqualTo($decisionDeadline)) {
            return; // IGS valt binnen beslistermijn → skippen
        }

        $startDate = $event->date->addDay();
        $budget = $event->duration ?? 0;

        if ($budget === 0) {
            return;
        }

        if ($this->isOverruledByAppealDecision($event->date, $startDate->addDays($budget - 1), $appealDecisionDates)) {
            return;
        }

        $actualDeadline = $this->addIGSBudgetDays($calendar, $startDate, $budget);

        if ($event->penalties !== []) {
            $this->addPenaltyPeriods($calendar, $actualDeadline, $event->penalties);
        }
    }

    private function addIGSBudgetDays(
        EventCalendar $calendar,
        CalendarDate $startDate,
        int $budget,
    ): CalendarDate {
        for ($i = 0; $i < $budget; $i++) {
            $currentDate = $startDate->addDays($i);
            $isFirst = $i === 0;
            $isLast = $i === $budget - 1;

            $calendar->upsertDay($currentDate, [
                'applicableTerm' => TermType::NOTICE_OF_DEFAULT->value,
                'isBudgetDay' => true,
                'isFirstDayOfBudget' => $isFirst,
                'isLastDayOfBudget' => $isLast,
            ]);
        }

        $proposedDeadline = $startDate->addDays($budget - 1);

        return $this->markDeadline($calendar, $proposedDeadline);
    }

    /**
     * @param array<int, PenaltyData> $penalties
     */
    private function addPenaltyPeriods(
        EventCalendar $calendar,
        CalendarDate $penaltyStartDate,
        array $penalties,
    ): void {
        $currentDate = $penaltyStartDate->addDay();

        foreach ($penalties as $penalty) {
            for ($i = 0; $i < $penalty->duration; $i++) {
                $calendar->upsertDay($currentDate, [
                    'applicableTerm' => TermType::PENALTY_PERIOD->value,
                    'penaltyTodayInEuros' => $penalty->amount,
                    'penaltySourceTerm' => TermType::NOTICE_OF_DEFAULT->value,
                    'isBudgetDay' => false,
                    'isFirstDayOfBudget' => false,
                    'isLastDayOfBudget' => false,
                ]);
                $currentDate = $currentDate->addDay();
            }
        }
    }

    /**
     * An "uitspraak BNT" that arrives while the IGS term is still running takes precedence over it: the "IGS" term
     * then lapses entirely, penalties included.
     *
     * @param Collection<int, CalendarDate> $appealDecisionDates
     */
    private function isOverruledByAppealDecision(
        CalendarDate $receivedDate,
        CalendarDate $proposedDeadline,
        Collection $appealDecisionDates,
    ): bool {
        $deadline = LegalTermDeadlineCalculator::calculate($proposedDeadline);

        return $appealDecisionDates->contains(
            static fn(CalendarDate $date): bool => $date->greaterThanOrEqualTo($receivedDate) && $date->lessThanOrEqualTo($deadline),
        );
    }

    /**
     * Departments that keep their terms running during an unspecified adjournment only extend the decision term
     * once it ends, in a generator that runs after this one. An "IGS" that arrives within that new term is just as
     * premature as one within the original term, so the extended deadline is worked out on a copy of the calendar.
     *
     * @param Collection<int, PetitionEventData> $events
     */
    private function findDecisionPeriodDeadline(Collection $events, EventCalendar $calendar): ?CalendarDate
    {
        if ($this->unspecifiedAdjournmentMode === UnspecifiedAdjournmentMode::CONTINUES_TERMS) {
            $calendar = new EventCalendar($calendar->all());
            new ContinuingUnspecifiedAdjournmentPeriodGenerator()->generate($events, $calendar);
        }

        return $calendar
            ->filter(
                static fn($day): bool => $day->applicableTerm === TermType::DECISION_PERIOD->value
                    && $day->isDeadline,
            )
            ->first()
            ?->date;
    }

    private function markDeadline(EventCalendar $calendar, CalendarDate $proposedDeadline): CalendarDate // ← returns actual
    {
        $actualDeadline = LegalTermDeadlineCalculator::calculate($proposedDeadline);

        if ($proposedDeadline->equals($actualDeadline)) {
            $calendar->upsertDay($proposedDeadline, ['isDeadline' => true]);

            return $proposedDeadline; // ← no ATW shift, deadline is the proposed date
        }

        $this->addAtwDaysIfDeadlineMoved($calendar, $proposedDeadline, $actualDeadline);

        return $actualDeadline; // ← shifted deadline
    }

    private function addAtwDaysIfDeadlineMoved(
        EventCalendar $calendar,
        CalendarDate $proposedDeadline,
        CalendarDate $actualDeadline,
    ): void {
        $calendar->upsertDay($proposedDeadline, [
            'applicableTerm' => TermType::NOTICE_OF_DEFAULT->value,
            'isATW' => true,
            'isFirstDayOfBudget' => false,
        ]);

        $currentDate = $proposedDeadline->addDay();
        while ($currentDate->isBefore($actualDeadline)) {
            $calendar->upsertDay($currentDate, [
                'applicableTerm' => TermType::NOTICE_OF_DEFAULT->value,
                'isBudgetDay' => false,
                'isATW' => true,
                'isFirstDayOfBudget' => false,
                'isLastDayOfBudget' => false,
            ]);
            $currentDate = $currentDate->addDay();
        }

        $calendar->upsertDay($actualDeadline, [
            'applicableTerm' => TermType::NOTICE_OF_DEFAULT->value,
            'isBudgetDay' => false,
            'isATW' => false,
            'isLastDayOfBudget' => true,
            'isDeadline' => true,
            'isFirstDayOfBudget' => false,
        ]);
    }
}
