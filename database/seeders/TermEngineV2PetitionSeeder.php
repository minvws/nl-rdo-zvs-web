<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\Petition\PetitionCreateAction;
use App\Actions\PetitionEvent\PetitionEventsPersistenceAction;
use App\Enums\AdjournmentEndReason;
use App\Enums\HearingForm;
use App\Enums\PetitionEventType;
use App\Enums\PetitionVariant;
use App\Enums\ResultType;
use App\Enums\RevisedDecisionReason;
use App\Enums\StatusGroup;
use App\Enums\SuspensionType;
use App\Factories\PetitionEventDataFactory;
use App\Models\Department;
use App\Models\Petition;
use App\Models\PetitionCategory;
use App\Models\PetitionEvent;
use App\Models\PetitionStatus;
use App\Models\PetitionStatusHistory;
use App\Models\PetitionType;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Config;

use function array_keys;
use function array_map;
use function array_slice;
use function in_array;
use function intdiv;
use function max;
use function min;
use function sprintf;

/**
 * Seeds petitions that run on the term engine v2 (petition events)
 *
 * Every petition is named after the scenario it demonstrates and all dates are relative to today, so
"deadline almost over" stays almost over no matter when the database is seeded.
 *
 * Every scenario that is not closed yet automatically gets a second petition in which the scenario is closed by a
 * final decision (daarna afgerond met besluit). Add a scenario to the lists below and its closed variant follows by
 * itself, see withClosedVariants().
 *
 * @phpstan-type EventData array{type: PetitionEventType, days_ago: int, duration?: int, penalties?: list<array{amount: int, duration: int}>, suspension_type?: SuspensionType, result_type?: ResultType, hearing_form?: HearingForm, reasoning?: string, withdrawal_duration?: int}
 * @phpstan-type Scenario array{team: string, type: string, variant: PetitionVariant, name: string, description: string, title?: string, status_group?: StatusGroup|null, events: list<EventData>}
 */
class TermEngineV2PetitionSeeder extends Seeder
{
    private const string TEAM_NAME = "Team test scenario's";

    public function __construct(
        private readonly PetitionCreateAction $petitionCreateAction,
        private readonly PetitionEventsPersistenceAction $petitionEventsPersistenceAction,
    ) {
    }

    private const array RECEIPT_EVENT_TYPES = [
        PetitionEventType::RECEIPT_OF_OBJECTION,
        PetitionEventType::PETITION_RECEIVED,
        PetitionEventType::RECEIPT_OF_COMPLAINT,
        PetitionEventType::RECEIPT_OF_OPPOSITION,
        PetitionEventType::RECEIPT_OF_CIVIL_PROCEEDING,
        PetitionEventType::RECEIPT_OF_REVISED_DECISION,
    ];

    public function run(): void
    {
        // Petitions only get events instead of terms when the term engine v2 is enabled
        Config::set('app.features.term_engine_v2', true);

        $user = User::query()->where('email', 'admin@minvws.nl')->firstOrFail();

        foreach (self::scenarios() as $scenario) {
            // Disabled variants have no petition types seeded, see DatabaseSeeder.
            if (!in_array($scenario['variant'], PetitionVariant::enabled(), true)) {
                continue;
            }

            $this->createPetition($scenario, $user);
        }
    }

    /**
     * @return list<Scenario>
     */
    public static function scenarios(): array
    {
        $scenarios = [
            ...self::bezwaarScenarios('team-c', 'Bezwaarprocedure'),
            ...self::committeeBezwaarScenarios(),
            ...self::wooScenarios('team-a', 'WOO-verzoek'),
            ...self::wooScenarios('team-b', 'WOO-verzoek (covid-19)'),
            ...self::teamDScenarios(),
            ...self::klachtScenarios(),
            ...self::verzetScenarios(),
            ...self::civieleProcedureScenarios(),
            ...self::herzieningBobScenarios(),
        ];

        foreach (array_keys($scenarios) as $index) {
            $scenarios[$index]['title'] = sprintf('scenario-%03d', $index + 1);
        }

        return $scenarios;
    }

