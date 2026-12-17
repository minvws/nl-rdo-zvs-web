<?php

declare(strict_types=1);

namespace App\Services\PeriodGenerators;

use App\Enums\DecisionPeriodType;
use App\Enums\PetitionEventType;
use App\Enums\SuspensionType;
use App\Enums\TermType;
use App\Facades\LegalTermDeadlineCalculator;
use App\ValueObjects\CalendarDate;
use App\ValueObjects\EventCalendar;
use App\ValueObjects\EventCalendarDay;
use App\ValueObjects\PetitionEventData;
use Illuminate\Support\Collection;

use function in_array;

/**
 * The decision period ("beslistermijn"). The receipt sets the statutory term, which starts the day
 * after it. A "commissiezitting" makes the statutory term longer (art. 7:10 lid 1 Awb: twelve weeks
 * instead of six), so its days follow the first ones directly, whenever it was registered. Every
 * other extending event ("verdaging", "afspraak") adds its own term after the term before it, in
 * the order the events happened, however early it was registered. A term that ends on a day that
 * is not a working day first runs on to the next working day. The term of an "afspraak" runs up to
 * the agreed date, which does not move to a working day.
 *
 * Every term counts its days the same way: suspended days and days frozen by an unspecified
 * adjournment do not spend budget.
 */
class BeslisPeriodGenerator implements PeriodGeneratorInterface
{
    private const array EXTENDING_EVENT_TYPES = [
        PetitionEventType::MEETING_SCHEDULED,
        PetitionEventType::ADJOURNMENT,
    ];

    /**
     * @param Collection<int, PetitionEventData> $events
     */
    public function generate(Collection $events, EventCalendar $calendar): void
    {
        $receipt = $events->first(
            static fn(PetitionEventData $petitionEventData): bool => in_array(
                $petitionEventData->type,
                [
                    PetitionEventType::RECEIPT_OF_OBJECTION,
                    PetitionEventType::PETITION_RECEIVED,
                    PetitionEventType::RECEIPT_OF_COMPLAINT,
                    PetitionEventType::RECEIPT_OF_REVISED_DECISION,
                ],
                true,
            ),
        );

        if (!$receipt || !$this->hasSufficientBudget($receipt)) {
            return;
        }

        $appliesAtw = $this->appliesAtw($receipt);
        $startDate = $this->calculateStartDate($calendar, $receipt);
        $lastDay = $this->addTerm($calendar, $startDate, $receipt->duration ?? 0, DecisionPeriodType::STATUTORY);
        $lastDayType = DecisionPeriodType::STATUTORY;

        $committeeHearing = $this->committeeHearing($events);

        if ($committeeHearing instanceof PetitionEventData) {
            $lastDay = $this->addTerm(
                $calendar,
                $lastDay->addDay(),
                $committeeHearing->duration ?? 0,
                DecisionPeriodType::COMMITTEE_HEARING,
            );
            $lastDayType = DecisionPeriodType::COMMITTEE_HEARING;
        }

        foreach ($this->extendingEvents($events) as $event) {
            $startDate = ($this->movesToWorkingDay($appliesAtw, $lastDayType)
                ? $this->moveToWorkingDay($calendar, $lastDay, $lastDayType)
                : $lastDay)->addDay();
            $type = $this->decisionPeriodTypeOf($event->type);
            $extensionLastDay = $type === DecisionPeriodType::MEETING_SCHEDULED
                ? $this->addTermUpToAgreedDate($calendar, $startDate, $event)
                : $this->addTerm($calendar, $startDate, $event->duration ?? 0, $type);

            if (!$extensionLastDay instanceof CalendarDate) {
                continue;
            }

            $lastDay = $extensionLastDay;
            $lastDayType = $type;
        }

        if (!$this->movesToWorkingDay($appliesAtw, $lastDayType)) {
            $calendar->upsertDay($lastDay, ['isDeadline' => true]);

            return;
        }

        $this->markDeadline($calendar, $lastDay, $lastDayType);
    }

    /**
     * The decision period of a herziening BOB is not subject to the Algemene termijnenwet, so a last
     * day that is not a working day does not move to the next one.
     */
    private function appliesAtw(PetitionEventData $receipt): bool
    {
        return $receipt->type !== PetitionEventType::RECEIPT_OF_REVISED_DECISION;
    }

