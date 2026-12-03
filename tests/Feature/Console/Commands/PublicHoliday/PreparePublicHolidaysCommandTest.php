<?php

declare(strict_types=1);

namespace Tests\Feature\Console\Commands\PublicHoliday;

use App\Models\PublicHoliday;
use Illuminate\Console\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\FeatureTestCase;

use function collect;

final class PreparePublicHolidaysCommandTest extends FeatureTestCase
{
    #[Test]
    public function itCreatesTheHolidaysForTheYearAfterNextYear(): void
    {
        $this->travelTo('2026-12-01');

        $this->artisan('public-holidays:prepare-next-year')
            ->expectsOutputToContain('11 public holidays created for 2028.')
            ->assertSuccessful();

        $this->assertSame(11, PublicHoliday::query()->count());
        $this->assertSame('2028-01-01', PublicHoliday::query()->min('date'));
    }

    #[Test]
    public function itDoesNotCreateDuplicatesWhenRunTwice(): void
    {
        $this->travelTo('2026-12-01');

        $this->artisan('public-holidays:prepare-next-year')->assertSuccessful();
        $this->artisan('public-holidays:prepare-next-year')
            ->expectsOutputToContain('0 public holidays created for 2028.')
            ->assertSuccessful();

        $this->assertSame(11, PublicHoliday::query()->count());
    }

    #[Test]
    public function itIsScheduledYearlyOnFirstOfDecember(): void
    {
        $event = collect($this->app->make(Schedule::class)->events())
            ->first(fn($event): bool => $event->description === 'Prepare Public Holidays');

        $this->assertNotNull($event);
        $this->assertSame('0 3 1 12 *', $event->expression);
        $this->assertSame('Europe/Amsterdam', (string) $event->timezone);
    }
}
