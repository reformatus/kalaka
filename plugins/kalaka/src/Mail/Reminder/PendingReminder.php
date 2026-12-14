<?php

declare(strict_types=1);

namespace Kalaka\Mail\Reminder;

use Kalaka\Registrations\Api\RegistrationKey;

/** One reminder send the next periodic run would queue: a registration and the pair going out (D7, D12). */
final readonly class PendingReminder
{
    public function __construct(
        public RegistrationKey $registration,
        public ReminderMoment $moment,
    ) {
    }

    /** @return array{code: string, days_before: int, time: string} the `QueueReminders` input's one send */
    public function toInput(): array
    {
        return [
            'code' => $this->registration->code,
            'days_before' => $this->moment->daysBefore,
            'time' => $this->moment->time,
        ];
    }
}
