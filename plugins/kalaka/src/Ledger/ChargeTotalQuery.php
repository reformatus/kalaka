<?php

declare(strict_types=1);

namespace Kalaka\Ledger;

use Kalaka\Foundation\Api\Audit\Subject;
use Kalaka\Foundation\Api\Money\Currency;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Foundation\Api\Query\Query;
use Kalaka\Ledger\Api\ChargeTotal;
use Kalaka\Ledger\Api\LineKind;
use Kalaka\Registrations\Api\RegistrationKey;

/** Sums the `charge` lines of one registration per source and payer, and an event's per component; nothing is stored. */
final class ChargeTotalQuery extends Query
{
    /**
     * One statement over the registration's `charge` lines.
     *
     * @return list<ChargeTotal> ordered by source, then payer
     */
    public function of(RegistrationKey $registration): array
    {
        return $this->scope(function () use ($registration): array {
            $rows = $this->select(
                'ledger_line',
                'SELECT source_type, source_event_id, source_key, payer, currency, SUM(amount) AS total,'
                . ' COUNT(*) AS line_count FROM %i WHERE event_id = %d AND code = %s AND kind = %s'
                . ' GROUP BY source_type, source_event_id, source_key, payer, currency'
                . ' ORDER BY source_type, source_event_id, source_key, payer, currency',
                [
                    $this->table('kalaka_ledger_lines'),
                    $registration->eventId,
                    $registration->code,
                    LineKind::Charge->value,
                ]
            );

            $totals = [];
            foreach ($rows as $row) {
                $totals[] = new ChargeTotal(
                    new Subject(
                        (string) $row['source_type'],
                        $row['source_event_id'] === null ? null : (int) $row['source_event_id'],
                        (string) $row['source_key'],
                    ),
                    (string) $row['payer'],
                    Money::of((string) $row['total'], Currency::from((string) $row['currency'])),
                    (int) $row['line_count'],
                );
            }

            return $totals;
        });
    }

    /**
     * The components with a non-zero amount in the event's `charge` lines of one source type, summed per
     * registration, payer and source: an event-wide sum would cancel a share between its payers. Each is a
     * source key's component part, the part before the item of a per-item line (`<component>` or
     * `<component>:<item>`), returned once.
     *
     * @return list<string> ordered by component ID
     */
    public function componentsOf(int $eventId, string $sourceType): array
    {
        return $this->scope(function () use ($eventId, $sourceType): array {
            $rows = $this->select(
                'charge_source',
                'SELECT source_key FROM %i WHERE event_id = %d AND kind = %s AND source_type = %s'
                . ' GROUP BY code, payer, source_type, source_event_id, source_key, currency'
                . ' HAVING SUM(amount) <> 0 ORDER BY source_key',
                [
                    $this->table('kalaka_ledger_lines'),
                    $eventId,
                    LineKind::Charge->value,
                    $sourceType,
                ]
            );

            $components = [];
            foreach ($rows as $row) {
                $components[explode(':', (string) $row['source_key'], 2)[0]] = true;
            }
            $ids = array_map('strval', array_keys($components));
            sort($ids, SORT_STRING);

            return $ids;
        });
    }
}
