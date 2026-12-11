<?php

declare(strict_types=1);

namespace Kalaka\Extras\Donation;

use Kalaka\Foundation\Api\Error\SystemFailure;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Ledger\Api\Payer;
use Kalaka\ParticipantFields\Api\ParticipantFields;
use Kalaka\Pricing\Api\ChargesFixedKeys;
use Kalaka\Pricing\Api\FeeComponent;
use Kalaka\Pricing\Api\FeeComponentInput;
use Kalaka\Pricing\Api\FeeStage;
use Kalaka\Pricing\Api\FeeTargets;
use Kalaka\Pricing\Api\LineName;
use Kalaka\Pricing\Api\NamedFeeComponent;
use Kalaka\Registrations\Api\RegistrationKey;

/**
 * The donation's fee component, at the extras stage: the value of the event's number field with the fixed key
 * `adomany` (only a number field; a consent or a text field with the key is not the donation), owed by the
 * participant as one `donation` line, exactly as stored (no whole-number rule; the form field's own settings
 * decide whether decimals are allowed). Empty, 0, a negative value or an event without that field owes nothing
 * and writes no line. There is no setting: the key alone decides. The congregation share never covers it: only
 * the charges marked `shareable` reach the share's base, and the donation is not a charge.
 *
 * The field is declared by the extras' save (`SetExtraCharges`: an `extension` number field, form-writable, which
 * adopts a form field of the same type that holds the key); a form field joins it by the key. The line is named
 * with that participant field's own title (`NamedFeeComponent`), read by event; without the field, or with a
 * title that is empty, the line is left unnamed and reads as any other unnamed line.
 */
final class DonationComponent implements FeeComponent, NamedFeeComponent, ChargesFixedKeys
{
    public const ID = 'donation';

    /** The key of the participant field that is the event's donation, fixed by Kaláka. */
    public const KEY = 'adomany';

    /** The donation field's title, the declarer's text. */
    public const FIELD_TITLE = 'Adomány';

    public function __construct(private readonly ParticipantFields $fields = new ParticipantFields())
    {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function stage(): FeeStage
    {
        return FeeStage::Extras;
    }

    /**
     * The fixed key, whatever the event's settings say: the form's price preview refreshes on `adomany` before the
     * extras' save has declared the field (`ChargesFixedKeys`).
     *
     * @return list<string>
     */
    public function fixedFieldKeys(): array
    {
        return [self::KEY];
    }

    public function targets(FeeComponentInput $input): FeeTargets
    {
        $kind = $input->facts->fieldKind(self::KEY);
        if ($kind === null || !$kind->isNumber()) {
            return FeeTargets::none();
        }
        try {
            $value = $input->facts->get(self::KEY);
        } catch (SystemFailure) {
            return FeeTargets::none();
        }
        if (!is_string($value->data) || preg_match('/\A-?[0-9]+(\.[0-9]+)?\z/', $value->data) !== 1) {
            return FeeTargets::none();
        }
        $amount = Money::of($value->data, $input->currency);

        return $amount->isPositive() ? new FeeTargets([Payer::PARTICIPANT => $amount]) : FeeTargets::none();
    }

    /**
     * The one undivided `donation` line, named with the event's donation participant field's title (`FIELD_TITLE`
     * once the extras' save has declared it, and an organizer's own text after a form field was adopted): nothing
     * without the field, or with an empty title, so the line then reads as `fee` like any unnamed one. A retired
     * field names it too, so a stored donation keeps its name. [UNAPPROVED N1756]
     *
     * @param list<?string> $items
     * @return array<string, LineName>
     */
    public function lineNames(RegistrationKey $registration, array $items): array
    {
        if (!in_array('', $items, true) && !in_array(null, $items, true)) {
            return [];
        }
        $title = $this->fieldTitle($registration->eventId);

        return $title === null ? [] : ['' => new LineName(LineName::COMPONENT, $title)];
    }

    /**
     * The donation participant field's title, or null when the event has no such field or its title is empty.
     * Retired fields count: the line of a stored donation keeps its name after its field retires.
     */
    private function fieldTitle(int $eventId): ?string
    {
        foreach ($this->fields->of($eventId, true) as $field) {
            if ($field->key !== self::KEY) {
                continue;
            }
            $title = trim($field->title);

            return $title === '' ? null : $title;
        }

        return null;
    }
}
