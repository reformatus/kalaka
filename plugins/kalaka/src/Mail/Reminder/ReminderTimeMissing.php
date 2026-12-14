<?php

declare(strict_types=1);

namespace Kalaka\Mail\Reminder;

use Kalaka\Foundation\Api\Error\RuleViolation;

/** A moment has no usable time of day (D11): every row names the hour it goes out from. */
final class ReminderTimeMissing extends RuleViolation
{
    public function __construct()
    {
        parent::__construct('Minden sorban add meg, hány órától menjen ki a levél.');
    }

    public function errorCode(): string
    {
        return 'kalaka_reminder_time_missing';
    }
}
