<?php

declare(strict_types=1);

namespace Kalaka\Support\Offers;

use Kalaka\Events\Api\Event;
use Kalaka\Forms\Api\EventValues;
use Kalaka\Forms\Api\ValidatedAnswers;
use Kalaka\Registrations\Api\PoolEntry;
use Kalaka\Registrations\Api\SeatClaim;
use Kalaka\Registrations\Api\SeatClaimSource;

/**
 * The seat claims of a registration's support offers: one claim, in the offer's own field, for each offer, limited
 * or not, the registration is entitled to now (a chooser always holds its seat row): its consent is ticked and,
 * for an offer that must be requested, the answer is not `refused`. A refused offer gives no claim, whether the
 * values are a submit's answers or a registration's stored values asked again at admission or restore, so a
 * restore never retakes the seat of a refusal. It locks nothing, counts nothing and writes nothing: the submit
 * locks the pools (a full one refuses the submit, with the message on that field) and takes the seats when the
 * registration becomes `registered`. `pools()` lists the pool of every offer of the event, for the form host's
 * `seats_left.<offer key>.1`. [UNAPPROVED N96, N103]
 */
final class OfferClaims implements SeatClaimSource
{
    /** The consent's selected value: the pool variable's third part, `seats_left.<offer key>.1`. */
    private const SELECTED = '1';

    public function __construct(private readonly OfferRepository $offers = new OfferRepository())
    {
    }

    /** The form variable of the offer's pool: `seats_left.<offer key>.1`, as `pools()` lists it. */
    public static function seatsLeftKey(string $offerKey): string
    {
        return EventValues::POOL_SEATS_PREFIX . $offerKey . '.' . self::SELECTED;
    }

    public function claims(Event $event, ValidatedAnswers $answers): array
    {
        $stored = $answers->stored();
        $claims = [];
        foreach ($this->offers->forEvent($event->id) as $offer) {
            // An automatic offer takes no seat, even when a registration still stores a selection for it.
            if ($offer->automatic) {
                continue;
            }
            if (
                ($stored[$offer->key] ?? '') === self::SELECTED
                && ($stored[$offer->key . SetSupportOffers::ANSWER_SUFFIX] ?? '') !== 'refused'
            ) {
                $claims[] = new SeatClaim($offer->key, new OfferSeatPool($event->id, $offer->key, $this->offers));
            }
        }

        return $claims;
    }

    public function pools(Event $event): array
    {
        $entries = [];
        foreach ($this->offers->forEvent($event->id) as $offer) {
            if ($offer->automatic) {
                continue;
            }
            $entries[] = new PoolEntry(
                $offer->key,
                self::SELECTED,
                new OfferSeatPool($event->id, $offer->key, $this->offers)
            );
        }

        return $entries;
    }
}
