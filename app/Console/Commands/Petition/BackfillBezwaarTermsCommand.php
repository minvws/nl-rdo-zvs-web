<?php

declare(strict_types=1);

namespace App\Console\Commands\Petition;

use App\Actions\Petition\PetitionTermsUpdateAction;
use App\Enums\PetitionVariant;
use App\Enums\TermType;
use App\Enums\TimelineType;
use App\Imports\RawSheetImport;
use App\Models\Petition;
use App\Models\PetitionTerm;
use App\Services\Terms\TermDateCalculator;
use App\ValueObjects\CalendarDate;
use DateTimeImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Casts\ArrayObject;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use RuntimeException;
use Throwable;

use function array_filter;
use function collect;
use function count;
use function explode;
use function file_exists;
use function implode;
use function is_array;
use function is_scalar;
use function sprintf;
use function strtolower;
use function trim;

/**
 * One-time migration: backfill verdaging and opschorting V1 terms for bezwaar petitions from an Excel file. Existing
 * petitions already have an objection period and legal term. Only additions are made, never changes. Petitions that
 * already use the term engine V2 (events) are not touched.
 *
 * Usage: php artisan petition:backfill-bezwaar-terms /path/to/file.xlsx [--commit]
 *
 * Excel columns (by position, the first row is a header row):
 * - A: SYS_zoekcode (petition number)
 * - D: Begindatum verdaging (text, d-m-yyyy). The verdaging always has a duration of 42 days, column E (the
 *   Einddatum verdaging) is not used.
 * - F: Opschorting (text, yymmdd#yymmdd#yymmdd#yymmdd...). Every pair of dates is one period of suspension.
 *
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
#[Description('Vul verdagingen en opschortingen van bezwaren aan vanuit een Excel-bestand')]
#[Signature('petition:backfill-bezwaar-terms
    {file : Pad naar het Excel-bestand}
    {--commit : Wijzigingen opslaan (standaard dry-run)}')]
class BackfillBezwaarTermsCommand extends Command
{
    private const int VERDAGING_DURATION_IN_DAYS = 42;

    private const int COLUMN_NUMBER = 0;

    private const int COLUMN_VERDAGING_START = 3;

    private const int COLUMN_OPSCHORTING = 5;

    private const string EXPECTED_FIRST_HEADER = 'sys_zoekcode';

    private const string REASON_NOT_FOUND = 'Zaak niet gevonden';

    private const string REASON_NOT_BEZWAAR = 'Zaak is geen bezwaar';

    private const string REASON_TERM_ENGINE_V2 = 'Zaak gebruikt al termijnen-engine V2 (niet aangepast)';

    private const string REASON_NO_TERMS = 'Zaak heeft nog geen termijnen (niet aangepast)';

    private const string REASON_OTHER_TERMS_EXIST = 'Zaak heeft al andere termijnen dan bezwaar- en wettelijke termijn (niet aangepast)';

    private const string REASON_INVALID_DATA = 'Ongeldige data in Excel (zaak niet aangepast)';

    private const string REASON_TERM_CALCULATION_FAILED = 'Termijnberekening mislukt (zaak niet aangepast)';

    /** @var array<int, array{row: int, number: string, reason: string, detail: string}> */
    private array $skipped = [];

    private int $rowsWithoutNumber = 0;

    private int $rowsWithoutData = 0;

    /** @var array<int, array{row: int, number: string, verdagingen: int, opschortingen: int}> */
    private array $updates = [];

    private int $petitionsUpdated = 0;

    private int $verdagingSuccesses = 0;

    private int $opschortingSuccesses = 0;

    public function __construct(
        private readonly PetitionTermsUpdateAction $petitionTermsUpdateAction,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        /** @var string $filePath */
        $filePath = $this->argument('file');
        $isDryRun = !$this->option('commit');

        if (!file_exists($filePath)) {
            $this->error(sprintf('File not found: %s', $filePath));

            return self::FAILURE;
        }

        if ($isDryRun) {
            $this->warn('DRY RUN MODE - No changes will be made to the database');
        }

        $rows = $this->readRows($filePath);
        if (!$rows instanceof Collection) {
            return self::FAILURE;
        }

        foreach ($rows as $index => $row) {
            // +2: the header row is row 1 and $index is zero based
            $this->processRow($row, $index + 2, $isDryRun);
        }

        $this->printSummary($isDryRun);

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, Collection<int|string, mixed>>|null
     */
    private function readRows(string $filePath): ?Collection
    {
        try {
            /** @var Collection<int, mixed|Collection<int, mixed|Collection<int, mixed>>> $rawData */
            $rawData = Excel::toCollection(new RawSheetImport(), $filePath);
        } catch (Throwable $throwable) {
            $this->error(sprintf('Error reading Excel file: %s', $throwable->getMessage()));

            return null;
        }

        $sheetData = $rawData->get(0, collect());
        $header = $sheetData instanceof Collection ? $sheetData->first() : null;
        if (
            !$sheetData instanceof Collection
            || !$header instanceof Collection
            || strtolower($this->cellValue($header, self::COLUMN_NUMBER)) !== self::EXPECTED_FIRST_HEADER
        ) {
            $this->error('Excel file must have "SYS_zoekcode" as first column.');

            return null;
        }

        /** @var Collection<int, Collection<int|string, mixed>> $rows */
        $rows = $sheetData
            ->slice(1)
            ->filter(static fn(mixed $row): bool => $row instanceof Collection)
            ->values();

        return $rows;
    }

    /**
     * @param Collection<int|string, mixed> $row
     */
    private function processRow(Collection $row, int $rowNumber, bool $isDryRun): void
    {
        $number = $this->cellValue($row, self::COLUMN_NUMBER);
        $verdagingStart = $this->cellValue($row, self::COLUMN_VERDAGING_START);
        $opschorting = $this->cellValue($row, self::COLUMN_OPSCHORTING);

        if ($number === '') {
            // Completely empty rows are ignored, rows with other data but without a number are counted
            $this->rowsWithoutNumber += $row->contains(
                static fn(mixed $value): bool => is_scalar($value) && trim((string) $value) !== '',
            ) ? 1 : 0;

            return;
        }

        if ($verdagingStart === '' && $opschorting === '') {
            $this->rowsWithoutData++;

            return;
        }

        // Everything in the sheet row is validated first, only then the state of the petition is checked
        try {
            $verdagingStartDate = $verdagingStart === '' ? null : $this->parseDate($verdagingStart, 'j-n-Y', 'Begindatum verdaging');
            $suspensionPeriods = $this->parseSuspensionPeriods($opschorting);
        } catch (RuntimeException $runtimeException) {
            $this->skip($rowNumber, $number, self::REASON_INVALID_DATA, $runtimeException->getMessage());

            return;
        }

        $petition = Petition::query()->with('petitionType')->where('number', $number)->first();
        if (!$petition instanceof Petition) {
            $this->skip($rowNumber, $number, self::REASON_NOT_FOUND);

            return;
        }

        $reason = $this->reasonToSkip($petition);
        if ($reason !== null) {
            $this->skip($rowNumber, $number, $reason);

            return;
        }

        $this->addTerms($petition, $rowNumber, $verdagingStartDate, $suspensionPeriods, $isDryRun);
    }

    private function reasonToSkip(Petition $petition): ?string
    {
        return match (true) {
            $petition->petitionType->type !== PetitionVariant::BEZWAAR => self::REASON_NOT_BEZWAAR,
            $petition->isTermEngineConverted() => self::REASON_TERM_ENGINE_V2,
            !$petition->petitionTerms()->exists() => self::REASON_NO_TERMS,
            $this->hasOtherTerms($petition) => self::REASON_OTHER_TERMS_EXIST,
            default => null,
        };
    }

    /**
     * @param array<int, array{0: CalendarDate, 1: CalendarDate}> $suspensionPeriods
     */
    private function addTerms(
        Petition $petition,
        int $rowNumber,
        ?CalendarDate $verdagingStart,
        array $suspensionPeriods,
        bool $isDryRun,
    ): void {
        try {
            $this->persistTerms($petition, $verdagingStart, $suspensionPeriods, $isDryRun);
        } catch (Throwable $throwable) {
            $this->skip($rowNumber, $petition->number, self::REASON_TERM_CALCULATION_FAILED, $throwable->getMessage());

            return;
        }

        $this->petitionsUpdated++;
        $verdagingCount = (int) ($verdagingStart instanceof CalendarDate);
        $this->verdagingSuccesses += $verdagingCount;
        $this->opschortingSuccesses += count($suspensionPeriods);
        $this->updates[] = [
            'row' => $rowNumber,
            'number' => $petition->number,
            'verdagingen' => $verdagingCount,
            'opschortingen' => count($suspensionPeriods),
        ];
    }

    /**
     * Dry-run does the real work as well, to surface calculation errors, but never keeps it.
     *
     * @param array<int, array{0: CalendarDate, 1: CalendarDate}> $suspensionPeriods
     *
     * @throws Throwable
     */
    private function persistTerms(
        Petition $petition,
        ?CalendarDate $verdagingStart,
        array $suspensionPeriods,
        bool $isDryRun,
    ): void {
        DB::beginTransaction();

        try {
            if ($verdagingStart instanceof CalendarDate) {
                $this->createTerm($petition, TermType::SECOND, $verdagingStart, self::VERDAGING_DURATION_IN_DAYS);
            }

            foreach ($suspensionPeriods as [$start, $end]) {
                $this->createTerm($petition, TermType::SUSPENSION, $start, TermDateCalculator::calculateDuration($start, $end));
            }

            // Recalculate the term dates and deadline, so the result is consistent with adding the terms in the UI
            $petition->load('petitionTerms');
            $this->petitionTermsUpdateAction->execute($petition);
        } catch (Throwable $throwable) {
            DB::rollBack();

            throw $throwable;
        }

        if ($isDryRun) {
            DB::rollBack();

            return;
        }

        DB::commit();
    }

    private function createTerm(Petition $petition, TermType $type, CalendarDate $startDate, int $duration): void
    {
        PetitionTerm::query()->create([
            'petition_id' => $petition->id,
            'type' => $type,
            'start_date' => $startDate,
            'duration_in_days' => $duration,
            'penalty_amount_in_euros' => 0,
        ]);

        // Same timeline item as when a term is added in the UI, so the origin of the term is visible afterwards
        $petition->timelineItems()->create([
            'type' => TimelineType::TERM_CREATED,
            'user_id' => null,
            'data' => new ArrayObject(['term_type' => $type, 'migrated' => true]),
        ]);
    }

    /**
     * Only the objection period and the legal term (FIRST) are expected. Anything else means the petition has been
     * worked on already, and adding terms would shift the existing ones.
     */
    private function hasOtherTerms(Petition $petition): bool
    {
        return $petition->petitionTerms()
            ->whereNotIn('type', [TermType::OBJECTION_PERIOD, TermType::FIRST])
            ->exists();
    }

    /**
     * Parses "yymmdd#yymmdd#yymmdd#yymmdd" into chronologically sorted periods. The dates in the sheet are not
     * always in chronological order, while the term calculation depends on it.
     *
     * @return array<int, array{0: CalendarDate, 1: CalendarDate}>
     *
     * @throws RuntimeException
     */
    private function parseSuspensionPeriods(string $value): array
    {
        $dates = collect(explode('#', $value))
            ->map(static fn(string $date): string => trim($date))
            ->filter(static fn(string $date): bool => $date !== '')
            ->values();

        if ($dates->count() % 2 !== 0) {
            throw new RuntimeException(sprintf('Oneven aantal datums in opschorting: %s', $value));
        }

        $periods = $dates
            ->chunk(2)
            ->map(fn(Collection $pair): array => [
                $this->parseDate('20' . $pair->first(), 'Ymd', 'Opschorting'),
                $this->parseDate('20' . $pair->last(), 'Ymd', 'Opschorting'),
            ])
            ->sortBy(static fn(array $period): string => $period[0]->toDateString())
            ->values();

        $reversed = $periods->first(static fn(array $period): bool => $period[1]->isBefore($period[0]));
        if (is_array($reversed)) {
            throw new RuntimeException(sprintf('Einddatum voor startdatum in opschorting: %s tot %s', $reversed[0], $reversed[1]));
        }

        return $periods->all();
    }

    /**
     * Strict parsing: dates that PHP would silently roll over (for example 31-2-2025) are rejected as well.
     *
     * @throws RuntimeException
     */
    private function parseDate(string $value, string $format, string $label): CalendarDate
    {
        $date = DateTimeImmutable::createFromFormat('!' . $format, $value);

        if ($date === false || DateTimeImmutable::getLastErrors() !== false) {
            throw new RuntimeException(sprintf('%s: ongeldige datum "%s"', $label, $value));
        }

        return CalendarDate::instance($date);
    }

    /**
     * @param Collection<int|string, mixed> $row
     */
    private function cellValue(Collection $row, int $column): string
    {
        $value = $row->get($column);

        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function skip(int $row, string $number, string $reason, string $detail = ''): void
    {
        $this->skipped[] = ['row' => $row, 'number' => $number, 'reason' => $reason, 'detail' => $detail];
    }

    private function printSummary(bool $isDryRun): void
    {
        $this->info(sprintf(
            '%s %d zaak/zaken: %d verdaging(en) en %d opschorting(en).',
            $isDryRun ? 'Dry run voltooid. Zou aanpassen:' : 'Aangepast:',
            $this->petitionsUpdated,
            $this->verdagingSuccesses,
            $this->opschortingSuccesses,
        ));
        $this->line(sprintf(
            'Rijen overgeslagen vanwege missende data (aantal): %d zonder zaaknummer, %d zonder verdaging en opschorting (niets te doen).',
            $this->rowsWithoutNumber,
            $this->rowsWithoutData,
        ));

        foreach ($this->updates as $update) {
            $this->line(sprintf(
                '  Rij %d, zaak %s: %d verdaging(en), %d opschorting(en)',
                $update['row'],
                $update['number'],
                $update['verdagingen'],
                $update['opschortingen'],
            ));
        }

        if ($this->skipped === []) {
            return;
        }

        $this->warn(sprintf("\n%d melding(en) over overgeslagen zaken of onderdelen:", count($this->skipped)));

        $byReason = collect($this->skipped)->groupBy('reason');
        foreach ($byReason as $reason => $items) {
            $this->line(sprintf('%s (aantal: %d)', $reason, $items->count()));
            foreach ($items as $item) {
                $this->line(sprintf(
                    '  Rij %d, zaak %s',
                    $item['row'],
                    implode(' - ', array_filter([$item['number'], $item['detail']])),
                ));
            }
        }
    }
}
