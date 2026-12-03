<?php

declare(strict_types=1);

namespace Tests\Feature\Console\Commands\Petition;

use App\Actions\Petition\PetitionTermsUpdateAction;
use App\Enums\PetitionVariant;
use App\Enums\TermType;
use App\Enums\TimelineType;
use App\Models\Department;
use App\Models\Petition;
use App\Models\PetitionEvent;
use App\Models\PetitionTerm;
use App\Models\PetitionType;
use App\Models\TimelineItem;
use App\Services\Petition\PetitionDeadlineService;
use App\Services\Terms\PetitionTermRecalculationService;
use App\ValueObjects\CalendarDate;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\FeatureTestCase;

use function fclose;
use function file_put_contents;
use function fopen;
use function fputcsv;
use function sprintf;
use function uniqid;

final class BackfillBezwaarTermsCommandTest extends FeatureTestCase
{
    private const array HEADER = [
        'SYS_zoekcode',
        'DOS_aantekening',
        'Verdaging',
        'Begindatum verdaging',
        'Einddatum  verdaging',
        'Opschorting',
    ];

    #[Test]
    public function testCommandFailsWhenFileNotFound(): void
    {
        $this->artisan('petition:backfill-bezwaar-terms', ['file' => '/nonexistent/file.xlsx'])
            ->expectsOutputToContain('File not found')
            ->assertFailed();
    }

    #[Test]
    public function testCommandFailsWhenFileCannotBeRead(): void
    {
        $path = Storage::disk('local')->path(sprintf('test-bezwaar-%s.xlsx', uniqid()));
        file_put_contents($path, 'this is not an excel file');

        $this->artisan('petition:backfill-bezwaar-terms', ['file' => $path])
            ->expectsOutputToContain('Error reading Excel file')
            ->assertFailed();
    }

    #[Test]
    public function testCommandFailsWhenFirstColumnIsNotSysZoekcode(): void
    {
        $file = $this->createTestFile(
            [],
            ['Zaaknummer', 'DOS_aantekening', 'Verdaging', 'Begindatum verdaging', 'Einddatum verdaging', 'Opschorting'],
        );

        $this->artisan('petition:backfill-bezwaar-terms', ['file' => $file])
            ->expectsOutputToContain('must have "SYS_zoekcode" as first column')
            ->assertFailed();
    }

    #[Test]
    public function testDryRunDoesNotMakeChanges(): void
    {
        $petition = $this->createBezwaarPetition('2024000001');

        $file = $this->createTestFile([$this->row('2024000001', '29-1-2025', '250227#250404')]);

        $this->artisan('petition:backfill-bezwaar-terms', ['file' => $file])
            ->expectsOutputToContain('DRY RUN MODE')
            ->expectsOutputToContain('Zou aanpassen: 1 zaak/zaken: 1 verdaging(en) en 1 opschorting(en)')
            ->assertSuccessful();

        $this->assertSame(2, $petition->petitionTerms()->count());
        $this->assertSame(0, $petition->timelineItems()->count());
    }

    #[Test]
    public function testAddsMigratedTermCreatedTimelineItems(): void
    {
        $petition = $this->createBezwaarPetition('2024000010');

        $file = $this->createTestFile([$this->row('2024000010', '29-1-2025', '250227#250404#250408#250428')]);

        $this->artisan('petition:backfill-bezwaar-terms', ['file' => $file, '--commit' => true])
            ->assertSuccessful();

        $items = $petition->timelineItems()->where('type', TimelineType::TERM_CREATED)->get();

        $this->assertCount(3, $items);
        foreach ($items as $item) {
            $this->assertNull($item->user_id);
            $this->assertTrue($item->data['migrated']);
        }
        $this->assertSame(
            ['second', 'suspension', 'suspension'],
            $items->map(
                static fn(TimelineItem $item): string => TermType::from((string) $item->data['term_type'])->value,
            )->sort()->values()->all(),
        );
    }

