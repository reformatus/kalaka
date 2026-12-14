<?php

declare(strict_types=1);

namespace Kalaka\Support\Offers;

use Kalaka\Registrations\Api\ItemChosen;
use Kalaka\Registrations\Api\Registrations;
use Kalaka\Support\Api\Offer;

/**
 * The rule that keeps a settings save from taking something from somebody (Q-B0-6, [UNAPPROVED N99]): an offer
 * an open (`registered` or `waitlisted`) registration has selected cannot be removed or have its "must be
 * requested" flag flipped (a line or a refusal would be taken or overridden), judged by the one shared read
 * `Registrations::openHolds()`. Turning a selected offer automatic while an open registration has selected it is
 * refused the same way; turning automatic off, or removing or changing an automatic offer, is an ordinary price
 * change. Switching an offer off, or flipping
 * its flag, counts as removing a chosen item: the
 * guard calls `Registrations::refuseRemovingChosen()` and lets it throw core's `ItemChosen` (`kalaka_item_chosen`),
 * one refusal and one code; it throws nothing of its own. [UNAPPROVED N699] A
 * limit may be added, lowered or raised at any time (every chooser holds a seat row, so the count is right): a
 * lower limit only makes the pool stand over. It runs in the preview and before any save of an apply, and again
 * inside the use case as a guard. A plain read: the selections are one statement
 * per watched offer.
 *
 * A submit that selects an offer locks the offer's row (every chosen offer is claimed, limited or not), so the
 * guard inside the use case, which holds the rows, sees every selection that was committed before it.
 */
final class OfferChangeGuard
{
    public function __construct(
        private readonly Registrations $registrations = new Registrations(),
        private readonly OfferRepository $offers = new OfferRepository(),
    ) {
    }

    /**
     * The same check against the event's stored offers, read plainly: for the preview and for the apply before it
     * saves anything.
     *
     * @param list<Offer> $proposed
     * @throws ItemChosen when a watched offer is selected on an open registration
     */
    public function checkAgainstStored(int $eventId, array $proposed): void
    {
        $stored = [];
        foreach ($this->offers->forEvent($eventId) as $record) {
            $stored[$record->key] = $record;
        }
        $this->check($eventId, $stored, $proposed);
    }

    /**
     * @param array<string, OfferRecord> $stored by key
     * @param list<Offer> $proposed
     * @throws ItemChosen when a watched offer is selected on an open registration
     */
    public function check(int $eventId, array $stored, array $proposed): void
    {
        $kept = [];
        foreach ($proposed as $offer) {
            $kept[$offer->key] = $offer;
        }
        foreach ($stored as $key => $record) {
            $next = $kept[$key] ?? null;
            // Nobody selected an automatic offer, even if a form still shows the consent of its selected days.
            $changes = !$record->automatic
                && ($next === null || $record->needsRequest !== $next->needsRequest || $next->automatic);
            if ($changes) {
                $this->registrations->refuseRemovingChosen($eventId, $key, '1');
            }
        }
    }
}
