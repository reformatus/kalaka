<?php

declare(strict_types=1);

namespace Kalaka\Support\Offers;

use Kalaka\Foundation\Api\Error\InvalidInput;
use Kalaka\Forms\Api\ValueType;
use Kalaka\Ledger\Api\Payer;
use Kalaka\ParticipantFields\Api\ParticipantFields;
use Kalaka\Pricing\Api\ConfigurableFeeComponent;
use Kalaka\Pricing\Api\FeeComponentInput;
use Kalaka\Pricing\Api\FeeStage;
use Kalaka\Pricing\Api\FeeTargets;
use Kalaka\Pricing\Api\LineName;
use Kalaka\Pricing\Api\NamedFeeComponent;
use Kalaka\Pricing\Api\PlainAmount;
use Kalaka\Pricing\Api\ProposedComponentSettings;
use Kalaka\Registrations\Api\RegistrationFacts;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\Seats;
use Kalaka\Support\Api\Offer;
use Kalaka\Support\Api\Offers;
use Kalaka\Support\Directory\NodeRepository;
use Kalaka\Support\Picker\CongregationFieldType;

/**
 * The support offers' fee component, at the support stage (money.md, "Sponsor and church support"). An offer is
 * selected by the participant field whose key is the offer's key, a consent holding `1`. An automatic offer is
 * instead granted when a congregation answer's stored path contains its node's external ID: the facts cannot
 * list field keys, so the event's congregation fields are found by their type (`ParticipantFields::of()`, retired
 * fields included) in one deliberate read beside the facts, made only when an automatic offer exists; the answer's
 * path is read from the facts value, never from the live tree. In the offers' order, an offer applies when it is
 * selected (or, automatic, granted), it needs no request or its answer `<key>_answer` is `approved`, and it has
 * no limit or the registration holds its seat; an offer refused, or whose seat is not held, gives no line.
 * A draft composes a selected offer that awaits its request as if it were granted
 * (`FeeComponentInput::$assumeGranted`), and reads a limited offer's places left from the form's own
 * `seats_left` value, never with a seat read. Each
 * applying offer is its own participant-side line, `support:<key>` (`FeeTargets::ofItems()`), a negative amount,
 * and all of them together are capped at the base price (the tier stage), the earlier offers first, so the fee
 * never goes negative and an offer that finds nothing left writes no line. It reads only the registration's
 * facts, its own current settings (or the proposed ones in a preview) and the seats the registration holds,
 * never a charge line. [UNAPPROVED N96, N97]
 */
final class SupportComponent implements ConfigurableFeeComponent, NamedFeeComponent
{
    public const ID = 'support';

