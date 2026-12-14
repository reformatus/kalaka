<?php

declare(strict_types=1);

namespace Kalaka\Registrations;

use Kalaka\Foundation\Api\Query\Query;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\RegistrationStatus;
use Kalaka\Registrations\Api\RegistrationTables;
use Kalaka\Registrations\Api\Requests;

/** The registrations of an event with their sorszám, which is computed here and never stored. */
final class RegistrationList extends Query
{
    /**
     * The newest registration an account owns that still has a status page to land on
     * (`registered` or `waitlisted`), by creation time; null when it owns none. A plain read.
     */
    public function newestOwned(int $userId): ?RegistrationKey
    {
        if ($userId < 1) {
            return null;
        }

        return $this->scope(function () use ($userId): ?RegistrationKey {
            $rows = $this->select(
                'registration',
                'SELECT event_id, code FROM %i WHERE owner_user_id = %d AND status IN (%s, %s) '
                . 'ORDER BY created_at DESC, code ASC LIMIT 1',
                [
                    $this->table(RegistrationTables::REGISTRATIONS),
                    $userId,
                    RegistrationStatus::Registered->value,
                    RegistrationStatus::Waitlisted->value,
                ]
            );
            if ($rows === []) {
                return null;
            }

            return new RegistrationKey((int) $rows[0]['event_id'], (string) $rows[0]['code']);
        });
    }

    /**
     * Ordered by the ordering time (`registered_at` for `registered`, `created_at` for every other status),
     * then `code`. The sorszám counts from 1 within `registered` and within `waitlisted` in that order;
     * `withdrawn` and `removed` have none.
     *
     * @return list<array{
     *     code: string, status: RegistrationStatus, created_at: string, registered_at: ?string, serial: ?int
     * }>
     */
    public function forEvent(int $eventId): array
    {
        return $this->scope(function () use ($eventId): array {
            $rows = $this->select(
                'registration',
                'SELECT code, status, created_at, registered_at FROM %i WHERE event_id = %d ORDER BY '
                . RegistrationTables::serialOrder(),
                [$this->table(RegistrationTables::REGISTRATIONS), $eventId]
            );

            $counted = [];
            $list = [];
            foreach ($rows as $row) {
                $status = RegistrationStatus::from((string) $row['status']);
                $serial = null;
                if ($status === RegistrationStatus::Registered || $status === RegistrationStatus::Waitlisted) {
                    $serial = $counted[$status->value] = ($counted[$status->value] ?? 0) + 1;
                }
                $list[] = [
                    'code' => (string) $row['code'],
                    'status' => $status,
                    'created_at' => (string) $row['created_at'],
                    'registered_at' => $row['registered_at'],
                    'serial' => $serial,
                ];
            }

            return $list;
        });
    }

    /**
     * The event's `registered` registrations that do not await an answer, with their registration time: the
     * candidates a payment-due window judges. One statement; the awaiting rule is the one `Requests::awaits()`
     * evaluates in PHP, compiled to SQL.
     *
     * @return list<array{code: string, registered_at: string}>
     */
    public function registeredForDue(int $eventId): array
    {
        return $this->scope(function () use ($eventId): array {
            [$awaiting, $args] = (new Requests())->awaitingCondition(
                $eventId,
                $this->table(RegistrationTables::FIELD_VALUES)
            );
            $rows = $this->select(
                'registration',
                'SELECT r.code, r.registered_at FROM %i r WHERE r.event_id = %d AND r.status = %s'
                . ' AND r.registered_at IS NOT NULL AND COALESCE(' . $awaiting . ', 0) = 0 ORDER BY r.code',
                [
                    $this->table(RegistrationTables::REGISTRATIONS),
                    $eventId,
                    RegistrationStatus::Registered->value,
                    ...$args,
                ]
            );

            return array_map(
                static fn (array $row): array => [
                    'code' => (string) $row['code'],
                    'registered_at' => (string) $row['registered_at'],
                ],
                $rows
            );
        });
    }

    /**
     * The statuses of some of an event's registrations, in one statement: a code that is no registration of
     * the event is absent from the result.
     *
     * @param list<string> $codes
     * @return array<string, RegistrationStatus> code → status
     */
    public function statusesOf(int $eventId, array $codes): array
    {
        if ($codes === []) {
            return [];
        }

        return $this->scope(function () use ($eventId, $codes): array {
            $rows = $this->select(
                'registration',
                'SELECT code, status FROM %i WHERE event_id = %d AND code IN ('
                . implode(', ', array_fill(0, count($codes), '%s')) . ')',
                [$this->table(RegistrationTables::REGISTRATIONS), $eventId, ...$codes]
            );

            $statuses = [];
            foreach ($rows as $row) {
                $statuses[(string) $row['code']] = RegistrationStatus::from((string) $row['status']);
            }

            return $statuses;
        });
    }
}
