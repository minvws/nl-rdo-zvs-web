<?php

declare(strict_types=1);

namespace App\Console\Commands\PublicHoliday;

use App\Actions\PublicHoliday\ResetPublicHolidaysAction;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Description('Empty the public holidays table and refill it from 2020 up to and including next year (run once)')]
#[Signature('public-holidays:reset')]
final class ResetPublicHolidaysCommand extends Command
{
    public function handle(ResetPublicHolidaysAction $resetPublicHolidaysAction): int
    {
        $created = $resetPublicHolidaysAction->execute();

        $this->info($created . ' public holidays created.');

        return Command::SUCCESS;
    }
}
