<?php

declare(strict_types=1);

namespace Kalaka\Mail\Reminder;

use Kalaka\Events\Api\Event;
use Kalaka\Events\Api\Events;
use Kalaka\Foundation\Api\Actor\SystemActor;
use Kalaka\Foundation\Api\Entry\Boundary;
use Kalaka\Foundation\Api\Periodic\PeriodicStep;
use Kalaka\Foundation\Api\UseCase\Runner;
use Kalaka\Mail\Api\ActionMailSettings;
use Kalaka\Mail\Api\PaymentReminder;

/**
 * The periodic run's reminder step (D7), beside the sender: for each published event whose payment-reminder
 * point is on, it takes the pending sends (`ReminderPending` — the latest passed row of every unconfirmed
 * `registered` registration whose deadline is ahead, leaving out what is already queued) and runs one
 * `QueueReminders` use case per event with something pending. No sweep time is stored, so a run that
 * failed queues nothing and the next run sends what is still due (AC6); a run with nothing pending runs no
 * use case and writes no audit entry.
 */
final class ReminderStep implements PeriodicStep
{
    public function __construct(
        private readonly ?Runner $runner = null,
        private readonly Events $events = new Events(),
        private readonly ActionMailSettings $settings = new ActionMailSettings(),
        private readonly ReminderRepository $reminders = new ReminderRepository(),
        private readonly ReminderPending $pending = new ReminderPending(),
    ) {
    }

    public function name(): string
    {
        return 'payment_reminders';
    }

    public function run(): void
    {
        $runner = $this->runner ?? Runner::current();
        $now = $runner->clock()->now();
        foreach ($this->events->published() as $event) {
            // A failing part never stops the others (foundation.md, "Deferred work"): the event's failure
            // is logged, and the next run takes it up again.
            Boundary::background(
                'payment reminders for event ' . $event->id,
                function () use ($runner, $event, $now): null {
                    $this->queueOf($runner, $event, $now);

                    return null;
                }
            );
        }
    }

    private function queueOf(Runner $runner, Event $event, \DateTimeImmutable $now): void
    {
        $setting = $this->settings->ofEvent($event->id)->mailByKey(PaymentReminder::KEY);
        if (!$setting->enabled) {
            return;
        }
        $pending = $this->pending->of($event, $this->reminders->momentsOf($event->id)->moments, $now);
        if ($pending === []) {
            return;
        }
        $runner->run(
            new QueueReminders(),
            [
                'event_id' => $event->id,
                'sends' => array_map(
                    static fn (PendingReminder $send): array => $send->toInput(),
                    $pending
                ),
            ],
            new SystemActor()
        );
    }
}