    #[Test]
    public function testCreatesVerdagingOfFortyTwoDaysFromBeginDate(): void
    {
        $petition = $this->createBezwaarPetition('2024000002');

        $file = $this->createTestFile([$this->row('2024000002', '12-3-2025', '')]);

        $this->artisan('petition:backfill-bezwaar-terms', ['file' => $file, '--commit' => true])
            ->expectsOutputToContain('Aangepast: 1 zaak/zaken: 1 verdaging(en) en 0 opschorting(en)')
            ->assertSuccessful();

        $secondTerm = $petition->petitionTerms()->where('type', TermType::SECOND)->first();

        $this->assertInstanceOf(PetitionTerm::class, $secondTerm);
        $this->assertSame(42, $secondTerm->duration_in_days);
    }

    #[Test]
    public function testCreatesSuspensionsSortedChronologically(): void
    {
        $petition = $this->createBezwaarPetition('2024000003');

        // The third pair is not in chronological order, like in the real data
        $file = $this->createTestFile([$this->row('2024000003', '', '250311#250325#250425#250512#250205#250219')]);

        $this->artisan('petition:backfill-bezwaar-terms', ['file' => $file, '--commit' => true])
            ->expectsOutputToContain('0 verdaging(en) en 3 opschorting(en)')
            ->assertSuccessful();

        $suspensions = $petition->petitionTerms()
            ->where('type', TermType::SUSPENSION)
            ->orderBy('created_at')
            ->orderBy('start_date')
            ->get();

        $this->assertCount(3, $suspensions);
        $this->assertSame(
            ['2025-02-05', '2025-03-11', '2025-04-25'],
            $suspensions->map(static fn(PetitionTerm $term): string => $term->start_date->toDateString())->sort()->values()->all(),
        );
        // 2025-02-05 until 2025-02-19 inclusive
        $this->assertSame(
            15,
            $suspensions->first(
                static fn(PetitionTerm $term): bool => $term->start_date->toDateString() === '2025-02-05',
            )?->duration_in_days,
        );
    }

    #[Test]
    public function testCreatesVerdagingAndSuspensionTogether(): void
    {
        $petition = $this->createBezwaarPetition('2024000004');

        $file = $this->createTestFile([$this->row('2024000004', '29-1-2025', '250227#250404#250408#250428')]);

        $this->artisan('petition:backfill-bezwaar-terms', ['file' => $file, '--commit' => true])
            ->expectsOutputToContain('1 verdaging(en) en 2 opschorting(en)')
            ->assertSuccessful();

        $this->assertSame(1, $petition->petitionTerms()->where('type', TermType::SECOND)->count());
        $this->assertSame(2, $petition->petitionTerms()->where('type', TermType::SUSPENSION)->count());
    }

    #[Test]
    public function testRowsWithoutVerdagingAndOpschortingAreNotReported(): void
    {
        $this->createBezwaarPetition('2024000005');

        $file = $this->createTestFile([$this->row('2024000005', '', ''), $this->row('', '', '')]);

        $this->artisan('petition:backfill-bezwaar-terms', ['file' => $file, '--commit' => true])
            ->expectsOutputToContain('0 zonder zaaknummer, 1 zonder verdaging en opschorting')
            ->doesntExpectOutputToContain('melding(en)')
            ->assertSuccessful();
    }

    #[Test]
    public function testRollsBackAndReportsPetitionWhenTermCalculationFails(): void
    {
        $this->app->instance(
            PetitionTermsUpdateAction::class,
            new readonly class (
                $this->app->make(PetitionTermRecalculationService::class),
                $this->app->make(PetitionDeadlineService::class),
            ) extends PetitionTermsUpdateAction {
                public function execute(Petition $petition): void
                {
                    throw new RuntimeException('calculation failed');
                }
            },
        );
        $petition = $this->createBezwaarPetition('2024000023');

        $file = $this->createTestFile([$this->row('2024000023', '29-1-2025', '250227#250404')]);

        $this->artisan('petition:backfill-bezwaar-terms', ['file' => $file, '--commit' => true])
            ->expectsOutputToContain('Termijnberekening mislukt (zaak niet aangepast) (aantal: 1)')
            ->expectsOutputToContain('calculation failed')
            ->assertSuccessful();

        $this->assertSame(2, $petition->petitionTerms()->count());
    }

