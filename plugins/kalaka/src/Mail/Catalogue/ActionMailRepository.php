<?php

declare(strict_types=1);

namespace Kalaka\Mail\Catalogue;

use Kalaka\Foundation\Api\Audit\Subject;
use Kalaka\Foundation\Api\Entry\Boundary;
use Kalaka\Foundation\Api\Repository\EntityRepository;
use Kalaka\Mail\Api\ActionMail;
use Kalaka\Mail\Api\PaymentReminder;

/**
 * The only writer of `kalaka_action_mails`.
 *
 * @extends EntityRepository<array{eventId: int, mail: string}, ActionMailEntry>
 */
final class ActionMailRepository extends EntityRepository
{
    /**
     * One event's stored settings, by point key, in one statement. A row whose key is no action of the
     * catalogue is skipped and logged, never an error — except the reminder's key, which is a point that
     * is no `ActionMail` case and is admitted (D1). An extension's action mails come with their own act
     * point (deferred).
     *
     * @return array<string, ActionMailEntry>
     */
    public function ofEvent(int $eventId): array
    {
        $entries = [];
        foreach ($this->findWhere('event_id = %d', [$eventId]) as $entry) {
            if ($entry->action === null && $entry->mail !== PaymentReminder::KEY) {
                Boundary::report(
                    'action mails of event ' . $eventId,
                    new \UnexpectedValueException('A stored action mail with an unknown key: ' . $entry->mail)
                );
                continue;
            }
            $entries[$entry->mail] = $entry;
        }

        return $entries;
    }

    public static function subjectOf(int $eventId, ActionMail|string $action): Subject
    {
        return new Subject('action_mail', $eventId, $action instanceof ActionMail ? $action->value : $action);
    }

    protected function table(): string
    {
        return 'kalaka_action_mails';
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
        return [
            'event_id' => $entity->eventId,
            'mail' => $entity->mail,
            'version' => $entity->version,
            'enabled' => $entity->enabled ? 1 : 0,
            'body_id' => $entity->bodyId,
        ];
    }

    protected function fromRow(array $row): object
    {
        return new ActionMailEntry(
            (int) $row['event_id'],
            ActionMail::tryFrom((string) $row['mail']),
            (int) $row['enabled'] === 1,
            $row['body_id'] === null ? null : (int) $row['body_id'],
            (int) $row['version'],
            (string) $row['mail'],
        );
    }

    protected function subject(object $record): Subject
    {
        return new Subject('action_mail', $record->eventId, $record->mail);
    }
}
