<?php

declare(strict_types=1);

namespace Tests\Unit\ValueObjects;

use App\ValueObjects\CalendarDate;
use App\ValueObjects\LegalTermDays;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

use function __;

final class LegalTermDaysTest extends TestCase
{
    #[TestWith(['2025-02-19', false, 10])]
    #[TestWith(['2025-03-01', false, 0])]
    #[TestWith(['2025-03-02', true, 1])]
    #[TestWith(['2025-03-11', true, 10])]
    public function testCount(string $referenceDate, bool $isOutsideTerm, int $days): void
    {
        $legalTermDays = LegalTermDays::count(CalendarDate::create('2025-03-01'), CalendarDate::create($referenceDate));

        $this->assertSame($isOutsideTerm, $legalTermDays->isOutsideTerm);
        $this->assertSame($days, $legalTermDays->days);
    }

    #[TestWith(['2025-03-01', 'petition.days_within_legal_term'])]
    #[TestWith(['2025-03-02', 'petition.days_outside_legal_term'])]
    public function testLabel(string $referenceDate, string $translationKey): void
    {
        $legalTermDays = LegalTermDays::count(CalendarDate::create('2025-03-01'), CalendarDate::create($referenceDate));

        $this->assertSame(__($translationKey), $legalTermDays->label());
    }
}
