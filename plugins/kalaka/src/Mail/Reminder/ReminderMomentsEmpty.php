<?php

declare(strict_types=1);

namespace Kalaka\Mail\Reminder;

use Kalaka\Foundation\Api\Error\RuleViolation;

/** The reminder's list has no row (D11): at least one moment stands. */
final class ReminderMomentsEmpty extends RuleViolation
{
    public function __construct()
    {
        parent::__construct('Legalább egy időpontot meg kell adni.');
    }

    public function errorCode(): string
    {
        return 'kalaka_reminder_moments_empty';
    }
}
