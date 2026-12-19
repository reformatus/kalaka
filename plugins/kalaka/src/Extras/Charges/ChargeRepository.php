<?php

declare(strict_types=1);

namespace Kalaka\Extras\Charges;

use Kalaka\Extras\Api\PayerField;
use Kalaka\Extras\Api\PayerOption;
use Kalaka\Foundation\Api\Audit\Subject;
use Kalaka\Foundation\Api\Money\Currency;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Foundation\Api\Repository\EntityRepository;
use Kalaka\Foundation\Api\UseCase\Context;

/**
 * The only writer of `kalaka_extras_charges`.
 *
 * @extends EntityRepository<array{eventId: int, key: string}, ChargeRecord>
 */
final class ChargeRepository extends EntityRepository
{
    /**
     * The event's charges in order, in one statement; `FOR UPDATE` when a context is given.
     *
     * @return list<ChargeRecord>
     */
    public function forEvent(int $eventId, ?Context $forUpdate = null): array
    {
        $records = $this->findWhere('event_id = %d', [$eventId], $forUpdate);
        usort(
            $records,
            static fn (ChargeRecord $a, ChargeRecord $b): int
                => $a->position <=> $b->position ?: strcmp($a->key, $b->key)
        );

        return $records;
    }

    protected function table(): string
    {
        return 'kalaka_extras_charges';
    }

    protected function keyColumns(): array
    {
        return ['event_id', 'charge_key'];
    }

    protected function autoIncrement(): bool
    {
        return false;
    }

    protected function keyToColumns(mixed $key): array
    {
        return ['event_id' => $key['eventId'], 'charge_key' => $key['key']];
    }

    protected function toRow(object $entity): array
    {
        return [
            'event_id' => $entity->eventId,
            'charge_key' => $entity->key,
            'version' => $entity->version,
            'position' => $entity->position,
            'label' => $entity->label,
            'amount' => $entity->amount->amount(),
            'currency' => $entity->amount->currency()->value,
            'shareable' => $entity->shareable ? 1 : 0,
            'payer' => $entity->payer,
            'payer_field' => $entity->payerField === null ? null : (wp_json_encode([
                'key' => $entity->payerField->key,
                'label' => $entity->payerField->label,
                'options' => array_map(
                    static fn (PayerOption $option): array => [
                        'value' => $option->value,
                        'label' => $option->label,
                        'payer' => $option->payer,
                    ],
                    $entity->payerField->options
                ),
            ]) ?: null),
        ];
    }

    protected function fromRow(array $row): object
    {
        return new ChargeRecord(
            (int) $row['event_id'],
            (string) $row['charge_key'],
            (int) $row['position'],
            (string) $row['label'],
            Money::of((string) $row['amount'], Currency::from((string) $row['currency'])),
            (int) $row['version'],
            (bool) $row['shareable'],
            (string) $row['payer'],
            self::payerField($row['payer_field'] ?? null),
        );
    }

    /** The stored payer question, or none: a row saved before the column reads NULL. */
    private static function payerField(mixed $stored): ?PayerField
    {
        if (!is_string($stored) || $stored === '') {
            return null;
        }
        $decoded = json_decode($stored, true);
        if (!is_array($decoded) || !is_string($decoded['key'] ?? null) || !is_string($decoded['label'] ?? null)) {
            return null;
        }
        $options = [];
        foreach (is_array($decoded['options'] ?? null) ? $decoded['options'] : [] as $option) {
            if (
                is_array($option)
                && is_string($option['value'] ?? null)
                && is_string($option['label'] ?? null)
                && is_string($option['payer'] ?? null)
            ) {
                $options[] = new PayerOption($option['value'], $option['label'], $option['payer']);
            }
        }

        return new PayerField($decoded['key'], $decoded['label'], $options);
    }

    protected function subject(object $record): Subject
    {
        return Subject::event($record->eventId);
    }
}
