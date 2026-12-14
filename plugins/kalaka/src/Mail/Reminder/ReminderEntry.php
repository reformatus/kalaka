<?php

declare(strict_types=1);

namespace Kalaka\Mail\Reminder;

use Kalaka\Mail\Api\PaymentReminder;

/**
 * One event's payment-reminder moments (D2): the point's own settings in `kalaka_reminders`. Without a
 * stored row the setting is the default one row (3 days at 08:00, AC1); the repository reads it so.
 *
 * @param list<ReminderMoment> $moments in sending order
 */
final class ReminderEntry
{
    /** @param list<ReminderMoment> $moments */
    public function __construct(
        public readonly int $eventId,
        public array $moments = [],
        public int $version = 0,
        public readonly string $mail = PaymentReminder::KEY,
    ) {
        if ($this->moments === []) {
            $this->moments = ReminderMoment::defaultList();
        }
    }
}
