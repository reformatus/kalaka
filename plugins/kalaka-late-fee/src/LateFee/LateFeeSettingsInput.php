<?php

declare(strict_types=1);

namespace Kalaka\LateFee;

use Kalaka\Extras\Api\Charge;
use Kalaka\Extras\Api\Extras;
use Kalaka\Foundation\Api\Error\InvalidInput;

/**
 * Reads the late fee setting as the money settings file carries it: `{"charge": "<charge key>"|null, "tiers":
 * ["<tier key>", …]|null}`. A charge key must be one of the event's consent-type extra charges; null turns the
 * late fee off. An absent `tiers` (or null) means every registration pays, an empty list none. It writes nothing.
 */
final class LateFeeSettingsInput
{
    /** The most tiers one setting lists, as the sibling money-settings inputs cap their lists. */
    public const MAX_TIERS = 50;

    /** A tier key, as the price ladder's tier keys are. */
    public const TIER_PATTERN = '/\A[a-z][a-z0-9_]{0,63}\z/';
    public function __construct(private readonly Extras $extras = new Extras())
    {
    }

    /**
     * @param mixed $settings the decoded settings
     * @throws InvalidInput when the shape or a charge is not valid
     */
    public function setting(int $eventId, mixed $settings): LateFeeSetting
    {
        if (!is_array($settings) || ($settings !== [] && array_is_list($settings))) {
            throw new InvalidInput();
        }
        $unknown = array_diff(array_keys($settings), ['charge', 'tiers']);
        if ($unknown !== []) {
            throw new InvalidInput();
        }

        $charge = $settings['charge'] ?? null;
        if ($charge !== null) {
            if (!is_string($charge) || preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $charge) !== 1) {
                throw new InvalidInput();
            }
            $found = null;
            foreach ($this->extras->charges($eventId) as $candidate) {
                if ($candidate->key === $charge) {
                    $found = $candidate;
                    break;
                }
            }
            // The late fee adds an ordinary consent-type extra charge (D1, D2): no other charge is a late fee.
            // The charge must already be saved: one apply cannot add it and point at it. A charge with a payer
            // question is last: nobody may answer who pays a charge the system sets.
            if ($found === null || $found->type !== Charge::CONSENT || $found->payerField !== null) {
                throw new InvalidInput();
            }
        }

        $tiers = $settings['tiers'] ?? null;
        if ($tiers !== null) {
            if (!is_array($tiers) || !array_is_list($tiers) || count($tiers) > self::MAX_TIERS) {
                throw new InvalidInput();
            }
            foreach ($tiers as $tier) {
                if (!is_string($tier) || preg_match(self::TIER_PATTERN, $tier) !== 1) {
                    throw new InvalidInput();
                }
            }
        }

        return new LateFeeSetting($charge, $tiers);
    }
}
