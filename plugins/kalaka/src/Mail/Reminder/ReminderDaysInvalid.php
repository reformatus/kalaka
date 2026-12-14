<?php

declare(strict_types=1);

namespace Kalaka\Mail\Reminder;

use Kalaka\Foundation\Api\Error\RuleViolation;

/** A moment's day count is not a whole number from 0 to 365 (D11). */
final class ReminderDaysInvalid extends RuleViolation
{
    public function __construct()
    {
        parent::__construct('A napok száma csak 0 és 365 közötti egész szám lehet.');
    }

    public function errorCode(): string
    {
        return 'kalaka_reminder_days_invalid';
    }
}
