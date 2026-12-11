<?php

declare(strict_types=1);

namespace Kalaka\Pricing\Api;

use Kalaka\Foundation\Api\Money\Money;

/**
 * The confirmation threshold (money.md, "Confirmation"; modules-and-extensions.md, "The extension surface"): an
 * inside point a fee component implements to say how much the payments of every payer together must reach for
 * confirmation, or null to keep core's per-payer rule (each payer reaches its own full target). The deposit
 * extension sets the event's deposit. A threshold above what the registration owes, or below zero, is held to
 * that total or zero; the lowest non-null answer of the components wins (`ConfirmationThresholds`). It reads its
 * own current settings and writes nothing.
 */
interface ConfirmationThreshold
{
    /** @throws \Throwable anything, which fails the confirmation rule */
    public function threshold(ConfirmationThresholdInput $input): ?Money;
}
