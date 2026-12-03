<?php

declare(strict_types=1);

namespace App\Exports;

use App\Collections\CustomPetitionPropertyCollection;
use App\Config\Config;
use App\Enums\PetitionEventType;
use App\Enums\PetitionVariant;
use App\Enums\ResultType;
use App\Models\Petition;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Webmozart\Assert\Assert;

use function __;
use function sprintf;

class PetitionHerzieningBobExcelExport extends PetitionAbstractExcelExport implements WithColumnFormatting
{
    /**
     * @param Petition $row
     *
     * @return array<string|float|null>
     */
    public function map(mixed $row): array
    {
        return [
            $row->number,
            $row->name ?? '-',
            ExcelDate::fromCalendarDate(
                $row->petitionEvents->firstWhere('type', PetitionEventType::RECEIPT_OF_REVISED_DECISION)?->date,
            ),
            $this->formatDate($row->petitionEvents->finalResult(ResultType::REVISED_OBJECTION_DECISION)?->date),
            $this->formatDecision($row->customPetitionProperties),
        ];
    }

    /**
     * @return array<string>
     */
    public function headings(): array
    {
        return [
            __('exports.reference'),
            __('exports.subject'),
            __('exports.date_of_judgment'),
            __('exports.date_decision'),
            __('exports.decision'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        return [
            'C' => ExcelDate::DATE_FORMAT,
            'D' => ExcelDate::DATE_FORMAT,
        ];
    }

    private function formatDecision(CustomPetitionPropertyCollection $customPetitionProperties): string
    {
        $optionSet = Config::arrayAllString(sprintf('export_mapping.%s.decision_options', PetitionVariant::HERZIENING_BOB->value));
        Assert::isMap($optionSet);

        return $this->formatMatchingCustomOptions($customPetitionProperties, $optionSet);
    }
}