    /**
     * @return list<Scenario>
     */
    private static function bezwaarScenarios(string $team, string $type): array
    {
        $scenarios = [
            'Net ontvangen' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PRIMARY_DECISION, 5, 42),
                    self::event(PetitionEventType::RECEIPT_OF_OBJECTION, 2, 42),
                ],
            ],
            'Lopend, ruim binnen de beslistermijn' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PRIMARY_DECISION, 30, 42),
                    self::event(PetitionEventType::RECEIPT_OF_OBJECTION, 20, 42),
                ],
            ],
            'Beslistermijn verloopt over 3 dagen' => [
                'status_group' => null,
                'events' => self::objection(71),
            ],
            'Beslistermijn verstreken, nog geen ingebrekestelling' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PRIMARY_DECISION, 90, 42),
                    self::event(PetitionEventType::RECEIPT_OF_OBJECTION, 80, 42),
                ],
            ],
            'Verdaagd met 6 weken' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PRIMARY_DECISION, 60, 42),
                    self::event(PetitionEventType::RECEIPT_OF_OBJECTION, 50, 42),
                    self::event(PetitionEventType::ADJOURNMENT, 20, 42),
                ],
            ],
            'Opgeschort met brief, opschorting loopt' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PRIMARY_DECISION, 50, 42),
                    self::event(PetitionEventType::RECEIPT_OF_OBJECTION, 40, 42),
                    self::event(PetitionEventType::LETTER_OF_SUSPENSION_SENT, 10, 28, suspensionType: SuspensionType::SUSPENSION),
                ],
            ],
            'Opschorting vroegtijdig beeindigd' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PRIMARY_DECISION, 60, 42),
                    self::event(PetitionEventType::RECEIPT_OF_OBJECTION, 50, 42),
                    self::event(PetitionEventType::LETTER_OF_SUSPENSION_SENT, 30, 28, suspensionType: SuspensionType::SUSPENSION),
                    self::event(PetitionEventType::SUSPENSION_END, 15),
                ],
            ],
            'Opschorting voor het specificeren van gronden' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PRIMARY_DECISION, 40, 42),
                    self::event(PetitionEventType::RECEIPT_OF_OBJECTION, 30, 42),
                    self::event(PetitionEventType::LETTER_OF_SUSPENSION_SENT, 25, 14, suspensionType: SuspensionType::SPECIFICATION),
                ],
            ],
            'Opschorting voor overleg met bezwaarde' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PRIMARY_DECISION, 40, 42),
                    self::event(PetitionEventType::RECEIPT_OF_OBJECTION, 30, 42),
                    self::event(PetitionEventType::LETTER_OF_SUSPENSION_SENT, 12, 28, suspensionType: SuspensionType::CONSULTATION),
                ],
            ],
            'Gespecificeerde aanhouding' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PRIMARY_DECISION, 40, 42),
                    self::event(PetitionEventType::RECEIPT_OF_OBJECTION, 30, 42),
                    self::event(
                        PetitionEventType::LETTER_OF_SUSPENSION_SENT,
                        10,
                        28,
                        suspensionType: SuspensionType::SPECIFIED_ADJOURNMENT,
                    ),
                ],
            ],
            'Ongespecificeerde aanhouding loopt nog' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PRIMARY_DECISION, 50, 42),
                    self::event(PetitionEventType::RECEIPT_OF_OBJECTION, 40, 42),
                    self::event(
                        PetitionEventType::UNSPECIFIED_ADJOURNMENT,
                        10,
                        withdrawalDuration: 28,
                        reasoning: 'Wachten op uitspraak in een gerelateerde zaak.',
                    ),
                ],
            ],
            'Ongespecificeerde aanhouding beeindigd door gebeurtenis' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PRIMARY_DECISION, 60, 42),
                    self::event(PetitionEventType::RECEIPT_OF_OBJECTION, 50, 42),
                    self::event(
                        PetitionEventType::UNSPECIFIED_ADJOURNMENT,
                        30,
                        withdrawalDuration: 28,
                        reasoning: 'Wachten op uitspraak in een gerelateerde zaak.',
                    ),
                    self::event(PetitionEventType::UNSPECIFIED_ADJOURNMENT_END, 5, reasoning: AdjournmentEndReason::Event->value),
                ],
            ],
            'Ongespecificeerde aanhouding ingetrokken' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PRIMARY_DECISION, 60, 42),
                    self::event(PetitionEventType::RECEIPT_OF_OBJECTION, 50, 42),
                    self::event(
                        PetitionEventType::UNSPECIFIED_ADJOURNMENT,
                        30,
                        withdrawalDuration: 28,
                        reasoning: 'Bezwaarde vroeg om uitstel.',
                    ),
                    self::event(PetitionEventType::UNSPECIFIED_ADJOURNMENT_END, 5, reasoning: AdjournmentEndReason::Withdrawal->value),
                ],
            ],
            'Hoorzitting ingepland' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PRIMARY_DECISION, 30, 42),
                    self::event(PetitionEventType::RECEIPT_OF_OBJECTION, 20, 42),
                    self::event(PetitionEventType::MEETING_SCHEDULED, 5, 21),
                ],
            ],
            'Hoorzitting gehouden, digitaal' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PRIMARY_DECISION, 40, 42),
                    self::event(PetitionEventType::RECEIPT_OF_OBJECTION, 30, 42),
                    self::event(PetitionEventType::HEARING_DATE, 8, hearingForm: HearingForm::DIGITAL),
                ],
            ],
            'Ingebrekestelling ontvangen, dwangsom loopt' => [
                'status_group' => null,
                'events' => [
                    ...self::objection(90),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 8, 14, penalties: self::noticeOfDefaultPenalties(3)),
                ],
            ],
            'Ingebrekestelling ontvangen, dwangsom verbeurd' => [
                'status_group' => null,
                'events' => [
                    ...self::objection(150),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 65, 14, penalties: self::noticeOfDefaultPenalties(3)),
                ],
            ],
            'Ingebrekestelling ingetrokken' => [
                'status_group' => null,
                'events' => [
                    ...self::objection(90),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 8, 14, penalties: self::noticeOfDefaultPenalties(1)),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_WITHDRAWN, 4),
                ],
            ],
            'Beroep niet tijdig ingesteld, dwangsom loopt' => [
                'status_group' => null,
                'events' => [
                    ...self::objection(190),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 100, 14, penalties: self::noticeOfDefaultPenalties(3)),
                    self::event(PetitionEventType::RECEIPT_APPEAL_NOT_TIMELY, 40),
                    self::event(PetitionEventType::APPEAL_DECISION_NOT_TIMELY, 30, 14, penalties: self::appealNotTimelyPenalties()),
                ],
            ],
            'Afgerond, gegrond binnen de termijn' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::PRIMARY_DECISION, 60, 42),
                    self::event(PetitionEventType::RECEIPT_OF_OBJECTION, 50, 42),
                    self::event(
                        PetitionEventType::FINAL_RESULT,
                        10,
                        resultType: ResultType::FINAL_DECISION,
                        reasoning: 'Bezwaar gegrond verklaard.',
                    ),
                ],
            ],
            'Afgerond, bezwaar ingetrokken' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::PRIMARY_DECISION, 40, 42),
                    self::event(PetitionEventType::RECEIPT_OF_OBJECTION, 30, 42),
                    self::event(PetitionEventType::FINAL_RESULT, 12, resultType: ResultType::WITHDRAWN),
                ],
            ],
            'Afgerond, doorgezonden' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    ...self::objection(30),
                    self::event(
                        PetitionEventType::FINAL_RESULT,
                        7,
                        resultType: ResultType::FORWARDED,
                        reasoning: 'Doorgezonden naar het bevoegde bestuursorgaan.',
                    ),
                ],
            ],
            'Beroep niet tijdig ontvangen, nog zonder beslissing' => [
                'status_group' => null,
                'events' => [
                    ...self::objection(150),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 60, 14, penalties: self::noticeOfDefaultPenalties(3)),
                    self::event(PetitionEventType::RECEIPT_APPEAL_NOT_TIMELY, 20),
                ],
            ],
            'Beroep niet tijdig ontvangen zonder ingebrekestelling' => [
                'status_group' => null,
                'events' => [
                    ...self::objection(100),
                    self::event(PetitionEventType::RECEIPT_APPEAL_NOT_TIMELY, 15),
                ],
            ],
            'Beroep niet tijdig ingesteld, dwangsom verbeurd' => [
                'status_group' => null,
                'events' => [
                    ...self::objection(400),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 300, 14, penalties: self::noticeOfDefaultPenalties(3)),
                    self::event(PetitionEventType::RECEIPT_APPEAL_NOT_TIMELY, 250),
                    self::event(PetitionEventType::APPEAL_DECISION_NOT_TIMELY, 240, 14, penalties: self::appealNotTimelyPenalties()),
                ],
            ],
            'Tweede ingebrekestelling na intrekking van de eerste' => [
                'status_group' => null,
                'events' => [
                    ...self::objection(150),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 65, 14, penalties: self::noticeOfDefaultPenalties(3)),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_WITHDRAWN, 50),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 30, 14, penalties: self::noticeOfDefaultPenalties(3)),
                ],
            ],
            'Opschorting beeindigd, daarna ingebrekestelling' => [
                'status_group' => null,
                'events' => [
                    ...self::objection(130),
                    self::event(PetitionEventType::LETTER_OF_SUSPENSION_SENT, 100, 28, suspensionType: SuspensionType::SUSPENSION),
                    self::event(PetitionEventType::SUSPENSION_END, 80),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 30, 14, penalties: self::noticeOfDefaultPenalties(3)),
                ],
            ],
            'Verdaagd, daarna ingebrekestelling' => [
                'status_group' => null,
                'events' => [
                    ...self::objection(130),
                    self::event(PetitionEventType::ADJOURNMENT, 100, 42),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 5, 14, penalties: self::noticeOfDefaultPenalties(3)),
                ],
            ],
            'Ongespecificeerde aanhouding beeindigd, daarna ingebrekestelling' => [
                'status_group' => null,
                'events' => [
                    ...self::objection(130),
                    self::event(
                        PetitionEventType::UNSPECIFIED_ADJOURNMENT,
                        110,
                        withdrawalDuration: 28,
                        reasoning: 'Wachten op uitspraak in een gerelateerde zaak.',
                    ),
                    self::event(PetitionEventType::UNSPECIFIED_ADJOURNMENT_END, 90, reasoning: AdjournmentEndReason::Event->value),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 30, 14, penalties: self::noticeOfDefaultPenalties(3)),
                ],
            ],
            'Twee opschortingen na elkaar' => [
                'status_group' => null,
                'events' => [
                    ...self::objection(80),
                    self::event(PetitionEventType::LETTER_OF_SUSPENSION_SENT, 50, 14, suspensionType: SuspensionType::SPECIFICATION),
                    self::event(PetitionEventType::SUSPENSION_END, 40),
                    self::event(PetitionEventType::LETTER_OF_SUSPENSION_SENT, 20, 28, suspensionType: SuspensionType::CONSULTATION),
                ],
            ],
            'Twee ongespecificeerde aanhoudingen na elkaar' => [
                'status_group' => null,
                'events' => [
                    ...self::objection(120),
                    self::event(PetitionEventType::UNSPECIFIED_ADJOURNMENT, 90, withdrawalDuration: 28, reasoning: 'Eerste aanhouding.'),
                    self::event(PetitionEventType::UNSPECIFIED_ADJOURNMENT_END, 70, reasoning: AdjournmentEndReason::Withdrawal->value),
                    self::event(PetitionEventType::UNSPECIFIED_ADJOURNMENT, 30, withdrawalDuration: 28, reasoning: 'Tweede aanhouding.'),
                ],
            ],
            'Hoorzitting telefonisch gehouden' => [
                'status_group' => null,
                'events' => [
                    ...self::objection(40),
                    self::event(PetitionEventType::HEARING_DATE, 8, hearingForm: HearingForm::TELEPHONE),
                ],
            ],
            'Hoorzitting fysiek gehouden' => [
                'status_group' => null,
                'events' => [
                    ...self::objection(40),
                    self::event(PetitionEventType::HEARING_DATE, 8, hearingForm: HearingForm::PHYSICAL),
                ],
            ],
            'Hoorzitting ingepland en gehouden' => [
                'status_group' => null,
                'events' => [
                    ...self::objection(50),
                    self::event(PetitionEventType::MEETING_SCHEDULED, 30, 21),
                    self::event(PetitionEventType::HEARING_DATE, 8, hearingForm: HearingForm::DIGITAL),
                ],
            ],
            'Hoorzitting gehouden, daarna verdaagd' => [
                'status_group' => null,
                'events' => [
                    ...self::objection(60),
                    self::event(PetitionEventType::HEARING_DATE, 30, hearingForm: HearingForm::PHYSICAL),
                    self::event(PetitionEventType::ADJOURNMENT, 10, 42),
                ],
            ],
        ];

        return self::toScenarios($scenarios, $team, $type, PetitionVariant::BEZWAAR, 'Bezwaar');
    }

    /**
     * WJZ-BB handles objections through a committee instead of regular hearings.
     *
     * @return list<Scenario>
     */
    private static function committeeBezwaarScenarios(): array
    {
        $scenarios = [
            'Commissiezitting vastgesteld' => [
                'status_group' => StatusGroup::PENDING,
                'events' => [
                    self::event(PetitionEventType::PRIMARY_DECISION, 40, 42),
                    self::event(PetitionEventType::RECEIPT_OF_OBJECTION, 30, 42),
                    self::event(PetitionEventType::COMMITTEE_HEARING_DETERMINED, 10, 42),
                ],
            ],
            'Commissiezitting gehouden' => [
                'status_group' => StatusGroup::PENDING,
                'events' => [
                    self::event(PetitionEventType::PRIMARY_DECISION, 70, 42),
                    self::event(PetitionEventType::RECEIPT_OF_OBJECTION, 60, 42),
                    self::event(PetitionEventType::COMMITTEE_HEARING_DETERMINED, 40, 42),
                    self::event(PetitionEventType::HEARING_DATE, 10, hearingForm: HearingForm::COMMITTEE),
                ],
            ],
            'Commissiezitting en ingebrekestelling' => [
                'status_group' => StatusGroup::PENDING,
                'events' => [
                    ...self::objection(190),
                    self::event(PetitionEventType::COMMITTEE_HEARING_DETERMINED, 150, 42),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 40, 14, penalties: self::noticeOfDefaultPenalties(3)),
                ],
            ],
            'Afgerond na commissieadvies' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::PRIMARY_DECISION, 90, 42),
                    self::event(PetitionEventType::RECEIPT_OF_OBJECTION, 80, 42),
                    self::event(PetitionEventType::COMMITTEE_HEARING_DETERMINED, 55, 42),
                    self::event(PetitionEventType::HEARING_DATE, 30, hearingForm: HearingForm::COMMITTEE),
                    self::event(PetitionEventType::FINAL_RESULT, 5, resultType: ResultType::FINAL_DECISION),
                ],
            ],
        ];

        return self::toScenarios($scenarios, 'wjz-bb', 'Bezwaarprocedure', PetitionVariant::BEZWAAR, 'Bezwaar commissie');
    }

    /**
     * @return list<Scenario>
     */
    private static function wooScenarios(string $team, string $type): array
    {
        $penalties = [
            ['amount' => 100, 'duration' => 150],
        ];

        $scenarios = [
            'Net ontvangen' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 2, 28),
                ],
            ],
            'Lopend, ruim binnen de beslistermijn' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 10, 28),
                ],
            ],
            'Beslistermijn verloopt over 2 dagen' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 26, 28),
                ],
            ],
            'Beslistermijn verstreken, nog geen ingebrekestelling' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 60, 28),
                ],
            ],
            'Verdaagd met 2 weken' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 25, 28),
                    self::event(PetitionEventType::ADJOURNMENT, 5, 14),
                ],
            ],
            'Gesprek met verzoeker ingepland' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 15, 28),
                    self::event(PetitionEventType::MEETING_SCHEDULED, 3, 7),
                ],
            ],
            'Opgeschort voor precisering' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 20, 28),
                    self::event(PetitionEventType::LETTER_OF_SUSPENSION_SENT, 8, 14, suspensionType: SuspensionType::SPECIFICATION),
                ],
            ],
            'Opschorting beeindigd na precisering' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 40, 28),
                    self::event(PetitionEventType::LETTER_OF_SUSPENSION_SENT, 30, 14, suspensionType: SuspensionType::SPECIFICATION),
                    self::event(PetitionEventType::SUSPENSION_END, 20),
                ],
            ],
            'Ongespecificeerde aanhouding loopt nog' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 20, 28),
                    self::event(
                        PetitionEventType::UNSPECIFIED_ADJOURNMENT,
                        7,
                        withdrawalDuration: 14,
                        reasoning: 'Wachten op reactie van een andere bestuursorgaan.',
                    ),
                ],
            ],
            'Deelbesluit verstuurd, zaak loopt door' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 40, 28),
                    self::event(PetitionEventType::SENT_PARTIAL_DECISION, 10),
                ],
            ],
            'Advies buiten de termijn' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 60, 28),
                    self::event(PetitionEventType::OPINION_OUTSIDE_TERM, 20),
                ],
            ],
            'Ingebrekestelling ontvangen, dwangsom loopt' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 70, 28),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 20, 14),
                ],
            ],
            'Ingebrekestelling ingetrokken' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 70, 28),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 25, 14),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_WITHDRAWN, 15),
                ],
            ],
            'Beroep niet tijdig ingesteld' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 150, 28),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 100, 14),
                    self::event(PetitionEventType::RECEIPT_APPEAL_NOT_TIMELY, 60),
                    self::event(PetitionEventType::APPEAL_DECISION_NOT_TIMELY, 50, 14, penalties: $penalties),
                ],
            ],
            'Afgerond met een besluit, nog niet openbaar' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 30, 28),
                    self::event(PetitionEventType::FINAL_RESULT, 5, resultType: ResultType::FINAL_DECISION),
                ],
            ],
            'Afgerond met een besluit, feitelijk verstrekt' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 40, 28),
                    self::event(PetitionEventType::FINAL_RESULT, 12, resultType: ResultType::FINAL_DECISION),
                    self::event(PetitionEventType::ACTUAL_DISCLOSURE, 8),
                ],
            ],
            'Afgerond met een besluit, verstrekt en gepubliceerd' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 60, 28),
                    self::event(PetitionEventType::FINAL_RESULT, 25, resultType: ResultType::FINAL_DECISION),
                    self::event(PetitionEventType::ACTUAL_DISCLOSURE, 15),
                    self::event(PetitionEventType::PUBLICATION_DATE, 3),
                ],
            ],
            'Afgerond op artikel 5.5 verzoek' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 50, 28),
                    self::event(PetitionEventType::FINAL_RESULT, 10, resultType: ResultType::FINAL_DECISION_55_REQUEST),
                ],
            ],
            'Afgerond, verzoek ingetrokken' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 20, 28),
                    self::event(PetitionEventType::FINAL_RESULT, 4, resultType: ResultType::WITHDRAWN),
                ],
            ],
            'Afgerond, doorverwezen' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 20, 28),
                    self::event(PetitionEventType::FINAL_RESULT, 6, resultType: ResultType::FORWARDED),
                ],
            ],
            'Afgerond, informatie was al openbaar' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 20, 28),
                    self::event(PetitionEventType::FINAL_RESULT, 6, resultType: ResultType::ALREADY_PUBLIC),
                ],
            ],
            'Afgerond, afgewezen' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 35, 28),
                    self::event(
                        PetitionEventType::FINAL_RESULT,
                        9,
                        resultType: ResultType::REJECTED,
                        reasoning: 'Uitzonderingsgrond artikel 5.1 Woo.',
                    ),
                ],
            ],
            'Afgerond, niet-ontvankelijk' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 30, 28),
                    self::event(
                        PetitionEventType::FINAL_RESULT,
                        8,
                        resultType: ResultType::DISMISSED,
                        reasoning: 'Verzoek onvoldoende gespecificeerd.',
                    ),
                ],
            ],
            'Afgerond, heroverwogen' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 45, 28),
                    self::event(PetitionEventType::FINAL_RESULT, 9, resultType: ResultType::RECONSIDERED),
                ],
            ],
            'Afgerond, anders' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 30, 28),
                    self::event(
                        PetitionEventType::FINAL_RESULT,
                        6,
                        resultType: ResultType::OTHER,
                        reasoning: 'Verzoek is samengevoegd met een ander verzoek.',
                    ),
                ],
            ],
            'Afgerond op artikel 5.5 verzoek, feitelijk verstrekt' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 50, 28),
                    self::event(PetitionEventType::FINAL_RESULT, 15, resultType: ResultType::FINAL_DECISION_55_REQUEST),
                    self::event(PetitionEventType::ACTUAL_DISCLOSURE, 5),
                ],
            ],
            'Afgewezen en gepubliceerd' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 60, 28),
                    self::event(
                        PetitionEventType::FINAL_RESULT,
                        20,
                        resultType: ResultType::REJECTED,
                        reasoning: 'Uitzonderingsgrond artikel 5.1 Woo.',
                    ),
                    self::event(PetitionEventType::PUBLICATION_DATE, 4),
                ],
            ],
            'Opgeschort voor consultatie' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 20, 28),
                    self::event(PetitionEventType::LETTER_OF_SUSPENSION_SENT, 6, 14, suspensionType: SuspensionType::CONSULTATION),
                ],
            ],
            'Opgeschort, brief verzonden' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 20, 28),
                    self::event(PetitionEventType::LETTER_OF_SUSPENSION_SENT, 6, 14, suspensionType: SuspensionType::SUSPENSION),
                ],
            ],
            'Gespecificeerde aanhouding' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 20, 28),
                    self::event(PetitionEventType::LETTER_OF_SUSPENSION_SENT, 6, 14, suspensionType: SuspensionType::SPECIFIED_ADJOURNMENT),
                ],
            ],
            'Ongespecificeerde aanhouding beeindigd door gebeurtenis' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 50, 28),
                    self::event(
                        PetitionEventType::UNSPECIFIED_ADJOURNMENT,
                        30,
                        withdrawalDuration: 14,
                        reasoning: 'Wachten op reactie van een ander bestuursorgaan.',
                    ),
                    self::event(PetitionEventType::UNSPECIFIED_ADJOURNMENT_END, 10, reasoning: AdjournmentEndReason::Event->value),
                ],
            ],
            'Ongespecificeerde aanhouding ingetrokken' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 50, 28),
                    self::event(
                        PetitionEventType::UNSPECIFIED_ADJOURNMENT,
                        30,
                        withdrawalDuration: 14,
                        reasoning: 'Verzoeker vroeg om uitstel.',
                    ),
                    self::event(PetitionEventType::UNSPECIFIED_ADJOURNMENT_END, 10, reasoning: AdjournmentEndReason::Withdrawal->value),
                ],
            ],
            'Verdaagd, daarna ingebrekestelling' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 100, 28),
                    self::event(PetitionEventType::ADJOURNMENT, 80, 14),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 30, 14),
                ],
            ],
            'Opschorting beeindigd, daarna ingebrekestelling' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 100, 28),
                    self::event(PetitionEventType::LETTER_OF_SUSPENSION_SENT, 80, 14, suspensionType: SuspensionType::SPECIFICATION),
                    self::event(PetitionEventType::SUSPENSION_END, 65),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 20, 14),
                ],
            ],
            'Advies buiten de termijn, daarna ingebrekestelling' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 90, 28),
                    self::event(PetitionEventType::OPINION_OUTSIDE_TERM, 50),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 20, 14),
                ],
            ],
            'Tweede ingebrekestelling na intrekking van de eerste' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 120, 28),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 80, 14),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_WITHDRAWN, 60),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 20, 14),
                ],
            ],
            'Beroep niet tijdig ontvangen, nog zonder beslissing' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 100, 28),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 65, 14),
                    self::event(PetitionEventType::RECEIPT_APPEAL_NOT_TIMELY, 20),
                ],
            ],
            'Beroep niet tijdig ingesteld, dwangsom verbeurd' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 400, 28),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 350, 14),
                    self::event(PetitionEventType::RECEIPT_APPEAL_NOT_TIMELY, 300),
                    self::event(PetitionEventType::APPEAL_DECISION_NOT_TIMELY, 290, 14, penalties: self::appealNotTimelyPenalties()),
                ],
            ],
            'Twee deelbesluiten, zaak loopt door' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 70, 28),
                    self::event(PetitionEventType::SENT_PARTIAL_DECISION, 30),
                    self::event(PetitionEventType::SENT_PARTIAL_DECISION, 10),
                ],
            ],
            'Deelbesluit verstuurd en feitelijk verstrekt' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 50, 28),
                    self::event(PetitionEventType::SENT_PARTIAL_DECISION, 20),
                    self::event(PetitionEventType::ACTUAL_DISCLOSURE, 5),
                ],
            ],
            'Deelbesluit, verstrekt, afgerond en gepubliceerd' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 80, 28),
                    self::event(PetitionEventType::SENT_PARTIAL_DECISION, 50),
                    self::event(PetitionEventType::ACTUAL_DISCLOSURE, 30),
                    self::event(PetitionEventType::FINAL_RESULT, 10, resultType: ResultType::FINAL_DECISION),
                    self::event(PetitionEventType::PUBLICATION_DATE, 3),
                ],
            ],
        ];

        return self::toScenarios($scenarios, $team, $type, PetitionVariant::WOO_VERZOEK, 'Woo');
    }

    /**
     * Team D forwards requests to other departments, which is what the referral events are for.
     *
     * @return list<Scenario>
     */
    private static function teamDScenarios(): array
    {
        $scenarios = [
            'Net ontvangen' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 2, 28),
                ],
            ],
            'Doorverwezen naar een afdeling, wacht op antwoord' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 20, 28),
                    self::event(PetitionEventType::REFERRED_TO_DEPARTMENT, 8),
                ],
            ],
            'Doorverwezen, beslistermijn verstreken zonder antwoord' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 60, 28),
                    self::event(PetitionEventType::REFERRED_TO_DEPARTMENT, 40),
                ],
            ],
            'Doorverwezen en antwoord ontvangen' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 30, 28),
                    self::event(PetitionEventType::REFERRED_TO_DEPARTMENT, 20),
                    self::event(PetitionEventType::ANSWER_RECEIVED, 10),
                ],
            ],
            'Twee keer doorverwezen, tweede antwoord nog open' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 40, 28),
                    self::event(PetitionEventType::REFERRED_TO_DEPARTMENT, 30),
                    self::event(PetitionEventType::ANSWER_RECEIVED, 20),
                    self::event(PetitionEventType::REFERRED_TO_DEPARTMENT, 10),
                ],
            ],
            'Doorverwezen en ongespecificeerde aanhouding' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 40, 28),
                    self::event(PetitionEventType::REFERRED_TO_DEPARTMENT, 30),
                    self::event(
                        PetitionEventType::UNSPECIFIED_ADJOURNMENT,
                        10,
                        withdrawalDuration: 14,
                        reasoning: 'Wachten op antwoord van de afdeling.',
                    ),
                ],
            ],
            'Doorverwezen, antwoord ontvangen en ingebrekestelling' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::PETITION_RECEIVED, 100, 28),
                    self::event(PetitionEventType::REFERRED_TO_DEPARTMENT, 80),
                    self::event(PetitionEventType::ANSWER_RECEIVED, 60),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 20, 14),
                ],
            ],
        ];

        return self::toScenarios($scenarios, 'team-d-woo', 'Informatieverzoek', PetitionVariant::WOO_VERZOEK, 'Woo');
    }

    /**
     * @return list<Scenario>
     */
    private static function klachtScenarios(): array
    {
        $scenarios = [
            'Net ontvangen' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::RECEIPT_OF_COMPLAINT, 2, 42),
                ],
            ],
            'Lopend, ruim binnen de termijn' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::RECEIPT_OF_COMPLAINT, 14, 42),
                ],
            ],
            'Termijn verloopt over 4 dagen' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::RECEIPT_OF_COMPLAINT, 38, 42),
                ],
            ],
            'Termijn verstreken' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::RECEIPT_OF_COMPLAINT, 70, 42),
                ],
            ],
            'Verdaagd met 4 weken' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::RECEIPT_OF_COMPLAINT, 35, 42),
                    self::event(PetitionEventType::ADJOURNMENT, 10, 28),
                ],
            ],
            'Afgerond binnen de termijn' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::RECEIPT_OF_COMPLAINT, 30, 42),
                    self::event(PetitionEventType::FINAL_RESULT, 6, resultType: ResultType::FINAL_DECISION),
                ],
            ],
            'Afgerond buiten de termijn' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::RECEIPT_OF_COMPLAINT, 80, 42),
                    self::event(PetitionEventType::FINAL_RESULT, 10, resultType: ResultType::FINAL_DECISION),
                ],
            ],
            'Afgerond, klacht ingetrokken' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::RECEIPT_OF_COMPLAINT, 25, 42),
                    self::event(PetitionEventType::FINAL_RESULT, 8, resultType: ResultType::WITHDRAWN),
                ],
            ],
            'Afgerond, anders' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::RECEIPT_OF_COMPLAINT, 25, 42),
                    self::event(
                        PetitionEventType::FINAL_RESULT,
                        8,
                        resultType: ResultType::OTHER,
                        reasoning: 'Klacht is niet in behandeling genomen.',
                    ),
                ],
            ],
        ];

        return self::toScenarios($scenarios, 'team-wjz-klachten', 'Klacht', PetitionVariant::KLACHT, 'Klacht');
    }

    /**
     * @return list<Scenario>
     */
    private static function verzetScenarios(): array
    {
        $scenarios = [
            'Net ontvangen' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::RECEIPT_OF_OPPOSITION, 2),
                ],
            ],
            'Zitting geweest' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::RECEIPT_OF_OPPOSITION, 30),
                    self::event(PetitionEventType::COURT_SESSION, 10),
                ],
            ],
            'Verweerschrift ingediend' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::RECEIPT_OF_OPPOSITION, 30),
                    self::event(PetitionEventType::STATEMENT_OF_DEFENCE, 12),
                ],
            ],
            'Meerdere zittingen en verweerschriften door elkaar' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::RECEIPT_OF_OPPOSITION, 60),
                    self::event(PetitionEventType::STATEMENT_OF_DEFENCE, 40),
                    self::event(PetitionEventType::COURT_SESSION, 30),
                    self::event(PetitionEventType::COURT_SESSION, 20),
                    self::event(PetitionEventType::STATEMENT_OF_DEFENCE, 10),
                ],
            ],
            'Afgerond, verzet ingetrokken' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::RECEIPT_OF_OPPOSITION, 40),
                    self::event(PetitionEventType::COURT_SESSION, 20),
                    self::event(PetitionEventType::FINAL_RESULT, 8, resultType: ResultType::WITHDRAWN),
                ],
            ],
            'Afgerond, anders' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::RECEIPT_OF_OPPOSITION, 40),
                    self::event(PetitionEventType::STATEMENT_OF_DEFENCE, 20),
                    self::event(
                        PetitionEventType::FINAL_RESULT,
                        8,
                        resultType: ResultType::OTHER,
                        reasoning: 'Verzet is niet in behandeling genomen.',
                    ),
                ],
            ],
        ];

        return self::toScenarios($scenarios, 'team-c', 'Verzet', PetitionVariant::VERZET, 'Verzet');
    }

    /**
     * @return list<Scenario>
     */
    private static function civieleProcedureScenarios(): array
    {
        $scenarios = [
            'Net ontvangen' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::RECEIPT_OF_CIVIL_PROCEEDING, 2),
                ],
            ],
            'Zitting geweest' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::RECEIPT_OF_CIVIL_PROCEEDING, 30),
                    self::event(PetitionEventType::COURT_SESSION, 10),
                ],
            ],
            'Verweerschrift ingediend' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::RECEIPT_OF_CIVIL_PROCEEDING, 30),
                    self::event(PetitionEventType::STATEMENT_OF_DEFENCE, 12),
                ],
            ],
            'Meerdere zittingen en verweerschriften door elkaar' => [
                'status_group' => null,
                'events' => [
                    self::event(PetitionEventType::RECEIPT_OF_CIVIL_PROCEEDING, 60),
                    self::event(PetitionEventType::STATEMENT_OF_DEFENCE, 40),
                    self::event(PetitionEventType::COURT_SESSION, 30),
                    self::event(PetitionEventType::COURT_SESSION, 20),
                    self::event(PetitionEventType::STATEMENT_OF_DEFENCE, 10),
                ],
            ],
            'Afgerond, procedure ingetrokken' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::RECEIPT_OF_CIVIL_PROCEEDING, 40),
                    self::event(PetitionEventType::COURT_SESSION, 20),
                    self::event(PetitionEventType::FINAL_RESULT, 8, resultType: ResultType::WITHDRAWN),
                ],
            ],
            'Afgerond, anders' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    self::event(PetitionEventType::RECEIPT_OF_CIVIL_PROCEEDING, 40),
                    self::event(PetitionEventType::STATEMENT_OF_DEFENCE, 20),
                    self::event(
                        PetitionEventType::FINAL_RESULT,
                        8,
                        resultType: ResultType::OTHER,
                        reasoning: 'De procedure is niet in behandeling genomen.',
                    ),
                ],
            ],
        ];

        return self::toScenarios($scenarios, 'team-c', 'Civiele procedure', PetitionVariant::CIVIELE_PROCEDURE, 'Civiele procedure');
    }

    /**
     * @return list<Scenario>
     */
    private static function herzieningBobScenarios(): array
    {
        $receipt = static fn(int $daysAgo, int $weeks = 6): array => self::event(
            PetitionEventType::RECEIPT_OF_REVISED_DECISION,
            $daysAgo,
            $weeks * 7,
            reasoning: RevisedDecisionReason::COURT_RULING->value,
        );

        $scenarios = [
            'Net ontvangen' => [
                'status_group' => null,
                'events' => [
                    $receipt(2),
                ],
            ],
            'Lopend, ruim binnen de beslistermijn' => [
                'status_group' => null,
                'events' => [
                    $receipt(20),
                ],
            ],
            'Beslistermijn van 8 weken loopt' => [
                'status_group' => null,
                'events' => [
                    $receipt(30, 8),
                ],
            ],
            'Beslistermijn verstreken, nog geen BNT' => [
                'status_group' => null,
                'events' => [
                    $receipt(80),
                ],
            ],
            'BNT ontvangen, behandeltermijn loopt' => [
                'status_group' => null,
                'events' => [
                    $receipt(80),
                    self::event(PetitionEventType::RECEIPT_APPEAL_NOT_TIMELY, 20),
                ],
            ],
            'BNT zonder dwangsom, termijn verstreken' => [
                'status_group' => null,
                'events' => [
                    $receipt(120),
                    self::event(PetitionEventType::RECEIPT_APPEAL_NOT_TIMELY, 60),
                    self::event(PetitionEventType::APPEAL_DECISION_NOT_TIMELY, 50, 14),
                ],
            ],
            'BNT met dwangsom, dwangsom loopt' => [
                'status_group' => null,
                'events' => [
                    $receipt(120),
                    self::event(PetitionEventType::RECEIPT_APPEAL_NOT_TIMELY, 60),
                    self::event(PetitionEventType::APPEAL_DECISION_NOT_TIMELY, 50, 14, penalties: [['amount' => 25, 'duration' => 60]]),
                ],
            ],
            'Tweede BNT ingevoerd tijdens lopende dwangsom' => [
                'status_group' => null,
                'events' => [
                    $receipt(160),
                    self::event(PetitionEventType::RECEIPT_APPEAL_NOT_TIMELY, 100),
                    self::event(PetitionEventType::APPEAL_DECISION_NOT_TIMELY, 90, 14, penalties: [['amount' => 25, 'duration' => 60]]),
                    self::event(PetitionEventType::RECEIPT_APPEAL_NOT_TIMELY, 30),
                    self::event(PetitionEventType::APPEAL_DECISION_NOT_TIMELY, 20, 14, penalties: [['amount' => 50, 'duration' => 30]]),
                ],
            ],
            'Afgerond met herziene beslissing op bezwaar' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    $receipt(100),
                    self::event(PetitionEventType::FINAL_RESULT, 8, resultType: ResultType::REVISED_OBJECTION_DECISION),
                ],
            ],
            'Ingetrokken' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    $receipt(60),
                    self::event(PetitionEventType::FINAL_RESULT, 8, resultType: ResultType::WITHDRAWN),
                ],
            ],
            'Doorgezonden' => [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    $receipt(60),
                    self::event(PetitionEventType::FINAL_RESULT, 8, resultType: ResultType::FORWARDED),
                ],
            ],
            'Hoorzitting gehouden' => [
                'status_group' => null,
                'events' => [
                    $receipt(30),
                    self::event(PetitionEventType::HEARING_DATE, 15, hearingForm: HearingForm::TELEPHONE),
                ],
            ],
            'Lopende aanhouding' => [
                'status_group' => null,
                'events' => [
                    $receipt(30),
                    self::event(
                        PetitionEventType::UNSPECIFIED_ADJOURNMENT,
                        10,
                        reasoning: 'Wachten op uitspraak in een gerelateerde zaak.',
                    ),
                ],
            ],
            'IGS ontvangen na beslistermijn' => [
                'status_group' => null,
                'events' => [
                    $receipt(90),
                    self::event(PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED, 10, 14, penalties: self::noticeOfDefaultPenalties(3)),
                ],
            ],
        ];

        return self::toScenarios($scenarios, 'team-c', 'Herziening BOB', PetitionVariant::HERZIENING_BOB, 'Herziening BOB');
    }

    /**
     * The initial events of an objection: the primary decision and the receipt of the objection.
     *
     * @return list<EventData>
     */
    private static function objection(int $receivedDaysAgo): array
    {
        return [
            self::event(PetitionEventType::PRIMARY_DECISION, $receivedDaysAgo + 10, 42),
            self::event(PetitionEventType::RECEIPT_OF_OBJECTION, $receivedDaysAgo, 42),
        ];
    }

    /**
     * @return list<array{amount: int, duration: int}>
     */
    private static function noticeOfDefaultPenalties(int $count): array
    {
        return array_slice([
            ['amount' => 23, 'duration' => 14],
            ['amount' => 35, 'duration' => 14],
            ['amount' => 45, 'duration' => 14],
        ], 0, $count);
    }

    /**
     * @return list<array{amount: int, duration: int}>
     */
    private static function appealNotTimelyPenalties(): array
    {
        return [['amount' => 100, 'duration' => 150]];
    }

    /**
     * Every open scenario also exists in a variant that is closed with a decision afterwards, so each state
     * (for example a penalty that has been forfeited) is seen both before and after the final result.
     *
     * @param array<string, array{status_group: StatusGroup|null, events: list<EventData>}> $scenarios
     *
     * @return array<string, array{status_group: StatusGroup|null, events: list<EventData>}>
     */
    private static function withClosedVariants(array $scenarios, PetitionVariant $variant): array
    {
        $result = $scenarios;

        foreach ($scenarios as $name => $scenario) {
            $events = $scenario['events'];

            if (self::hasFinalResult($events)) {
                continue;
            }

            $latest = min(array_map(static fn (array $event): int => $event['days_ago'], $events));
            $result[$name . ', daarna afgerond met besluit'] = [
                'status_group' => StatusGroup::CLOSED,
                'events' => [
                    ...$events,
                    self::event(
                        PetitionEventType::FINAL_RESULT,
                        max(0, $latest - 2),
                        resultType: ResultType::getForPetitionType($variant)[0],
                    ),
                ],
            ];
        }

        return $result;
    }

    /**
     * @param array<string, array{status_group: StatusGroup|null, events: list<EventData>}> $scenarios
     *
     * @return list<Scenario>
     */
    private static function toScenarios(array $scenarios, string $team, string $type, PetitionVariant $variant, string $label): array
    {
        $result = [];

        foreach (self::withClosedVariants($scenarios, $variant) as $name => $scenario) {
            $result[] = [
                'team' => $team,
                'type' => $type,
                'variant' => $variant,
                'name' => sprintf('TEv2 %s (%s) - %s', $label, $type, $name),
                'description' => $name,
                'status_group' => $scenario['status_group'],
                'events' => $scenario['events'],
            ];
        }

        return $result;
    }

    /**
     * @param list<EventData> $events
     */
    private static function hasFinalResult(array $events): bool
    {
        foreach ($events as $event) {
            if ($event['type'] === PetitionEventType::FINAL_RESULT) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{amount: int, duration: int}> $penalties
     *
     * @return EventData
     */
    private static function event(
        PetitionEventType $type,
        int $daysAgo,
        ?int $duration = null,
        array $penalties = [],
        ?SuspensionType $suspensionType = null,
        ?ResultType $resultType = null,
        ?HearingForm $hearingForm = null,
        ?string $reasoning = null,
        ?int $withdrawalDuration = null,
    ): array {
        $event = ['type' => $type, 'days_ago' => $daysAgo];

        foreach (['duration' => $duration, 'withdrawal_duration' => $withdrawalDuration, 'reasoning' => $reasoning] as $key => $value) {
            if ($value !== null) {
                $event[$key] = $value;
            }
        }

        if ($penalties !== []) {
            $event['penalties'] = $penalties;
        }

        if ($suspensionType instanceof SuspensionType) {
            $event['suspension_type'] = $suspensionType;
        }

        if ($resultType instanceof ResultType) {
            $event['result_type'] = $resultType;
        }

        if ($hearingForm instanceof HearingForm) {
            $event['hearing_form'] = $hearingForm;
        }

        return $event;
    }

    /**
     * @param Scenario $scenario
     */
    private function createPetition(array $scenario, User $user): void
    {
        $department = Department::query()->where('slug', $scenario['team'])->firstOrFail();
        $petitionType = PetitionType::query()
            ->where('department_id', $department->id)
            ->where('type', $scenario['variant']->value)
            ->where('name', $scenario['type'])
            ->firstOrFail();

        $today = CarbonImmutable::now(Config::string('app.display_timezone'))->startOfDay();
        $eventDates = array_map(
            static fn (array $event): string => $today->subDays($event['days_ago'])->toDateString(),
            $scenario['events'],
        );

        $petition = $this->petitionCreateAction->execute($department, $user, $petitionType, [
            'petition_category_id' => PetitionCategory::query()->where('department_id', $department->id)->first()?->id,
            'team_id' => $this->scenarioTeam($department)->id,
            'name' => $scenario['title'] ?? $scenario['name'],
            'description' => $scenario['description'],
            'date_of_entry' => $this->dateOfEvent($scenario, $eventDates, self::RECEIPT_EVENT_TYPES),
            'date_appealed_decision' => $this->dateOfEvent($scenario, $eventDates, [PetitionEventType::PRIMARY_DECISION]),
            ...$this->decisionPeriodAttributes($scenario),
        ]);

        $this->addFollowUpEvents($petition, $scenario, $eventDates, $user);

        if (($scenario['status_group'] ?? null) instanceof StatusGroup) {
            $this->updatePetitionStatus($petition, $this->statusFor($petitionType, $scenario['status_group']));
        }
    }

    /**
     * The decision period of a revised decision is entered in weeks when the petition is created.
     *
     * @param Scenario $scenario
     *
     * @return array<string, int|string>
     */
    private function decisionPeriodAttributes(array $scenario): array
    {
        foreach ($scenario['events'] as $event) {
            if ($event['type'] === PetitionEventType::RECEIPT_OF_REVISED_DECISION) {
                return [
                    'decision_period_weeks' => intdiv($event['duration'] ?? 0, 7),
                    'revised_decision_reason' => $event['reasoning'] ?? RevisedDecisionReason::COURT_RULING->value,
                ];
            }
        }

        return [];
    }

    /**
     * @param Scenario $scenario
     * @param list<string> $eventDates
     * @param list<PetitionEventType> $types
     */
    private function dateOfEvent(array $scenario, array $eventDates, array $types): ?string
    {
        foreach ($scenario['events'] as $index => $event) {
            if (in_array($event['type'], $types, true)) {
                return $eventDates[$index];
            }
        }

        return null;
    }

    /**
     * Creating a petition registers the initial events of its type, just like in the application. Every other
     * event of the scenario is a follow-up and is added as a separate action. Each action stores the complete
     * list of events of the petition.
     *
     * @param Scenario $scenario
     * @param list<string> $eventDates
     */
    private function addFollowUpEvents(Petition $petition, array $scenario, array $eventDates, User $user): void
    {
        $petitionEvents = $petition->petitionEvents
            ->map(static fn (PetitionEvent $event): array => PetitionEventDataFactory::fromModel($event)->toArray())
            ->all();
        $initialTypes = $petition->petitionEvents->map(static fn (PetitionEvent $event): PetitionEventType => $event->type);

        foreach ($scenario['events'] as $index => $event) {
            if ($initialTypes->contains($event['type'])) {
                continue;
            }

            $petitionEvents[] = [
                'type' => $event['type']->value,
                'date' => $eventDates[$index],
                'duration' => $event['duration'] ?? null,
                'penalties' => $event['penalties'] ?? [],
                'suspension_type' => ($event['suspension_type'] ?? null)?->value,
                'result_type' => ($event['result_type'] ?? null)?->value,
                'hearing_form' => ($event['hearing_form'] ?? null)?->value,
                'reasoning' => $event['reasoning'] ?? null,
                'withdrawal_duration' => $event['withdrawal_duration'] ?? null,
                'created_at' => CarbonImmutable::now(),
            ];

            $this->petitionEventsPersistenceAction->execute($petition, $petitionEvents, $user);
        }
    }

    private function scenarioTeam(Department $department): Team
    {
        return Team::query()->firstOrCreate(
            ['department_id' => $department->id, 'name' => self::TEAM_NAME],
            ['active' => true],
        );
    }

    /**
     * Not every petition type has a status in every group, so fall back to the first or last status of the type.
     */
    private function statusFor(PetitionType $petitionType, StatusGroup $group): PetitionStatus
    {
        $statuses = PetitionStatus::query()->where('petition_type_id', $petitionType->id);
        $inGroup = (clone $statuses)->where('status_group', $group->value)->orderBy('order')->first();

        if ($inGroup instanceof PetitionStatus) {
            return $inGroup;
        }

        return $statuses->orderBy('order', $group === StatusGroup::CLOSED ? 'desc' : 'asc')->firstOrFail();
    }

    private function updatePetitionStatus(Petition $petition, PetitionStatus $status): void
    {
        $petition->update(['petition_status_id' => $status->id]);

        PetitionStatusHistory::query()->create([
            'petition_id' => $petition->id,
            'petition_status_id' => $status->id,
            'date' => CarbonImmutable::now(Config::string('app.display_timezone'))->toDateString(),
        ]);
    }
}
