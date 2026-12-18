<?php

declare(strict_types=1);

namespace Kalaka\Extras\Charges;

use Kalaka\Events\Api\Event;
use Kalaka\Extras\Api\Charge;
use Kalaka\Extras\Api\PayerField;
use Kalaka\Extras\Api\PayerOption;
use Kalaka\Extras\Donation\DonationComponent;
use Kalaka\Forms\Api\FieldKind;
use Kalaka\Foundation\Api\Error\InvalidInput;
use Kalaka\Foundation\Api\Error\RuleViolation;
use Kalaka\Foundation\Api\Module\Contributions;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Ledger\Api\Payer;

/**
 * Reads extra charges as sent (`kalaka/set-extra-charges`'s `charges`), for the preview and the save alike:
 * keys unique and not the donation's, amounts in the event's currency, a type (`consent` or `number`, consent
 * when none is given), whether the congregation share may cover it (`shareable`, false when a charge leaves it
 * out), the payer-kind ID whose line it is (`payer`, the participant when a charge leaves it out), and the field
 * each key already has acceptable to `ChargeField`. A charge naming another payer cannot be `shareable`, since
 * the share's pool is the participant's. A charge may carry a payer question (`payer_field`): its key is no
 * charge's key and no other payer question's, its options' values are unique, and such a charge is never
 * `shareable` and never pointed at by an extra-charge caller (each caller's charge is set by the system, so
 * nobody may answer who pays it). It reads the event's participant fields (no post).
 */
final class ChargesInput
{
    /**
     * The longest a charge key can be: it is an item key of the Extras component (`extras:<key>`),
     * which `FeeComposer` holds to 40 characters.
     */
    public const MAX_KEY_LENGTH = 40;

