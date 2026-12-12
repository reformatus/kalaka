<?php

declare(strict_types=1);

namespace Kalaka\LateFee\Api;

use Kalaka\Events\Api\Events;
use Kalaka\Foundation\Api\Error\NotFound;
use Kalaka\LateFee\LateFeeSetting;
use Kalaka\LateFee\LateFeeSettingsInput;
use Kalaka\LateFee\LateFeeSettingsRepository;
use Kalaka\LateFee\ProposedLateFee;

/**
 * The event's late fee for every other module and the money settings (money.md, "Late fee"): its setting, and
 * proposed settings to hand to `Pricing\Api\MoneySettings` (preview → confirm → apply). Plain reads, outside
 * any use case.
 */
final class LateFee
{
    public function __construct(
        private readonly LateFeeSettingsRepository $settings = new LateFeeSettingsRepository(),
        private readonly Events $events = new Events(),
        private readonly LateFeeSettingsInput $input = new LateFeeSettingsInput(),
    ) {
    }

    /** The event's setting, or null when it has none; a setting with no charge is off. */
    public function setting(int $eventId): ?LateFeeSetting
    {
        return $this->settings->find($eventId)?->setting();
    }

    /**
     * Proposed settings: the charge key and the tiers, as the money settings file carries them.
     *
     * @param mixed $settings the decoded settings
     * @throws NotFound when there is no such event
     * @throws \Kalaka\Foundation\Api\Error\InvalidInput when the setting is not valid; `kalaka/set-late-fee`
     *                                                     checks its schema again
     */
    public function propose(int $eventId, mixed $settings): ProposedLateFee
    {
        if ($this->events->find($eventId) === null) {
            throw new NotFound();
        }
        $setting = $this->input->setting($eventId, $settings);

        return new ProposedLateFee($setting, [
            'event_id' => $eventId,
            'charge' => $setting->chargeKey,
            'tiers' => $setting->tiers,
        ]);
    }
}
