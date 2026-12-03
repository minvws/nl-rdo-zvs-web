<?php

declare(strict_types=1);

namespace Tests\Feature\Exports;

use App\Enums\ExportType;
use App\Enums\StatusGroup;
use App\Exports\ExportCriteria;
use App\Exports\PetitionGenericExcelExport;
use App\Models\Petition;
use App\Models\PetitionStatus;
use App\Models\PetitionStatusHistory;
use App\Models\PetitionType;
use App\ValueObjects\CalendarDate;
use App\ValueObjects\DateRange;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use Tests\Feature\FeatureTestCase;

use function __;

class PetitionGenericExcelExportTest extends FeatureTestCase
{
    use ExportTestDataMapper;

    /**
     * @param array<mixed> $data
     */
    #[DataProviderExternal(PetitionExcelExport::class, 'excelExportDataProvider1')]
    public function testMap(array $data): void
    {
        $row = $this->mapDataToPetition($data);
        $petitionGenericExcelExport = $this->makeGenericExcelExport();

        $expectedResult = [
            'number',
            'name',
        ];

        $this->assertEquals($expectedResult, $petitionGenericExcelExport->map($row));
    }

    public function testHeadings(): void
    {
        $petitionGenericExcelExport = $this->makeGenericExcelExport();

        $expectedResult = [
            __('exports.reference'),
            __('exports.subject'),
        ];

        $this->assertEquals($expectedResult, $petitionGenericExcelExport->headings());
    }

    public function testQuerySortsPetitionsByDateOfEntryNewestFirst(): void
    {
        $petitionType = PetitionType::factory()->create();
        $pendingStatus = PetitionStatus::factory()->create(['status_group' => StatusGroup::PENDING]);
        $date = CalendarDate::create('2025-03-12');

        foreach (['2026C00002' => '2026-02-03', '2025C00087' => '2025-11-28', '2026C00001' => '2026-02-04'] as $number => $dateOfEntry) {
            $petition = Petition::factory()
                ->recycle($petitionType)
                ->recycle($pendingStatus)
                ->create(['number' => $number, 'date_of_entry' => $dateOfEntry]);
            PetitionStatusHistory::factory()
                ->recycle($petition)
                ->recycle($pendingStatus)
                ->create(['date' => $date->format('Y-m-d')]);
        }

        $export = new PetitionGenericExcelExport(
            'worksheet',
            new ExportCriteria(
                $petitionType,
                ExportType::DASHBOARD,
                new DateRange($date, $date),
            ),
        );

        $this->assertSame(
            ['2026C00001', '2026C00002', '2025C00087'],
            $export->query()->pluck('number')->all(),
        );
    }

    public function makeGenericExcelExport(): PetitionGenericExcelExport
    {
        $startDate = $this->faker()->calendarDate();
        $endDate = $startDate->addDays(30);

        return new PetitionGenericExcelExport(
            'worksheet',
            new ExportCriteria(
                new PetitionType(),
                $this->faker()->randomElement(ExportType::cases()),
                new DateRange($startDate, $endDate),
            ),
        );
    }
}