    /** The JSON schema of one charge as sent. */
    public const ITEM_SCHEMA = [
        'type' => 'object',
        'properties' => [
            'key' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{0,' . (self::MAX_KEY_LENGTH - 1) . '}$'],
            'label' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
            'amount' => ['type' => 'string', 'pattern' => '^[0-9]{1,18}(\\.[0-9]{1,8})?$'],
            'type' => ['type' => 'string', 'enum' => [Charge::CONSENT, Charge::NUMBER]],
            'shareable' => ['type' => 'boolean'],
            'payer' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{0,49}$'],
            'payer_field' => [
                'type' => 'object',
                'properties' => [
                    'key' => [
                        'type' => 'string',
                        'pattern' => '^[a-z][a-z0-9_]{0,' . (self::MAX_KEY_LENGTH - 1) . '}$',
                    ],
                    'label' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                    'options' => [
                        'type' => 'array',
                        'minItems' => 2,
                        'maxItems' => 10,
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'value' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{0,49}$'],
                                'label' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                                'payer' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{0,49}$'],
                            ],
                            'required' => ['value', 'label', 'payer'],
                            'additionalProperties' => false,
                        ],
                    ],
                ],
                'required' => ['key', 'label', 'options'],
                'additionalProperties' => false,
            ],
        ],
        'required' => ['key', 'label', 'amount'],
        'additionalProperties' => false,
    ];

    public function __construct(private readonly ChargeField $field = new ChargeField())
    {
    }

    /**
     * @param array<array-key, mixed> $items the charges as sent, in order, each valid for `ITEM_SCHEMA`
     * @return list<Charge>
     * @throws InvalidInput a key given twice or the donation's, or a number field with a key that allows decimals
     * @throws RuleViolation a key a field of another source holds, or one declared with another type; also the
     *     donation's field when a form field or another type holds `adomany`, since every save declares it
     */
    public function charges(Event $event, array $items): array
    {
        $parsed = [];
        $seen = [];
        $payerKeys = [];
        $pointed = [];
        foreach (Contributions::current()->extraChargeCallers() as $caller) {
            foreach ($caller->pointedKeys($event->id) as $pointedKey) {
                $pointed[$pointedKey] = true;
            }
        }
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new InvalidInput();
            }
            $key = (string) $item['key'];
            if (isset($seen[$key]) || isset($payerKeys[$key]) || $key === DonationComponent::KEY) {
                throw new InvalidInput();
            }
            $type = (string) ($item['type'] ?? Charge::CONSENT);
            $shareable = (bool) ($item['shareable'] ?? false);
            $payer = (string) ($item['payer'] ?? Payer::PARTICIPANT);
            $payerField = isset($item['payer_field']) && is_array($item['payer_field'])
                ? self::payerField($item['payer_field'], $key, $seen, $payerKeys)
                : null;
            if (isset($item['payer_field']) && $payerField === null) {
                throw new InvalidInput();
            }
            // The share's pool is the participant's, so only the participant's charge can be shareable (D4).
            if ($shareable && $payer !== Payer::PARTICIPANT) {
                throw new InvalidInput();
            }
            // A charge with a payer question is never shareable: the share never takes it into its base.
            if ($shareable && $payerField !== null) {
                throw new InvalidInput();
            }
            // A caller points at a charge set by the system: nobody may answer who pays it.
            if ($payerField !== null && isset($pointed[$key])) {
                throw new InvalidInput();
            }
            $seen[$key] = true;
            $this->field->check($event->id, $key, ChargeField::block($type));
            if ($payerField !== null) {
                $payerKeys[$payerField->key] = true;
                $this->field->check($event->id, $payerField->key, FieldKind::CHOICE, false);
            }
            $parsed[] = new Charge(
                $key,
                (string) $item['label'],
                Money::of((string) $item['amount'], $event->currency),
                $type,
                $shareable,
                $payer,
                $payerField,
            );
        }
        $this->field->check($event->id, DonationComponent::KEY, FieldKind::NUMBER, false);

        return $parsed;
    }

    /**
     * One charge's payer question as sent, or nothing when it is not one the save takes: the key follows the
     * charge key pattern and is not the charge's own key, the donation's, an earlier charge's key or another
     * payer question's; 2 to 10 options with unique values, each a payer-kind ID.
     *
     * @param array<array-key, mixed> $field
     * @param array<string, bool> $seen the charge keys read so far
     * @param array<string, bool> $payerKeys the payer question keys read so far
     */
    private static function payerField(array $field, string $ownKey, array $seen, array $payerKeys): ?PayerField
    {
        $key = $field['key'] ?? null;
        $label = $field['label'] ?? null;
        $options = $field['options'] ?? null;
        if (
            !is_string($key)
            || preg_match('/\A[a-z][a-z0-9_]{0,' . (self::MAX_KEY_LENGTH - 1) . '}\z/', $key) !== 1
            || $key === $ownKey
            || $key === DonationComponent::KEY
            || isset($seen[$key])
            || isset($payerKeys[$key])
            || !is_string($label)
            || mb_strlen($label) < 1
            || mb_strlen($label) > 191
            || !is_array($options)
            || !array_is_list($options)
            || count($options) < 2
            || count($options) > 10
        ) {
            return null;
        }
        $parsed = [];
        $values = [];
        foreach ($options as $option) {
            if (!is_array($option)) {
                return null;
            }
            $value = $option['value'] ?? null;
            $optionLabel = $option['label'] ?? null;
            $payer = $option['payer'] ?? null;
            if (
                !is_string($value)
                || preg_match('/\A[a-z][a-z0-9_]{0,49}\z/', $value) !== 1
                || isset($values[$value])
                || !is_string($optionLabel)
                || mb_strlen($optionLabel) < 1
                || mb_strlen($optionLabel) > 191
                || !is_string($payer)
                || preg_match('/\A[a-z][a-z0-9_]{0,49}\z/', $payer) !== 1
            ) {
                return null;
            }
            $values[$value] = true;
            $parsed[] = new PayerOption($value, $optionLabel, $payer);
        }

        return new PayerField($key, $label, $parsed);
    }
}