    #[Test]
    public function testCountsRowsWithoutNumberButIgnoresEmptyRows(): void
    {
        $file = $this->createTestFile([
            $this->row('', '12-3-2025', ''),
            $this->row('', '', '250227#250404'),
            $this->row('', '', ''),
        ]);

        $this->artisan('petition:backfill-bezwaar-terms', ['file' => $file])
            ->expectsOutputToContain('2 zonder zaaknummer, 0 zonder verdaging en opschorting')
            ->assertSuccessful();
    }

    #[Test]
    public function testReportsPetitionNotFound(): void
    {
        $file = $this->createTestFile([$this->row('2024999999', '12-3-2025', '')]);

        $this->artisan('petition:backfill-bezwaar-terms', ['file' => $file, '--commit' => true])
            ->expectsOutputToContain('Zaak niet gevonden (aantal: 1)')
            ->expectsOutputToContain('Rij 2, zaak 2024999999')
            ->assertSuccessful();
    }

    #[Test]
    public function testReportsAndSkipsPetitionThatIsNotBezwaar(): void
    {
        $petition = $this->createBezwaarPetition('2024000006', PetitionVariant::WOO_VERZOEK);

        $file = $this->createTestFile([$this->row('2024000006', '12-3-2025', '')]);

        $this->artisan('petition:backfill-bezwaar-terms', ['file' => $file, '--commit' => true])
            ->expectsOutputToContain('Zaak is geen bezwaar (aantal: 1)')
            ->assertSuccessful();

        $this->assertSame(2, $petition->petitionTerms()->count());
    }

    #[Test]
    public function testReportsAndSkipsPetitionUsingTermEngineV2(): void
    {
        $petition = $this->createBezwaarPetition('2024000007');
        PetitionEvent::factory()->create(['petition_id' => $petition->id]);

        $file = $this->createTestFile([$this->row('2024000007', '29-1-2025', '250227#250404')]);

        $this->artisan('petition:backfill-bezwaar-terms', ['file' => $file, '--commit' => true])
            ->expectsOutputToContain('Zaak gebruikt al termijnen-engine V2 (niet aangepast) (aantal: 1)')
            ->assertSuccessful();

        $this->assertSame(2, $petition->petitionTerms()->count());
    }

    #[Test]
    public function testReportsAndSkipsPetitionWithoutTerms(): void
    {
        $petition = $this->createBezwaarPetition('2024000008');
        $petition->petitionTerms()->delete();

        $file = $this->createTestFile([$this->row('2024000008', '12-3-2025', '')]);

        $this->artisan('petition:backfill-bezwaar-terms', ['file' => $file, '--commit' => true])
            ->expectsOutputToContain('Zaak heeft nog geen termijnen (niet aangepast) (aantal: 1)')
            ->assertSuccessful();

        $this->assertSame(0, $petition->petitionTerms()->count());
    }

    #[Test]
    public function testSkipsWholePetitionWhenOtherTermsExist(): void
    {
        $petition = $this->createBezwaarPetition('2024000009');
        $this->createTerm($petition, TermType::NOTICE_OF_DEFAULT);

        $file = $this->createTestFile([$this->row('2024000009', '12-3-2025', '250227#250404')]);

        $this->artisan('petition:backfill-bezwaar-terms', ['file' => $file, '--commit' => true])
            ->expectsOutputToContain('Zaak heeft al andere termijnen dan bezwaar- en wettelijke termijn (niet aangepast) (aantal: 1)')
            ->assertSuccessful();

        $this->assertSame(3, $petition->petitionTerms()->count());
    }

