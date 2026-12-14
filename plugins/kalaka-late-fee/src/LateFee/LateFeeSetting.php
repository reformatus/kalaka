<?php

declare(strict_types=1);

namespace Kalaka\LateFee;

/**
 * An event's late fee setting: the key of the extra charge it adds (null: the setting is off) and the price
 * tiers that pay it (null: every registration; an empty list: none). A tier is the registration's answer in
 * the price ladder's field `price_tier`.
 */
final readonly class LateFeeSetting
{
    /** @param ?list<string> $tiers */
    public function __construct(
        public ?string $chargeKey,
        public ?array $tiers,
    ) {
    }

    /** Whether the tier pays the late fee: every tier when none is listed, else only a listed one. */
    public function paysTier(?string $tier): bool
    {
        if ($this->tiers === null) {
            return true;
        }

        return $tier !== null && in_array($tier, $this->tiers, true);
    }
}