    /** @param list<Offer>|null $proposed the offers to compose with instead of the stored ones (a preview) */
    public function __construct(
        private readonly OfferRepository $offers = new OfferRepository(),
        private readonly ?array $proposed = null,
        private readonly Seats $seats = new Seats(),
        private readonly ParticipantFields $fields = new ParticipantFields(),
        private readonly NodeRepository $nodes = new NodeRepository(),
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function stage(): FeeStage
    {
        return FeeStage::Support;
    }

    public function targets(FeeComponentInput $input): FeeTargets
    {
        $offers = $this->proposed ?? $this->storedOffers($input->registration->eventId);
        $left = $input->before->of(FeeStage::Tier, Payer::PARTICIPANT);
        $items = [];
        $held = null;
        $congregationKeys = null;
        foreach ($offers as $offer) {
            if (!$left->isPositive()) {
                break;
            }
            if ($offer->automatic) {
                $congregationKeys ??= $this->congregationKeys($input->registration->eventId);
                if (!self::granted($input->facts, $offer, $congregationKeys)) {
                    continue;
                }
            } elseif (!self::selected($input->facts, $offer)) {
                continue;
            }
            if (!$offer->automatic && $offer->limit !== null) {
                if ($input->draft) {
                    // A draft holds no seat: the form's own places left decide, so a limited offer does not
                    // apply while the event is full (CF4), as a submit would decide (S75). A plain read, no
                    // lock.
                    if (!self::poolHasPlace($input->facts, $offer)) {
                        continue;
                    }
                } else {
                    $held ??= $this->seats->poolsOf($input->registration);
                    $pool = (new OfferSeatPool($input->registration->eventId, $offer->key))->key();
                    if (!in_array($pool, $held, true)) {
                        continue;
                    }
                }
            }
            if (!$offer->automatic && $offer->needsRequest && !self::answered($input->facts, $offer)) {
                // A draft composes a selected offer that awaits its request as if it were granted; a refused
                // one never applies.
                if (!$input->draft || !$input->assumeGranted || self::refused($input->facts, $offer)) {
                    continue;
                }
            }
            $amount = $offer->amount->isGreaterThan($left) ? $left : $offer->amount;
            $items[$offer->key] = [Payer::PARTICIPANT => $amount->negated()];
            $left = $left->minus($amount);
        }

        return FeeTargets::ofItems($items);
    }

    /**
     * A line is named by its offer's own label, the organizers' text (`LineName::COMPONENT`); a line of an offer
     * that was removed is left out and reads as „Díj”. [UNAPPROVED N98]
     */
    public function lineNames(RegistrationKey $registration, array $items): array
    {
        $names = [];
        foreach ($this->offers->forEvent($registration->eventId) as $record) {
            if (in_array($record->key, $items, true)) {
                $names[$record->key] = new LineName(LineName::COMPONENT, $record->label);
            }
        }

        return $names;
    }

    public function settingsToArray(int $eventId): array
    {
        $offers = [];
        foreach ((new Offers($this->offers))->offers($eventId) as $offer) {
            $offers[] = [
                'key' => $offer->key,
                'label' => $offer->label,
                'node' => $offer->node,
                'amount' => PlainAmount::of($offer->amount),
                'request' => $offer->needsRequest,
                'limit' => $offer->limit,
                'automatic' => $offer->automatic,
            ];
        }

        return ['offers' => $offers];
    }

    public function settingsFromArray(int $eventId, array $settings): ProposedComponentSettings
    {
        $offers = $settings['offers'] ?? null;
        if (array_keys($settings) !== ['offers'] || !is_array($offers) || !array_is_list($offers)) {
            throw new InvalidInput();
        }

        return (new Offers($this->offers))->propose($eventId, $offers);
    }

    /**
     * The stored offers with their node's external ID: a stored record carries only the node's row, so an
     * automatic offer's node is read (once per node, only when an automatic offer exists), or a preview would
     * match an external ID the apply cannot see.
     *
     * @return list<Offer>
     */
    private function storedOffers(int $eventId): array
    {
        $externalIds = [];
        $offers = [];
        foreach ($this->offers->forEvent($eventId) as $record) {
            $externalId = '';
            if ($record->automatic) {
                if (!isset($externalIds[$record->nodeId])) {
                    $node = $this->nodes->find($record->nodeId);
                    $externalIds[$record->nodeId] = $node === null ? '' : $node->externalId;
                }
                $externalId = $externalIds[$record->nodeId];
            }
            $offers[] = $record->offer($externalId);
        }

        return $offers;
    }

    /**
     * The keys of the event's congregation fields, found by their type, retired fields included: the facts
     * cannot list field keys, so this is the one deliberate read beside them.
     *
     * @return list<string>
     */
    private function congregationKeys(int $eventId): array
    {
        $keys = [];
        foreach ($this->fields->of($eventId, true) as $field) {
            if ($field->type === CongregationFieldType::BLOCK_NAME) {
                $keys[] = $field->key;
            }
        }

        return $keys;
    }

    /**
     * Whether an automatic offer is granted: some congregation answer's stored path (the facts value's choice
     * data, the snapshot's external IDs) contains the offer's node, the node itself included. A match in any
     * congregation field grants it once; no answer grants nothing.
     *
     * @param list<string> $keys
     */
    private static function granted(RegistrationFacts $facts, Offer $offer, array $keys): bool
    {
        if ($offer->node === '') {
            return false;
        }
        foreach ($keys as $key) {
            if (!$facts->has($key)) {
                continue;
            }
            $value = $facts->get($key);
            if ($value->type !== ValueType::Choice || !is_array($value->data)) {
                continue;
            }
            if (in_array($offer->node, $value->data, true)) {
                return true;
            }
        }

        return false;
    }

    /** Whether the registrant selected the offer: its consent holds `1`, apart from its seat and its answer. */
    private static function selected(RegistrationFacts $facts, Offer $offer): bool
    {
        $kind = $facts->fieldKind($offer->key);

        return $kind !== null && $kind->isConsent() && self::textOf($facts, $offer->key) === '1';
    }

    /** Whether an offer that must be requested has its answer (`approved`). */
    private static function answered(RegistrationFacts $facts, Offer $offer): bool
    {
        return self::choiceOf($facts, $offer->key . SetSupportOffers::ANSWER_SUFFIX) === 'approved';
    }

    /** Whether the offer's answer says no; a refused offer never applies, granted in a draft or not. */
    private static function refused(RegistrationFacts $facts, Offer $offer): bool
    {
        return self::choiceOf($facts, $offer->key . SetSupportOffers::ANSWER_SUFFIX) === 'refused';
    }

    /**
     * Whether the form's places left in the offer's pool are above zero: the value the form's conditions read
     * (`seats_left.<offer key>.1`), 0 while the event is full and none for a pool with no limit. Missing does
     * not apply: a draft never reads a seat itself.
     */
    private static function poolHasPlace(RegistrationFacts $facts, Offer $offer): bool
    {
        $key = OfferClaims::seatsLeftKey($offer->key);
        if (!$facts->has($key)) {
            return false;
        }
        $value = $facts->get($key);

        return $value->type === ValueType::Number && is_string($value->data) && (int) $value->data > 0;
    }

    private static function textOf(RegistrationFacts $facts, string $key): ?string
    {
        if (!$facts->has($key)) {
            return null;
        }
        $data = $facts->get($key)->data;

        return is_string($data) ? $data : null;
    }

    private static function choiceOf(RegistrationFacts $facts, string $key): ?string
    {
        if (!$facts->has($key)) {
            return null;
        }
        $data = $facts->get($key)->data;

        return is_array($data) && count($data) === 1 ? (string) $data[0] : null;
    }
}