    #[Test]
    public function testSkipsWholePetitionWhenVerdagingOrSuspensionExists(): void
    {
        $withVerdaging = $this->createBezwaarPetition('2024000010');
        $this->createTerm($withVerdaging, TermType::SECOND);
        $withSuspension = $this->createBezwaarPetition('2024000020');
        $this->createTerm($withSuspension, TermType::SUSPENSION);

        $file = $this->createTestFile([
            $this->row('2024000010', '', '250227#250404'),
            $this->row('2024000020', '12-3-2025', ''),
        ]);

        $this->artisan('petition:backfill-bezwaar-terms', ['file' => $file, '--commit' => true])
            ->expectsOutputToContain('(niet aangepast) (aantal: 2)')
            ->assertSuccessful();

        $this->assertSame(3, $withVerdaging->petitionTerms()->count());
        $this->assertSame(3, $withSuspension->petitionTerms()->count());
    }

    #[Test]
    public function testReportsTermsPerPetition(): void
    {
        $this->createBezwaarPetition('2024000030');

        $file = $this->createTestFile([$this->row('2024000030', '12-3-2025', '250227#250404')]);

        $this->artisan('petition:backfill-bezwaar-terms', ['file' => $file])
            ->expectsOutputToContain('Rij 2, zaak 2024000030: 1 verdaging(en), 1 opschorting(en)')
            ->assertSuccessful();
    }

    #[Test]
    public function testAllowsSuspensionStartingBeforeVerdaging(): void
    {
        $petition = $this->createBezwaarPetition('2024000011');

        $file = $this->createTestFile([$this->row('2024000011', '12-2-2025', '250121#250204#250311#250325')]);

        $this->artisan('petition:backfill-bezwaar-terms', ['file' => $file, '--commit' => true])
            ->expectsOutputToContain('1 verdaging(en) en 2 opschorting(en)')
            ->assertSuccessful();

        $this->assertSame(2, $petition->petitionTerms()->where('type', TermType::SUSPENSION)->count());
    }

    #[Test]
    public function testSkipsWholePetitionWhenNumberOfSuspensionDatesIsOdd(): void
    {
        $petition = $this->createBezwaarPetition('2024000012');

        $file = $this->createTestFile([$this->row('2024000012', '29-1-2025', '250227#250404#250408')]);

        $this->artisan('petition:backfill-bezwaar-terms', ['file' => $file, '--commit' => true])
            ->expectsOutputToContain('Ongeldige data in Excel (zaak niet aangepast) (aantal: 1)')
            ->expectsOutputToContain('Oneven aantal datums')
            ->assertSuccessful();

        $this->assertSame(2, $petition->petitionTerms()->count());
    }

    #[Test]
    public function testSkipsPetitionWhenSuspensionEndsBeforeItStarts(): void
    {
        $petition = $this->createBezwaarPetition('2024000013');

        $file = $this->createTestFile([$this->row('2024000013', '', '250404#250227')]);

        $this->artisan('petition:backfill-bezwaar-terms', ['file' => $file, '--commit' => true])
            ->expectsOutputToContain('Einddatum voor startdatum')
            ->assertSuccessful();

        $this->assertSame(2, $petition->petitionTerms()->count());
    }

