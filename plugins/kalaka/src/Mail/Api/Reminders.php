<?php

declare(strict_types=1);

namespace Kalaka\Mail\Api;

use Kalaka\Events\Api\Event;
use Kalaka\Mail\Reminder\ReminderMoment;
use Kalaka\Mail\Reminder\ReminderPending;
use Kalaka\Mail\Reminder\ReminderRepository;

/**
 * Reads of the payment reminder (issue #306): an event's moments and how many mails the next periodic run
 * would queue. The screen's and the preview route's one entry, so neither depends on the reminder's
 * internals. Saving the moments is `kalaka/set-reminder-moments`
 * (`Reminder\SetReminderMoments`); the count is the step's own pending read (D7, D13).
 */
final class Reminders
{
    public function __construct(
        private readonly ReminderRepository $reminders = new ReminderRepository(),
        private readonly ReminderPending $pending = new ReminderPending(),
    ) {
    }

    /**
     * An event's saved moments (the default one row when none was saved), in sending order.
     *
     * @return list<array{days_before: int, time: string}>
     */
    public function momentsOf(int $eventId): array
    {
        return array_map(
            static fn (ReminderMoment $moment): array => $moment->toArray(),
            $this->reminders->momentsOf($eventId)->moments
        );
    }

    /**
     * How many reminder mails the next periodic run would queue (D13): with the given moments when the
     * dialog asks before saving them, else with the stored ones.
     *
     * @param mixed $moments null for the stored moments, else a moments input
     * @throws \Kalaka\Mail\Reminder\ReminderMomentsEmpty|\Kalaka\Mail\Reminder\ReminderDaysInvalid
     *         |\Kalaka\Mail\Reminder\ReminderTimeMissing|\Kalaka\Mail\Reminder\ReminderMomentDuplicate
     */
    public function pendingCount(Event $event, mixed $moments, \DateTimeImmutable $now): int
    {
        $rows = $moments === null
            ? $this->reminders->momentsOf($event->id)->moments
            : ReminderMoment::list($moments);

        return $this->pending->count($event, $rows, $now);
    }
}
