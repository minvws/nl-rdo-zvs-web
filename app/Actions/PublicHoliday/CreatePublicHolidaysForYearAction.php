<?php

declare(strict_types=1);

namespace App\Actions\PublicHoliday;

use App\Models\PublicHoliday;
use Carbon\CarbonImmutable;

use function intdiv;

class CreatePublicHolidaysForYearAction
{
    public function __construct(
        private readonly CreatePublicHolidayAction $createPublicHolidayAction,
    ) {
    }

    /**
     * Creates the Dutch public holidays for the given year. Holidays that already exist are skipped.
     *
     * @return int the number of holidays that were created
     */
    public function execute(int $year): int
    {
        $created = 0;

        foreach ($this->holidaysForYear($year) as $name => $date) {
            $exists = PublicHoliday::query()
                ->where('date', $date)
                ->exists();

            if ($exists) {
                continue;
            }

            $this->createPublicHolidayAction->execute(['name' => $name, 'date' => $date]);
            $created++;
        }

        return $created;
    }

    /**
     * @return array<string, string> holiday name => Y-m-d date
     */
    private function holidaysForYear(int $year): array
    {
        $easter = $this->easterSunday($year);
        $kingsDay = CarbonImmutable::now()->setDate($year, 4, 27);
        if ($kingsDay->isSunday()) {
            $kingsDay = $kingsDay->subDay();
        }

        return [
            'Nieuwjaarsdag' => $year . '-01-01',
            'Goede Vrijdag' => $easter->subDays(2)->format('Y-m-d'),
            'Eerste Paasdag' => $easter->format('Y-m-d'),
            'Tweede Paasdag' => $easter->addDay()->format('Y-m-d'),
            'Koningsdag' => $kingsDay->format('Y-m-d'),
            'Bevrijdingsdag' => $year . '-05-05',
            'Hemelvaartsdag' => $easter->addDays(39)->format('Y-m-d'),
            'Pinksteren 1' => $easter->addDays(49)->format('Y-m-d'),
            'Pinksteren 2' => $easter->addDays(50)->format('Y-m-d'),
            'Eerste Kerstdag' => $year . '-12-25',
            'Tweede Kerstdag' => $year . '-12-26',
        ];
    }

    /**
     * Anonymous Gregorian algorithm (Meeus/Jones/Butcher).
     */
    private function easterSunday(int $year): CarbonImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return CarbonImmutable::now()->setDate($year, $month, $day);
    }
}
