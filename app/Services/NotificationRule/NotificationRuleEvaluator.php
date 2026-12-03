<?php

declare(strict_types=1);

namespace App\Services\NotificationRule;

use App\Enums\NotificationRuleRecipient;
use App\Models\NotificationRule;
use App\Models\NotificationRuleDelivery;
use App\Models\Petition;
use App\Models\User;
use App\Notifications\NotificationRuleTriggered;
use App\ValueObjects\CalendarDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Ramsey\Uuid\Uuid;

/**
 * Sends the notifications of a petition's department rules whose trigger date has been reached.
 *
 * A rule only fires for trigger dates from the day it became active up to today, so it never sends notifications
 * for the past. Each notification is recorded before it is sent; when that record already exists the notification
 * went out before, so saving events and the daily job never send the same notification twice.
 */
class NotificationRuleEvaluator
{
    public function __construct(
        private readonly NotificationRuleAnchorResolver $anchorResolver,
        private readonly DatabaseManager $databaseManager,
    ) {
    }

    public function evaluate(Petition $petition): void
    {
        if ($petition->archived_at !== null) {
            return;
        }

        $rules = NotificationRule::query()
            ->forDepartment($petition->department)
            ->active()
            ->get();

        foreach ($rules as $rule) {
            $anchorDates = $this->anchorResolver->anchorDates($rule, $petition);

            foreach ($this->recipientsPerUser($rule, $petition) as ['user' => $user, 'recipients' => $recipients]) {
                foreach ($anchorDates as $anchorDate) {
                    $this->notifyWhenDue($rule, $petition, $recipients, $user, $anchorDate);
                }
            }
        }
    }

    /**
     * Groups the recipients of the rule by the user that holds them, so a user with more than one of those roles
     * gets one notification.
     *
     * @return array<string, array{user: User, recipients: non-empty-list<NotificationRuleRecipient>}>
     */
    private function recipientsPerUser(NotificationRule $rule, Petition $petition): array
    {
        $recipientsPerUser = [];

        foreach ($rule->recipients as $recipient) {
            $user = $this->user($recipient, $petition);
            if (!$user instanceof User) {
                continue;
            }

            $userId = $user->id->toString();
            $recipientsPerUser[$userId]['user'] = $user;
            $recipientsPerUser[$userId]['recipients'][] = $recipient;
        }

        return $recipientsPerUser;
    }

    /**
     * A deactivated user gets nothing, and nothing is recorded, so the notification still goes out to whoever is
     * assigned next.
     */
    private function user(NotificationRuleRecipient $recipient, Petition $petition): ?User
    {
        $user = match ($recipient) {
            NotificationRuleRecipient::PRIMARY_ASSIGNEE => $petition->firstAssignee?->user,
            NotificationRuleRecipient::SECONDARY_ASSIGNEE => $petition->secondAssignee?->user,
        };

        return $user?->active === true ? $user : null;
    }

    /**
     * A user is notified once per trigger date, whichever roles they hold. Every role is recorded, so the
     * notification is not sent again for the other role when the daily job runs or the user takes on another role.
     *
     * @param non-empty-list<NotificationRuleRecipient> $recipients
     */
    private function notifyWhenDue(
        NotificationRule $rule,
        Petition $petition,
        array $recipients,
        User $user,
        CalendarDate $anchorDate,
    ): void {
        $triggerDate = $anchorDate->addDays($rule->offset_days);

        if ($triggerDate->isBefore($rule->active_from) || $triggerDate->greaterThan(CalendarDate::today())) {
            return;
        }

        // The record and the queued notification are committed together, so a notification that fails to queue is
        // tried again next time instead of being marked as sent
        $this->databaseManager->transaction(static function () use (
            $rule,
            $petition,
            $recipients,
            $user,
            $anchorDate,
            $triggerDate,
        ): void {
            $alreadyNotified = false;

            foreach ($recipients as $recipient) {
                $recorded = NotificationRuleDelivery::query()->insertOrIgnore([
                    'id' => Uuid::uuid4()->toString(),
                    'notification_rule_id' => $rule->id->toString(),
                    'petition_id' => $petition->id->toString(),
                    'recipient' => $recipient->value,
                    'anchor_date' => $anchorDate->toDateString(),
                    'trigger_date' => $triggerDate->toDateString(),
                    'created_at' => CarbonImmutable::now(),
                ]);

                $alreadyNotified = $alreadyNotified || $recorded === 0;
            }

            if ($alreadyNotified) {
                return;
            }

            $user->notify(new NotificationRuleTriggered($rule, $petition, $recipients[0], $anchorDate, $triggerDate));
        });
    }
}
