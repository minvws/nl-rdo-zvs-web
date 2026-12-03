<?php

declare(strict_types=1);

namespace Tests\Feature\Console\Commands\PublicHoliday;

use App\Models\PublicHoliday;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\FeatureTestCase;

final class ResetPublicHolidaysCommandTest extends FeatureTestCase
{
    #[Test]
    public function itEmptiesAndRefillsThePublicHolidays(): void
    {
        $this->travelTo('2026-06-15');
        PublicHoliday::factory()->create(['name' => 'Stale', 'date' => '2019-01-01']);

        $this->artisan('public-holidays:reset')
            ->expectsOutputToContain('88 public holidays created.')
            ->assertSuccessful();

        $this->assertSame(88, PublicHoliday::query()->count());
        $this->assertDatabaseMissing('public_holidays', ['name' => 'Stale']);
    }
}