    #[Test]
    public function testSkipsPetitionWithInvalidDates(): void
    {
        $first = $this->createBezwaarPetition('2024000014');
        $second = $this->createBezwaarPetition('2024000015');
        $third = $this->createBezwaarPetition('2024000016');

        $file = $this->createTestFile([
            $this->row('2024000014', '31-2-2025', ''),
            $this->row('2024000015', '2025-03-12', ''),
            $this->row('2024000016', '', '250230#250304'),
        ]);

        $this->artisan('petition:backfill-bezwaar-terms', ['file' => $file, '--commit' => true])
            ->expectsOutputToContain('Ongeldige data in Excel (zaak niet aangepast) (aantal: 3)')
            ->assertSuccessful();

        $this->assertSame(2, $first->petitionTerms()->count());
        $this->assertSame(2, $second->petitionTerms()->count());
        $this->assertSame(2, $third->petitionTerms()->count());
    }

    #[Test]
    public function testIgnoresVerdagingEndDateAndAlwaysUsesFortyTwoDays(): void
    {
        $petition = $this->createBezwaarPetition('2024000017');

        $file = $this->createTestFile([$this->row('2024000017', '12-3-2025', '', '2-4-2025')]);

        $this->artisan('petition:backfill-bezwaar-terms', ['file' => $file, '--commit' => true])
            ->doesntExpectOutputToContain('melding(en)')
            ->assertSuccessful();

        $secondTerm = $petition->petitionTerms()->where('type', TermType::SECOND)->firstOrFail();
        $this->assertSame(42, $secondTerm->duration_in_days);
    }

    #[Test]
    public function testValidatesRowContentBeforeLookingUpPetition(): void
    {
        // The petition does not exist, but the invalid data is reported instead of "niet gevonden"
        $file = $this->createTestFile([$this->row('2024999998', '12-3-2025', '250227#250404#250408')]);

        $this->artisan('petition:backfill-bezwaar-terms', ['file' => $file])
            ->expectsOutputToContain('Ongeldige data in Excel (zaak niet aangepast) (aantal: 1)')
            ->doesntExpectOutputToContain('Zaak niet gevonden')
            ->assertSuccessful();
    }

    /**
     * @return array<int, string>
     */
    private function row(string $number, string $verdagingStart, string $opschorting, string $verdagingEnd = ''): array
    {
        return [$number, '', $verdagingStart === '' ? '' : 'verdagen', $verdagingStart, $verdagingEnd, $opschorting];
    }

    private function createBezwaarPetition(string $number, PetitionVariant $variant = PetitionVariant::BEZWAAR): Petition
    {
        $department = Department::factory()->create();
        $petitionType = PetitionType::factory()->create([
            'department_id' => $department->id,
            'type' => $variant,
        ]);

        $petition = Petition::factory()->create([
            'department_id' => $department->id,
            'petition_type_id' => $petitionType->id,
            'number' => $number,
            'date_of_entry' => CalendarDate::create('2024-12-05'),
        ]);

        PetitionTerm::factory()->create([
            'petition_id' => $petition->id,
            'type' => TermType::OBJECTION_PERIOD,
            'start_date' => CalendarDate::create('2024-12-06'),
            'duration_in_days' => 42,
        ]);
        PetitionTerm::factory()->create([
            'petition_id' => $petition->id,
            'type' => TermType::FIRST,
            'start_date' => CalendarDate::create('2025-01-17'),
            'duration_in_days' => 42,
        ]);

        return $petition;
    }

    private function createTerm(Petition $petition, TermType $type): void
    {
        PetitionTerm::factory()->create([
            'petition_id' => $petition->id,
            'type' => $type,
            'start_date' => CalendarDate::create('2025-02-01'),
            'duration_in_days' => 30,
        ]);
    }

    /**
     * @param array<int, array<int, string>> $rows
     * @param array<int, string> $header
     */
    private function createTestFile(array $rows, array $header = self::HEADER): string
    {
        $path = Storage::disk('local')->path(sprintf('test-bezwaar-%s.csv', uniqid()));

        $handle = fopen($path, 'w');
        $this->assertNotFalse($handle);
        fputcsv($handle, $header, escape: '\\');
        foreach ($rows as $row) {
            fputcsv($handle, $row, escape: '\\');
        }
        fclose($handle);

        return $path;
    }
}
