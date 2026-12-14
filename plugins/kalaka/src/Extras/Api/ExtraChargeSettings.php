<?php

declare(strict_types=1);

namespace Kalaka\Extras\Api;

use Kalaka\Pricing\Api\ProposedComponentSettings;

/**
 * A caller whose own setting the money settings file carries under its component ID: the wrapper Extras
 * registers as its fee component delegates `Pricing\Api\ConfigurableFeeComponent` to this interface, so
 * `wp kalaka money-settings show|preview|apply` reads and writes the caller's settings without core knowing
 * them.
 */
interface ExtraChargeSettings extends ExtraChargeCaller
{
    /** @return array<string, mixed> */
    public function settingsToArray(int $eventId): array;

    /**
     * @param array<array-key, mixed> $settings
     * @throws \Kalaka\Foundation\Api\Error\InvalidInput when the settings are not valid
     */
    public function settingsFromArray(int $eventId, array $settings): ProposedComponentSettings;
}
