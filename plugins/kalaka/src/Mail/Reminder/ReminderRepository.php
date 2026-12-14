<?php

declare(strict_types=1);

namespace Kalaka\Mail\Reminder;

use Kalaka\Foundation\Api\Audit\Subject;
use Kalaka\Foundation\Api\Repository\EntityRepository;
use Kalaka\Mail\Api\PaymentReminder;

/**
 * The only writer of `kalaka_reminders` (D2): one event's reminder moments, a JSON list of
 * `{days_before, time}` rows. A missing row reads as the default one row (AC1).
 *
 * @extends EntityRepository<array{eventId: int, mail: string}, ReminderEntry>
 */
final class ReminderRepository extends EntityRepository
{
    /** The event's moments: the stored list, or the default one row when none was ever saved. */
    public function momentsOf(int $eventId): ReminderEntry
    {
        return $this->find(['eventId' => $eventId, 'mail' => PaymentReminder::KEY])
            ?? new ReminderEntry($eventId);
    }

    public static function subjectOf(int $eventId): Subject
    {
        return new Subject('payment_reminder', $eventId, PaymentReminder::KEY);
    }

    protected function table(): string
    {
        return 'kalaka_reminders';
    }

    protected function keyColumns(): array
    {
        return ['event_id', 'mail'];
    }

    protected function autoIncrement(): bool
    {
        return false;
    }

    protected function keyToColumns(mixed $key): array
    {
        return ['event_id' => $key['eventId'], 'mail' => $key['mail']];
    }

    protected function toRow(object $entity): array
    {
        $moments = array_map(static fn (ReminderMoment $moment): array => $moment->toArray(), $entity->moments);

        return [
            'event_id' => $entity->eventId,
            'mail' => $entity->mail,
            'version' => $entity->version,
            'moments' => wp_json_encode($moments) ?: '[]',
        ];
    }

    protected function fromRow(array $row): object
    {
        $decoded = json_decode((string) ($row['moments'] ?? ''), true);
        $moments = [];
        if (is_array($decoded)) {
            foreach ($decoded as $one) {
                if (is_array($one) && is_int($one['days_before'] ?? null) && is_string($one['time'] ?? null)) {
                    $moments[] = new ReminderMoment($one['days_before'], $one['time']);
                }
            }
        }

        return new ReminderEntry(
            (int) $row['event_id'],
            $moments === [] ? ReminderMoment::defaultList() : $moments,
            (int) $row['version'],
            (string) $row['mail']
        );
    }

    protected function subject(object $record): Subject
    {
        return new Subject('payment_reminder', $record->eventId, $record->mail);
    }
}
