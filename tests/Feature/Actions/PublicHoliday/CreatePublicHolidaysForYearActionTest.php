<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\PublicHoliday;

use App\Actions\PublicHoliday\CreatePublicHolidaysForYearAction;
use App\Models\PublicHoliday;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\FeatureTestCase;

final class CreatePublicHolidaysForYearActionTest extends FeatureTestCase
{
    /**
     * @return array<string, array{int, array<string, string>}>
     */
    public static function yearProvider(): array
    {
        return [
            '2025' => [
                2025,
                [
                    'Nieuwjaarsdag' => '2025-01-01',
                    'Goede Vrijdag' => '2025-04-18',
                    'Eerste Paasdag' => '2025-04-20',
                    'Tweede Paasdag' => '2025-04-21',
                    'Koningsdag' => '2025-04-26',
                    'Bevrijdingsdag' => '2025-05-05',
                    'Hemelvaartsdag' => '2025-05-29',
                    'Pinksteren 1' => '2025-06-08',
                    'Pinksteren 2' => '2025-06-09',
                    'Eerste Kerstdag' => '2025-12-25',
                    'Tweede Kerstdag' => '2025-12-26',
                ],
            ],
            '2027' => [
                2027,
                [
                    'Nieuwjaarsdag' => '2027-01-01',
                    'Goede Vrijdag' => '2027-03-26',
                    'Eerste Paasdag' => '2027-03-28',
                    'Tweede Paasdag' => '2027-03-29',
                    'Koningsdag' => '2027-04-27',
                    'Bevrijdingsdag' => '2027-05-05',
                    'Hemelvaartsdag' => '2027-05-06',
                    'Pinksteren 1' => '2027-05-16',
                    'Pinksteren 2' => '2027-05-17',
                    'Eerste Kerstdag' => '2027-12-25',
                    'Tweede Kerstdag' => '2027-12-26',
                ],
            ],
        ];
    }

    /**
     * @param array<string, string> $expected
     */
    #[Test]
    #[DataProvider('yearProvider')]
    public function itCreatesTheHolidaysOfTheYear(int $year, array $expected): void
    {
        $created = $this->app->make(CreatePublicHolidaysForYearAction::class)->execute($year);

        $this->assertSame(11, $created);
        $actual = PublicHoliday::query()->orderBy('date')->get()
            ->mapWithKeys(fn(PublicHoliday $holiday): array => [$holiday->name => $holiday->date->format('Y-m-d')])
            ->all();
        $this->assertSame($expected, $actual);
    }

    #[Test]
    public function itMovesKingsDayToSaturdayWhenItFallsOnSunday(): void
    {
        $this->app->make(CreatePublicHolidaysForYearAction::class)->execute(2025);

        $this->assertDatabaseHas('public_holidays', ['name' => 'Koningsdag', 'date' => '2025-04-26']);
        $this->assertDatabaseMissing('public_holidays', ['name' => 'Koningsdag', 'date' => '2025-04-27']);
    }

    #[Test]
    public function itSkipsHolidaysThatAlreadyExist(): void
    {
        $action = $this->app->make(CreatePublicHolidaysForYearAction::class);
        $action->execute(2026);

        $created = $action->execute(2026);

        $this->assertSame(0, $created);
        $this->assertSame(11, PublicHoliday::query()->count());
    }
}
