<?php

declare(strict_types=1);

use App\Enums\PetitionEventType;
use App\Enums\PetitionVariant;
use App\Enums\ResultType;

return [
    /*
     * Per gebeurtenistype de teams die het mogen invoeren.
     * Een type dat hier niet in staat, is voor elk team beschikbaar.
     */
    'department_availability' => [
        PetitionEventType::MEETING_SCHEDULED->value => ['team-a', 'team-b', 'team-c'],
        PetitionEventType::COMMITTEE_HEARING_DETERMINED->value => ['wjz-bb'],
        PetitionEventType::REFERRED_TO_DEPARTMENT->value => ['team-d-woo'],
        PetitionEventType::ANSWER_RECEIVED->value => ['team-d-woo'],
    ],

    'defaults' => [
        PetitionVariant::BEZWAAR->value => [
            PetitionEventType::PRIMARY_DECISION->value => [
                'duration' => 42,
            ],
            PetitionEventType::RECEIPT_OF_OBJECTION->value => [
                'duration' => 42,
            ],
            PetitionEventType::ADJOURNMENT->value => [
                'duration' => 42,
            ],
            PetitionEventType::COMMITTEE_HEARING_DETERMINED->value => [
                'duration' => 42,
            ],
            PetitionEventType::MEETING_SCHEDULED->value => [
                'duration' => 42,
            ],
            PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED->value => [
                'duration' => 14,
                'penalties' => [
                    ['duration' => 14, 'amount' => 23],
                    ['duration' => 14, 'amount' => 35],
                    ['duration' => 14, 'amount' => 45],
                ],
            ],
            PetitionEventType::APPEAL_DECISION_NOT_TIMELY->value => [
                'duration' => 14,
                'penalties' => [
                    ['duration' => 150, 'amount' => 100],
                ],
            ],
            PetitionEventType::FINAL_RESULT->value => [
                'result_type' => ResultType::FINAL_DECISION,
            ],
        ],
        PetitionVariant::KLACHT->value => [
            PetitionEventType::RECEIPT_OF_COMPLAINT->value => [
                'duration' => 42,
            ],
            PetitionEventType::ADJOURNMENT->value => [
                'duration' => 28,
            ],
            PetitionEventType::MEETING_SCHEDULED->value => [
                'duration' => 42,
            ],
            PetitionEventType::FINAL_RESULT->value => [
                'result_type' => ResultType::FINAL_DECISION,
            ],
        ],
        PetitionVariant::VERZET->value => [
            PetitionEventType::FINAL_RESULT->value => [
                'result_type' => ResultType::FINAL_DECISION,
            ],
        ],
        PetitionVariant::CIVIELE_PROCEDURE->value => [
            PetitionEventType::FINAL_RESULT->value => [
                'result_type' => ResultType::FINAL_DECISION,
            ],
        ],
        PetitionVariant::HERZIENING_BOB->value => [
            // No default penalties: the amounts of a BNT are entered by hand.
            PetitionEventType::APPEAL_DECISION_NOT_TIMELY->value => [
                'duration' => 14,
            ],
            PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED->value => [
                'duration' => 14,
            ],
            PetitionEventType::FINAL_RESULT->value => [
                'result_type' => ResultType::REVISED_OBJECTION_DECISION,
            ],
        ],
        PetitionVariant::WOO_VERZOEK->value => [
            PetitionEventType::PETITION_RECEIVED->value => [
                'duration' => 28,
            ],
            PetitionEventType::ADJOURNMENT->value => [
                'duration' => 14,
            ],
            PetitionEventType::MEETING_SCHEDULED->value => [],
            PetitionEventType::FINAL_RESULT->value => [
                'result_type' => ResultType::FINAL_DECISION,
            ],
            PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED->value => [
                'duration' => 14,
            ],
            PetitionEventType::APPEAL_DECISION_NOT_TIMELY->value => [
                'duration' => 14,
                'penalties' => [
                    ['duration' => 150, 'amount' => 100],
                ],
            ],
        ],
    ],
    'team-c' => [
        PetitionVariant::BEZWAAR->value => [
            PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED->value => [
                'duration' => 14,
            ],
        ],
        PetitionVariant::KLACHT->value => [
            PetitionEventType::NOTICE_OF_DEFAULT_RECEIVED->value => [
                'duration' => 14,
            ],
        ],
    ],
];
