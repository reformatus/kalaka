<?php

declare(strict_types=1);

namespace Kalaka\Mail;

use Kalaka\Foundation\Api\Audit\Subject;
use Kalaka\Foundation\Api\Repository\EntityRepository;
use Kalaka\Foundation\Api\Time\Instant;
use Kalaka\Foundation\Api\UseCase\Context;
use Kalaka\Mail\Api\MailKind;
use Kalaka\Mail\Api\PaymentReminder;

/**
 * The only writer of `kalaka_deliveries`. A delivery maps to no registration lock, so writing one never
 * marks a registration touched.
 *
 * @extends EntityRepository<int, Delivery>
 */
final class DeliveryRepository extends EntityRepository
{
    /**
     * Inserts a new delivery unless its once-only key is taken (`INSERT IGNORE`).
     *
     * @return ?Delivery the stored delivery, or null when the key was already queued
     */
    public function queue(Delivery $delivery, Context $context): ?Delivery
    {
        return $this->insertUnlessDuplicate($delivery, $context);
    }

    /**
     * Every pending delivery, read `FOR UPDATE`, in id order.
     *
     * @return list<Delivery>
     */
    public function pendingForUpdate(Context $context): array
    {
        return $this->findWhere('status = %s ORDER BY id', [DeliveryStatus::Pending->value], $context);
    }

    /**
     * The pending deliveries of one event, read `FOR UPDATE`, in id order.
     *
     * @return list<Delivery>
     */
    public function pendingOfEventForUpdate(int $eventId, Context $context): array
    {
        return $this->findWhere(
            'event_id = %d AND status = %s ORDER BY id',
            [$eventId, DeliveryStatus::Pending->value],
            $context
        );
    }

    /**
     * The cause keys of one event's reminder deliveries, by registration code: the reminder step's read of
     * what is already queued, so its latest passed row is left out (D7). One further reader of this table
     * beside the sender, the counts and the staff listing (mail.md, "Five kinds of mail").
     *
     * @return array<string, list<string>> code → cause keys
     */
    public function reminderCauses(int $eventId): array
    {
        $causes = [];
        foreach (
            $this->findWhere(
                'event_id = %d AND mail = %s AND kind = %s',
                [$eventId, PaymentReminder::KEY, MailKind::Reminder->value]
            ) as $delivery
        ) {
            $causes[$delivery->registration->code][] = $delivery->causeKey;
        }

        return $causes;
    }

    protected function table(): string
    {
        return 'kalaka_deliveries';
    }

    protected function keyColumns(): array
    {
        return ['id'];
    }

    protected function autoIncrement(): bool
    {
        return true;
    }

    protected function keyToColumns(mixed $key): array
    {
        return ['id' => (int) $key];
    }

    protected function toRow(object $entity): array
    {
        return [
            'id' => $entity->id,
            'event_id' => $entity->registration->eventId,
            'mail' => $entity->mail,
            'code' => $entity->registration->code,
            'cause_type' => $entity->causeType,
            'cause_key' => $entity->causeKey,
            'version' => $entity->version,
            'kind' => $entity->kind->value,
            'status' => $entity->status->value,
            'attempts' => $entity->attempts,
            'queued_at' => Instant::toStorage($entity->queuedAt),
            'claimed_at' => $entity->claimedAt === null ? null : Instant::toStorage($entity->claimedAt),
            'sent_at' => $entity->sentAt === null ? null : Instant::toStorage($entity->sentAt),
            'mail_version' => $entity->mailVersion,
            'error' => $entity->error,
        ];
    }

    protected function fromRow(array $row): object
    {
        return Delivery::fromRow($row);
    }

    protected function subject(object $record): Subject
    {
        return self::subjectOf($record);
    }

    public static function subjectOf(Delivery $delivery): Subject
    {
        return new Subject('delivery', $delivery->registration->eventId, (string) $delivery->id);
    }
}
