<?php

declare(strict_types=1);

namespace Kalaka\LateFee;

/**
 * A row of `kalaka_late_fee_settings`: the event's pointed charge key and its tiers as a JSON list, null for
 * every tier; `version` is the row's.
 */
final class LateFeeSettingsRecord
{
    /** @param ?list<string> $tiers */
    public function __construct(
        public readonly int $eventId,
        public ?string $chargeKey,
        public ?array $tiers,
        public int $version = 0,
    ) {
    }

    public function setting(): LateFeeSetting
    {
        return new LateFeeSetting($this->chargeKey, $this->tiers);
    }
}
