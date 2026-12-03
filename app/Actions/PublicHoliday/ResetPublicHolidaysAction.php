<?php

declare(strict_types=1);

namespace App\Actions\PublicHoliday;

use App\Models\PublicHoliday;
use Illuminate\Database\DatabaseManager;

use function now;
use function range;

class ResetPublicHolidaysAction
{
    public const int FIRST_YEAR = 2020;

    public function __construct(
        private readonly DatabaseManager $databaseManager,
        private readonly CreatePublicHolidaysForYearAction $createPublicHolidaysForYearAction,
    ) {
    }

    /**
     * Replaces all public holidays with those from FIRST_YEAR up to and including next year.
     *
     * @return int the number of holidays that were created
     */
    public function execute(): int
    {
        return $this->databaseManager->transaction(function (): int {
            PublicHoliday::query()->delete();

            $created = 0;
            foreach (range(self::FIRST_YEAR, now()->year + 1) as $year) {
                $created += $this->createPublicHolidaysForYearAction->execute($year);
            }

            return $created;
        });
    }
}
