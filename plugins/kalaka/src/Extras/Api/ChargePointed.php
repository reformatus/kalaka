<?php

declare(strict_types=1);

namespace Kalaka\Extras\Api;

use Kalaka\Foundation\Api\Error\RuleViolation;

/**
 * A charge a contributed extra-charge caller points at cannot be removed while the caller points at it: its own
 * refusal, apart from `ItemChosen` (no registration chose it). The caller can move or clear its pointer first.
 */
final class ChargePointed extends RuleViolation
{
    public function __construct(public readonly string $chargeKey)
    {
        parent::__construct();
    }

    public function errorCode(): string
    {
        return 'kalaka_charge_pointed';
    }
}
