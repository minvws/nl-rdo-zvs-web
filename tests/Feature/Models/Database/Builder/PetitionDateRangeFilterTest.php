<?php

declare(strict_types=1);

namespace Tests\Feature\Models\Database\Builder;

use App\Collections\PetitionCollection;
use App\Enums\PetitionCriteria;
use App\Models\Builder\Petition\PetitionQueryBuilder;
use App\Models\Petition;
use App\ValueObjects\CalendarDate;
use Illuminate\Http\Request;
use Tests\Feature\FeatureTestCase;
use Webmozart\Assert\Assert;

class PetitionDateRangeFilterTest extends FeatureTestCase
{
    public function testDateOfEntryFromAndToAreInclusive(): void
    {
        $early = Petition::factory()->create(['date_of_entry' => CalendarDate::create('01-01-2026')]);
        $middle = Petition::factory()->create(['date_of_entry' => CalendarDate::create('01-03-2026')]);
        $late = Petition::factory()->create(['date_of_entry' => CalendarDate::create('01-06-2026')]);

        $from = $this->filter(PetitionCriteria::DATE_OF_ENTRY_FROM, '2026-03-01');
        $this->assertFalse($from->contains('id', $early->id));
        $this->assertTrue($from->contains('id', $middle->id));
        $this->assertTrue($from->contains('id', $late->id));

        $to = $this->filter(PetitionCriteria::DATE_OF_ENTRY_TO, '2026-03-01');
        $this->assertTrue($to->contains('id', $early->id));
        $this->assertTrue($to->contains('id', $middle->id));
        $this->assertFalse($to->contains('id', $late->id));
    }

    public function testCreatedAtFilterUsesTheDisplayTimezoneDayBoundaries(): void
    {
        // 23:30 UTC on 28 Feb is 00:30 on 1 March in Europe/Amsterdam.
        $petition = Petition::factory()->create(['created_at' => '2026-02-28 23:30:00']);

        $this->assertTrue($this->filter(PetitionCriteria::CREATED_FROM, '2026-03-01')->contains('id', $petition->id));
        $this->assertFalse($this->filter(PetitionCriteria::CREATED_TO, '2026-02-28')->contains('id', $petition->id));
        $this->assertTrue($this->filter(PetitionCriteria::CREATED_TO, '2026-03-01')->contains('id', $petition->id));
        $this->assertFalse($this->filter(PetitionCriteria::CREATED_FROM, '2026-03-02')->contains('id', $petition->id));
    }

    public function testFiltersAreIgnoredForInvalidValues(): void
    {
        $petition = Petition::factory()->create();

        $criteriaList = [
            PetitionCriteria::DATE_OF_ENTRY_FROM,
            PetitionCriteria::DATE_OF_ENTRY_TO,
            PetitionCriteria::CREATED_FROM,
            PetitionCriteria::CREATED_TO,
        ];

        foreach ($criteriaList as $criteria) {
            $this->assertTrue($this->filter($criteria, 'gisteren')->contains('id', $petition->id));
            $this->assertTrue($this->filter($criteria, ['2026-03-01'])->contains('id', $petition->id));
        }
    }

    private function filter(PetitionCriteria $criteria, mixed $value): PetitionCollection
    {
        $request = new Request(['filter' => [$criteria->value => $value]]);

        $petitions = PetitionQueryBuilder::make($request)->get();
        Assert::isInstanceOf($petitions, PetitionCollection::class);

        return $petitions;
    }
}
