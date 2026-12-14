<?php

declare(strict_types=1);

namespace Kalaka\Extras\Charges;

use Kalaka\Extras\Api\ChargePointed;
use Kalaka\Foundation\Api\Module\Contributions;
use Kalaka\Registrations\Api\ItemChosen;
use Kalaka\Registrations\Api\Registrations;

/**
 * A charge an open (`registered` or `waitlisted`) registration chose is not removed (D3, the same
 * rule as #239's tier guard (N129) and #237's offer guard): the save's preview and the save itself refuse, so a
 * line is never reversed behind a registrant's back. A charge no open registration chose may be removed, and its
 * declared field stays declared. A charge is chosen by a positive value of its field: a consent's `1`, a quantity
 * of one or more (`Registrations::refuseRemovingChosen()`, with no value: `openChose()`). A plain read: one per
 * removed charge.
 */
final class ChargeRemovalGuard
{
    public function __construct(private readonly Registrations $registrations = new Registrations())
    {
    }

    /**
     * A charge a caller points at is not removed either (money.md, "Late fee": the late fee adds an ordinary
     * charge, so taking the charge out behind it would leave the fee without a line).
     *
     * @param list<string> $stored the keys of the event's charges now
     * @param list<string> $proposed the keys the save keeps
     * @throws ItemChosen when a removed charge is chosen on an open registration
     * @throws ChargePointed when a contributed caller points at the removed charge
     */
    public function check(int $eventId, array $stored, array $proposed): void
    {
        $pointed = [];
        foreach (Contributions::current()->extraChargeCallers() as $caller) {
            foreach ($caller->pointedKeys($eventId) as $key) {
                $pointed[$key] = true;
            }
        }
        foreach (array_diff($stored, $proposed) as $key) {
            if (isset($pointed[$key])) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a charge key, never output
                throw new ChargePointed($key);
            }
            $this->registrations->refuseRemovingChosen($eventId, $key, null);
        }
    }
}
