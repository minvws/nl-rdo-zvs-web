<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\PublicHoliday;

use App\Actions\PublicHoliday\ResetPublicHolidaysAction;
use App\Models\PublicHoliday;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\FeatureTestCase;

final class ResetPublicHolidaysActionTest extends FeatureTestCase
{
    #[Test]
    public function itReplacesAllHolidaysWithThoseFrom2020UpToNextYear(): void
    {
        $this->travelTo('2026-06-15');
        $stale = PublicHoliday::factory()->create(['name' => 'Stale', 'date' => '2019-01-01']);

        $created = $this->app->make(ResetPublicHolidaysAction::class)->execute();

        $this->assertSame(88, $created);
        $this->assertDatabaseMissing('public_holidays', ['id' => $stale->id]);
        $this->assertSame(88, PublicHoliday::query()->count());
        $this->assertSame('2020-01-01', PublicHoliday::query()->min('date'));
        $this->assertSame('2027-12-26', PublicHoliday::query()->max('date'));
    }
}