    /**
     * The Algemene termijnenwet moves only a term set by law. The agreed date of an "afspraak" is set
     * by the parties, so it stays where it is, also when suspended days moved it onto a weekend.
     */
    private function movesToWorkingDay(bool $appliesAtw, DecisionPeriodType $lastDayType): bool
    {
        return $appliesAtw && $lastDayType !== DecisionPeriodType::MEETING_SCHEDULED;
    }

    private function hasSufficientBudget(PetitionEventData $receipt): bool
    {
        return ($receipt->duration ?? 0) > 0;
    }

    /**
     * The "commissiezitting" that makes the statutory term longer, if there is one with days.
     *
     * @param Collection<int, PetitionEventData> $events
     */
    private function committeeHearing(Collection $events): ?PetitionEventData
    {
        return $events->first(static fn(PetitionEventData $event): bool => $event->type === PetitionEventType::COMMITTEE_HEARING_DETERMINED
            && ($event->duration ?? 0) > 0);
    }

    /**
     * The extending events that add days after the statutory term, in the order they happened.
     *
     * @param Collection<int, PetitionEventData> $events
     *
     * @return Collection<int, PetitionEventData>
     */
    private function extendingEvents(Collection $events): Collection
    {
        return $events
            ->filter(static fn(PetitionEventData $event): bool => in_array($event->type, self::EXTENDING_EVENT_TYPES, true)
                && ($event->duration ?? 0) > 0)
            ->sortBy(static fn(PetitionEventData $event): string => $event->date->toDateString());
    }

    private function decisionPeriodTypeOf(PetitionEventType $type): DecisionPeriodType
    {
        return $type === PetitionEventType::MEETING_SCHEDULED
            ? DecisionPeriodType::MEETING_SCHEDULED
            : DecisionPeriodType::ADJOURNMENT;
    }

    private function calculateStartDate(
        EventCalendar $calendar,
        PetitionEventData $receipt,
    ): CalendarDate {
        $receiptDate = $receipt->date;

        $lastObjectionDay = $calendar
            ->filter(static fn(EventCalendarDay $day): bool => $day->applicableTerm === TermType::OBJECTION_PERIOD->value)
            ->sortByDesc(static fn(EventCalendarDay $day): string => $day->date->toDateString())
            ->first();

        if (!$lastObjectionDay instanceof EventCalendarDay) {
            return $receiptDate->addDay();
        }

        $lastObjectionDate = $lastObjectionDay->date;

        return $receiptDate->greaterThan($lastObjectionDate)
            ? $receiptDate->addDay()
            : $lastObjectionDate->addDay();
    }

    /**
     * Writes a term of the given number of budget days from the start date to the calendar and
     * returns its last budget day.
     */
    private function addTerm(
        EventCalendar $calendar,
        CalendarDate $startDate,
        int $term,
        DecisionPeriodType $type,
    ): CalendarDate {
        $daysAdded = 0;
        $currentDate = $startDate;
        $lastDay = $startDate;

        for (; $daysAdded < $term; $currentDate = $currentDate->addDay()) {
            if (!$this->isBudgetDay($calendar, $currentDate)) {
                $this->addDayWithoutBudget($calendar, $currentDate, $type);

                continue;
            }

            $this->addBudgetDay($calendar, $currentDate, $type, $daysAdded === 0, $daysAdded === $term - 1);
            $lastDay = $currentDate;
            $daysAdded++;
        }

        return $lastDay;
    }

    /**
     * An "afspraak" registers the days between the event and the agreed date (term_deadline). Its
     * term is the days from the start date up to the agreed date, so suspended days still move it.
     * An agreed date that is not after the term before it changes nothing.
     */
    private function addTermUpToAgreedDate(EventCalendar $calendar, CalendarDate $startDate, PetitionEventData $event): ?CalendarDate
    {
        $term = $startDate->diffInDays($event->date->addDays($event->duration ?? 0)) + 1;

        if ($term <= 0) {
            return null;
        }

        return $this->addTerm($calendar, $startDate, $term, DecisionPeriodType::MEETING_SCHEDULED);
    }

