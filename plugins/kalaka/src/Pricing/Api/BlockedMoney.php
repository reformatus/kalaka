<?php

declare(strict_types=1);

namespace Kalaka\Pricing\Api;

use Kalaka\Ledger\Api\Ledger;
use Kalaka\Pricing\CoreFeeComponents;

/**
 * Whether an event's money is blocked: its ledger holds a non-zero `charge` amount of a fee component that is
 * not registered now (money.md, "Materializer"). It is derived from the ledger and the registered components
 * when asked; nothing is stored. This is the one check: the composition, the draft's price preview, the money
 * settings, the card payment, the WooCommerce pay check and the detail panel read it.
 */
final class BlockedMoney
{
    public function __construct(
        private readonly Ledger $ledger = new Ledger(),
        private readonly CoreFeeComponents $components = new CoreFeeComponents(),
    ) {
    }

    /**
     * The IDs of the components with a non-zero charge amount on the event that are not registered now,
     * ascending. `retention` is core's own line key and always reconcilable, so it is never one.
     *
     * @return list<string>
     */
    public function missingComponents(int $eventId): array
    {
        $registered = [];
        foreach ($this->components->list() as $component) {
            $registered[$component->id()] = true;
        }
        $registered[Retention::LINE] = true;

        $missing = [];
        foreach ($this->ledger->chargedComponentIdsOf($eventId, Materializer::SOURCE) as $id) {
            if (!isset($registered[$id])) {
                $missing[$id] = true;
            }
        }
        $ids = array_map('strval', array_keys($missing));
        sort($ids, SORT_STRING);

        return $ids;
    }

    /** The first missing component's ID, for the rule `money/<id>`; null when the event's money is not blocked. */
    public function blockedBy(int $eventId): ?string
    {
        return $this->missingComponents($eventId)[0] ?? null;
    }

    /** Whether the event's money is blocked. Asked where money is written or offered. */
    public function isBlocked(int $eventId): bool
    {
        return $this->blockedBy($eventId) !== null;
    }
}
