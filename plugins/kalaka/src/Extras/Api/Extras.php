<?php

declare(strict_types=1);

namespace Kalaka\Extras\Api;

use Kalaka\Events\Api\Events;
use Kalaka\Extras\Charges\ChargeField;
use Kalaka\Extras\Charges\ChargeRemovalGuard;
use Kalaka\Extras\Charges\ChargeRecord;
use Kalaka\Extras\Charges\ChargeRepository;
use Kalaka\Extras\Charges\ChargesInput;
use Kalaka\Extras\ExtrasComponent;
use Kalaka\Foundation\Api\Error\InvalidInput;
use Kalaka\Foundation\Api\Error\NotFound;
use Kalaka\Foundation\Api\Error\RuleViolation;
use Kalaka\Foundation\Api\Money\Currency;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\ParticipantFields\Api\ParticipantFields;
use Kalaka\Registrations\Api\ItemChosen;
use Kalaka\Registrations\Api\RegistrationFacts;

/**
 * Extra charges for every other module and the settings screen (S72): an event's charges, and proposed
 * ones to hand to `Pricing\Api\MoneySettings` (preview → confirm → apply; money.md, "Money settings
 * apply"). Plain reads, outside any use case.
 */
final class Extras
{
    public function __construct(
        private readonly ChargeRepository $charges = new ChargeRepository(),
        private readonly Events $events = new Events(),
        private readonly ChargesInput $input = new ChargesInput(),
        private readonly ParticipantFields $fields = new ParticipantFields(),
        private readonly ChargeRemovalGuard $guard = new ChargeRemovalGuard(),
        private readonly ChargeField $field = new ChargeField(),
    ) {
    }

    /**
     * The event's charges in order; none when it has none. A charge's type is its declared field's: a number for
     * a number field whatever its source, a consent otherwise.
     *
     * @return list<Charge>
     */
    public function charges(int $eventId): array
    {
        $fields = [];
        foreach ($this->fields->of($eventId, true) as $field) {
            $fields[$field->key] = $field;
        }

        return array_map(
            static fn (ChargeRecord $record): Charge => new Charge(
                $record->key,
                $record->label,
                $record->amount,
                ChargeField::typeOf($fields, $record->key),
                $record->shareable,
                $record->payer,
                $record->payerField,
            ),
            $this->charges->forEvent($eventId)
        );
    }

    /**
     * What the registration owes for the charges marked `shareable`, by the extras component's own rule (a
     * consent once, a whole number n times, nothing when nothing is owed): the stored charges, or the proposed
     * ones when given. A plain read for the congregation share: its base is the base price plus this amount.
     *
     * @param list<Charge>|null $charges the proposed charges, in place of the stored ones (a preview)
     */
    public function shareableOwed(RegistrationFacts $facts, Currency $currency, ?array $charges = null): Money
    {
        return (new ExtrasComponent(proposed: $charges))->shareableOwed($facts, $currency);
    }

    /**
     * Proposed charges, the whole list in order (an empty list removes them), each
     * `{key, label, amount, type?, shareable?, payer?, payer_field?}`: `amount` a decimal string in the event's
     * currency, `type` `consent` (the default) or `number`, `shareable` false when left out, `payer` the
     * participant when left out,
     * `payer_field` (`{key, label, options: [{value, label, payer}]}`) none when left out;
     * the charge declares the participant field with its key and type when it is saved, and its payer question's
     * choice field beside it.
     *
     * @param list<array<string, mixed>> $charges
     * @throws NotFound when there is no such event
     * @throws RuleViolation when a field another source defined holds a charge's key, or (`FieldDecimalsHeld`)
     *     when a form holds a number charge's key with decimals
     * @throws ItemChosen when a charge an open registration chose is taken out (`ChargeRemovalGuard`)
     * @throws ChargePointed when a contributed caller points at the removed charge (`ChargeRemovalGuard`)
     * @throws InvalidInput when the charges are not valid; `kalaka/set-extra-charges` checks its schema again
     */
    public function propose(int $eventId, array $charges): ProposedExtras
    {
        $event = $this->events->find($eventId) ?? throw new NotFound();
        $checked = [];
        foreach ($charges as $charge) {
            $valid = rest_validate_value_from_schema($charge, ChargesInput::ITEM_SCHEMA);
            $sanitized = $valid === true ? rest_sanitize_value_from_schema($charge, ChargesInput::ITEM_SCHEMA) : null;
            if ($valid !== true || !is_array($sanitized)) {
                throw new InvalidInput();
            }
            // Sanitized as the save reads it (`Runner::checkedInput()`), so a preview and an apply agree on the
            // charge: a `"false"` shareable is false, never cast to true below.
            $checked[] = $sanitized;
        }
        $charges = $checked;
        // The forms first (the whole save is refused, naming them), before the record-based checks below.
        foreach ($charges as $charge) {
            if (($charge['type'] ?? Charge::CONSENT) === Charge::NUMBER) {
                $this->field->checkForms($eventId, (string) $charge['key']);
            }
        }
        $input = ['event_id' => $eventId, 'currency' => $event->currency->value, 'charges' => $charges];

        $proposed = $this->input->charges($event, $charges);
        $this->guard->check(
            $eventId,
            array_map(
                static fn (ChargeRecord $record): Charge => $record->charge(),
                $this->charges->forEvent($eventId)
            ),
            $proposed
        );

        return new ProposedExtras($proposed, $input);
    }
}