    /**
     * A term followed by another one that ends on a day that is not a working day runs on to the
     * next working day, and the next term starts after it.
     */
    private function moveToWorkingDay(EventCalendar $calendar, CalendarDate $lastDay, DecisionPeriodType $type): CalendarDate
    {
        $actualLastDay = LegalTermDeadlineCalculator::calculate($lastDay);

        if (!$actualLastDay->equals($lastDay)) {
            $this->addAtwDays($calendar, $lastDay, $actualLastDay, $type);
        }

        return $actualLastDay;
    }

    /**
     * Suspended days and days frozen by an unspecified adjournment do not spend budget.
     */
    private function isBudgetDay(EventCalendar $calendar, CalendarDate $date): bool
    {
        $day = $calendar->findDay($date);

        return !$day instanceof EventCalendarDay
            || (!$day->suspensionType instanceof SuspensionType && !$day->isUnspecifiedAdjournment);
    }

    private function addBudgetDay(
        EventCalendar $calendar,
        CalendarDate $date,
        DecisionPeriodType $type,
        bool $isFirst,
        bool $isLast,
    ): void {
        $calendar->upsertDay($date, [
            'applicableTerm' => TermType::DECISION_PERIOD->value,
            'decisionPeriodType' => $type,
            'isBudgetDay' => true,
            'isATW' => false,
            'isFirstDayOfBudget' => $isFirst,
            'isLastDayOfBudget' => $isLast,
        ]);
    }

    /**
     * A suspended day, or a day frozen by an unspecified adjournment, does not spend budget. It
     * shifts the term (and its deadline) forward, but stays part of the decision period.
     */
    private function addDayWithoutBudget(EventCalendar $calendar, CalendarDate $date, DecisionPeriodType $type): void
    {
        if ($this->isDaySuspended($calendar, $date)) {
            $calendar->totalDaysSuspended++;
        }

        $calendar->upsertDay($date, [
            'applicableTerm' => TermType::DECISION_PERIOD->value,
            'decisionPeriodType' => $type,
            'isBudgetDay' => false,
            'isATW' => false,
            'isFirstDayOfBudget' => false,
            'isLastDayOfBudget' => false,
        ]);
    }

    private function markDeadline(EventCalendar $calendar, CalendarDate $proposedDeadline, DecisionPeriodType $type): void
    {
        $actualDeadline = LegalTermDeadlineCalculator::calculate($proposedDeadline);

        if ($proposedDeadline->equals($actualDeadline)) {
            $calendar->upsertDay($proposedDeadline, [
                'isDeadline' => true,
            ]);

            return;
        }

        $this->addAtwDays($calendar, $proposedDeadline, $actualDeadline, $type);
        $calendar->upsertDay($actualDeadline, [
            'isDeadline' => true,
            'suspensionType' => null,
        ]);
    }

    private function isDaySuspended(EventCalendar $calendar, CalendarDate $date): bool
    {
        $existingDay = $calendar->findDay($date);

        return $existingDay instanceof EventCalendarDay && $existingDay->suspensionType instanceof SuspensionType;
    }

    private function addAtwDays(
        EventCalendar $calendar,
        CalendarDate $proposedDeadline,
        CalendarDate $actualDeadline,
        DecisionPeriodType $type,
    ): void {
        $calendar->upsertDay($proposedDeadline, [
            'applicableTerm' => TermType::DECISION_PERIOD->value,
            'decisionPeriodType' => $type,
            'isATW' => true,
            'isLastDayOfBudget' => false,
            'isFirstDayOfBudget' => false,
        ]);

        $currentDate = $proposedDeadline->addDay();
        while ($currentDate->isBefore($actualDeadline)) {
            $calendar->upsertDay($currentDate, [
                'applicableTerm' => TermType::DECISION_PERIOD->value,
                'decisionPeriodType' => $type,
                'isBudgetDay' => false,
                'isATW' => true,
                'isFirstDayOfBudget' => false,
                'isLastDayOfBudget' => false,
            ]);
            $currentDate = $currentDate->addDay();
        }

        $calendar->upsertDay($actualDeadline, [
            'applicableTerm' => TermType::DECISION_PERIOD->value,
            'decisionPeriodType' => $type,
            'isBudgetDay' => false,
            'isATW' => false,
            'isLastDayOfBudget' => true,
            'isFirstDayOfBudget' => false,
        ]);
    }
}
