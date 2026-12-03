<?php

declare(strict_types=1);

namespace App\Enums;

use function __;

enum NotificationRuleRecipient: string
{
    case PRIMARY_ASSIGNEE = 'primary_assignee';
    case SECONDARY_ASSIGNEE = 'secondary_assignee';

    public function label(): string
    {
        return __('notification_rule.recipients.' . $this->value);
    }

    public function greeting(): string
    {
        return __('notification_rule.mail.greetings.' . $this->value);
    }
}
