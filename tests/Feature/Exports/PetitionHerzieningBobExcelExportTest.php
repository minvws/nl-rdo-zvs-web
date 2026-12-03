<?php

declare(strict_types=1);

namespace Tests\Feature\Exports;

use App\Collections\CustomPetitionPropertyCollection;
use App\Collections\PetitionEventCollection;
use App\Enums\ExportType;
use App\Enums\PetitionEventType;
use App\Enums\ResultType;
use App\Exports\ExcelDate;
use App\Exports\ExportCriteria;
use App\Exports\PetitionHerzieningBobExcelExport;
use App\Models\CustomPetitionProperty;
use App\Models\Petition;
use App\Models\PetitionEvent;
use App\Models\PetitionType;
use App\ValueObjects\CalendarDate;
use App\ValueObjects\DateRange;
use Tests\Feature\FeatureTestCase;

use function __;
use function collect;

class PetitionHerzieningBobExcelExportTest extends FeatureTestCase
{
    public function testMapReadsTheDatesFromTheEvents(): void
    {
        $petition = new Petition([
            'number' => 'number',
            'name' => 'name',
            'date_of_entry' => CalendarDate::create('2021-01-01'),
        ]);
        $petition->setRelation('petitionEvents', new PetitionEventCollection([
            new PetitionEvent([
                'type' => PetitionEventType::RECEIPT_OF_REVISED_DECISION,
                'date' => CalendarDate::create('2021-01-05'),
            ]),
            new PetitionEvent([
                'type' => PetitionEventType::FINAL_RESULT,
                'result_type' => ResultType::REVISED_OBJECTION_DECISION,
                'date' => CalendarDate::create('2022-01-01'),
            ]),
        ]));
        $petition->setRelation('customPetitionProperties', new CustomPetitionPropertyCollection([
            (new CustomPetitionProperty())->setAttribute('name', 'Gegrond'),
        ]));
        $petition->setRelation('customDates', collect());

        $this->assertEquals([
            'number',
            'name',
            ExcelDate::fromCalendarDate(CalendarDate::create('2021-01-05')),
            ExcelDate::fromCalendarDate(CalendarDate::create('2022-01-01')),
            'Deels gegrond',
        ], $this->makeExport()->map($petition));
    }

    public function testHeadings(): void
    {
        $this->assertEquals([
            __('exports.reference'),
            __('exports.subject'),
            __('exports.date_of_judgment'),
            __('exports.date_decision'),
            __('exports.decision'),
        ], $this->makeExport()->headings());
    }

    public function testColumnFormats(): void
    {
        $this->assertSame([
            'C' => ExcelDate::DATE_FORMAT,
            'D' => ExcelDate::DATE_FORMAT,
        ], $this->makeExport()->columnFormats());
    }

    private function makeExport(): PetitionHerzieningBobExcelExport
    {
        $startDate = $this->faker()->calendarDate();

        return new PetitionHerzieningBobExcelExport(
            'worksheet',
            new ExportCriteria(
                new PetitionType(),
                $this->faker()->randomElement(ExportType::cases()),
                new DateRange($startDate, $startDate->addDays(30)),
            ),
        );
    }
}
