<?php

declare(strict_types=1);

namespace Kalaka\Mail\Reminder;

use Kalaka\Foundation\Api\Error\RuleViolation;

/** Two rows of the reminder's list are the same (days, time) pair (D11). */
final class ReminderMomentDuplicate extends RuleViolation
{
    public function __construct()
    {
        parent::__construct('Ez az időpont már szerepel a listában.');
    }

    public function errorCode(): string
    {
        return 'kalaka_reminder_moment_duplicate';
    }
}
