<?php

declare(strict_types=1);

namespace Kalaka\LateFee;

use Kalaka\Foundation\Api\Audit\Subject;
use Kalaka\Foundation\Api\Repository\EntityRepository;

/**
 * The only writer of `kalaka_late_fee_settings`. The key is the event's ID; no row means no late fee. `tiers`
 * is stored as a JSON list, null for every tier.
 *
 * @extends EntityRepository<int, LateFeeSettingsRecord>
 */
final class LateFeeSettingsRepository extends EntityRepository
{
    protected function table(): string
    {
        return 'kalaka_late_fee_settings';
    }

    protected function keyColumns(): array
    {
        return ['event_id'];
    }

    protected function autoIncrement(): bool
    {
        return false;
    }

    protected function keyToColumns(mixed $key): array
    {
        return ['event_id' => $key];
    }

    protected function toRow(object $entity): array
    {
        return [
            'event_id' => $entity->eventId,
            'charge_key' => $entity->chargeKey,
            'tiers' => $entity->tiers === null
                ? null
                : (string) wp_json_encode($entity->tiers, JSON_UNESCAPED_UNICODE),
            'version' => $entity->version,
        ];
    }

    protected function fromRow(array $row): object
    {
        $tiers = null;
        if ($row['tiers'] !== null) {
            $decoded = json_decode((string) $row['tiers'], true);
            if (is_array($decoded) && array_is_list($decoded)) {
                $tiers = array_map('strval', $decoded);
            }
        }

        return new LateFeeSettingsRecord(
            (int) $row['event_id'],
            $row['charge_key'] === null ? null : (string) $row['charge_key'],
            $tiers,
            (int) $row['version'],
        );
    }

    protected function subject(object $record): Subject
    {
        return Subject::event($record->eventId);
    }
}
