<?php

declare(strict_types=1);

namespace Kalaka\Mail\Reminder;

use Kalaka\Events\Api\Events;
use Kalaka\Foundation\Api\Error\NotFound;
use Kalaka\Foundation\Api\UseCase\AdminUseCase;
use Kalaka\Foundation\Api\UseCase\Context;
use Kalaka\Mail\Api\MailAccess;
use Kalaka\Mail\Api\PaymentReminder;

/**
 * Saves one event's payment-reminder moments (D2, D10): the dialog's rows, judged by `ReminderMoment::list()`
 * (D11's refusals) and stored in sending order in `kalaka_reminders`. An event use case carried by
 * `MailAccess::EDIT_ACTION_MAILS` (D6), or full access, WP-CLI and the system. Saving changes no
 * delivery: the next periodic run queues what the new rows make due (D12), and the screen warns first
 * when that is anything (D13).
 */
final class SetReminderMoments implements AdminUseCase
{
    public function __construct(
        private readonly ReminderRepository $reminders = new ReminderRepository(),
        private readonly Events $events = new Events(),
    ) {
    }

    public static function name(): string
    {
        return 'kalaka/set-reminder-moments';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'event_id' => ['type' => 'integer', 'minimum' => 1],
                // Loose on purpose: the day count and the time are judged in `execute()` so their refusal is
                // D11's own text, not the schema's.
                'moments' => ['type' => 'array'],
            ],
            'required' => ['event_id', 'moments'],
            'additionalProperties' => false,
        ];
    }

    public function action(): string
    {
        return MailAccess::EDIT_ACTION_MAILS;
    }

    public function event(array $input): ?int
    {
        return isset($input['event_id']) && is_numeric($input['event_id']) ? (int) $input['event_id'] : null;
    }

    public function targets(array $input): array
    {
        return [];
    }

    /**
     * @return array{event_id: int, mail: string, moments: list<array{days_before: int, time: string}>}
     * @throws NotFound when there is no such event
     * @throws ReminderMomentsEmpty|ReminderDaysInvalid|ReminderTimeMissing|ReminderMomentDuplicate
     */
    public function execute(array $input, Context $context): array
    {
        $eventId = (int) $input['event_id'];
        $this->events->find($eventId) ?? throw new NotFound();
        $moments = ReminderMoment::list($input['moments']);

        $entry = $this->reminders->findForUpdate(
            ['eventId' => $eventId, 'mail' => PaymentReminder::KEY],
            $context
        ) ?? new ReminderEntry($eventId);
        $context->touch(ReminderRepository::subjectOf($eventId));
        $entry->moments = $moments;
        $this->reminders->upsert($entry, $context);

        return [
            'event_id' => $eventId,
            'mail' => PaymentReminder::KEY,
            'moments' => array_map(static fn (ReminderMoment $moment): array => $moment->toArray(), $moments),
        ];
    }
}
