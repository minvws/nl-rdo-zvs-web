<?php

declare(strict_types=1);

namespace App\Console\Commands\PublicHoliday;

use App\Actions\PublicHoliday\CreatePublicHolidaysForYearAction;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

use function now;

#[Description(
    'Create the public holidays for the year after next year, so there is always data up to next year after the new year starts (runs yearly on 1 December)',
)]
#[Signature('public-holidays:prepare-next-year')]
final class PreparePublicHolidaysCommand extends Command
{
    public function handle(CreatePublicHolidaysForYearAction $createPublicHolidaysForYearAction): int
    {
        $year = now()->year + 2;
        $created = $createPublicHolidaysForYearAction->execute($year);

        $this->info($created . ' public holidays created for ' . $year . '.');

        return Command::SUCCESS;
    }
}
