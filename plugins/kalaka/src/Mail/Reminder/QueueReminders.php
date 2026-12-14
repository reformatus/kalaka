<?php

declare(strict_types=1);

namespace Kalaka\Mail\Reminder;

use Kalaka\Foundation\Api\Audit\Subject;
use Kalaka\Foundation\Api\UseCase\AdminUseCase;
use Kalaka\Foundation\Api\UseCase\Context;
use Kalaka\Mail\Api\MailKind;
use Kalaka\Mail\Api\MailQueue;
use Kalaka\Mail\Api\PaymentReminder;

/**
 * Queues one event's pending payment reminders in one transaction (D7): the periodic step computes the
 * pending sends (`ReminderPending`, outside any run) and this use case inserts their deliveries, kind
 * `reminder`, each caused by the registration with its pair's key (D3), so the unique key stops a repeat
 * and a failed run inserts none (AC6). It judges each send's pair as the dialog does. Run as the system by
 * the step, only when something is pending, so an idle run writes no audit entry.
 */
final class QueueReminders implements AdminUseCase
{
    public function __construct(private readonly MailQueue $queue = new MailQueue())
    {
    }

    public static function name(): string
    {
        return 'kalaka/queue-payment-reminders';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'event_id' => ['type' => 'integer', 'minimum' => 1],
                'sends' => ['type' => 'array', 'minItems' => 1],
            ],
            'required' => ['event_id', 'sends'],
            'additionalProperties' => false,
        ];
    }

    public function action(): ?string
    {
        return null;
    }

    public function event(array $input): ?int
    {
        return null;
    }

    public function targets(array $input): array
    {
        return [];
    }

    /**
     * @return int how many deliveries were inserted
     * @throws ReminderDaysInvalid a send whose day count is no whole 0–365
     * @throws ReminderTimeMissing a send without a usable time
     * @throws \Kalaka\Foundation\Api\Error\InvalidInput a send whose code is no registration code
     */
    public function execute(array $input, Context $context): int
    {
        $eventId = (int) $input['event_id'];
        $inserted = 0;
        foreach ((array) $input['sends'] as $send) {
            $moment = ReminderMoment::one([
                'days_before' => is_array($send) ? ($send['days_before'] ?? null) : null,
                'time' => is_array($send) ? ($send['time'] ?? null) : null,
            ]);
            $code = is_array($send) ? ($send['code'] ?? null) : null;
            if (!is_string($code)) {
                throw new \Kalaka\Foundation\Api\Error\InvalidInput();
            }
            $registration = ReminderPending::keyOf($eventId, $code);
            $cause = new Subject(PaymentReminder::CAUSE, $eventId, $moment->causeKey());
            if ($this->queue->add($context, $registration, PaymentReminder::KEY, MailKind::Reminder, $cause)) {
                ++$inserted;
            }
        }

        return $inserted;
    }
}
