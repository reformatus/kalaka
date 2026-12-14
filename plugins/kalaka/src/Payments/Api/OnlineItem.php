<?php

declare(strict_types=1);

namespace Kalaka\Payments\Api;

use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Ledger\Api\Payer;
use Kalaka\Registrations\Api\RegistrationKey;

/** One item of a paid or refunded request: what one payer paid or got back for one registration. */
final readonly class OnlineItem
{
    /**
     * @param Money $amount above zero, in either direction; zero only on a paid item whose coupon part
     *                      (below) is above zero, when no card money moved for this item
     * @param string $itemRef the provider's ID of the item within its request, `[a-z0-9_.-]`, at most 40
     * @param ?Money $couponAmount the part of the item a coupon paid, above zero and in the item's
     *                             currency, on a paid report only; null when no coupon part counts
     * @throws \InvalidArgumentException
     */
    public function __construct(
        public RegistrationKey $registration,
        public string $payer,
        public Money $amount,
        public string $itemRef,
        public ?Money $couponAmount = null,
    ) {
        // Currency has one case today, so the comparison is constant until a second currency is added.
        // @phpstan-ignore identical.alwaysTrue
        $sameCurrency = $couponAmount !== null && $couponAmount->currency() === $amount->currency();
        $couponCarries = $couponAmount !== null && $couponAmount->isPositive() && $sameCurrency;
        if (
            !Payer::isValid($payer)
            || !($amount->isPositive() || ($couponCarries && !$amount->isNegative()))
            || ($couponAmount !== null && !$couponCarries)
            || preg_match(OnlineRefs::REF_PATTERN, $itemRef) !== 1
        ) {
            throw new \InvalidArgumentException('An online item has a payer, a positive amount and an item ref.');
        }
    }
}
