<?php

declare(strict_types=1);

namespace Kalaka\LateFee;

use Kalaka\Extras\Api\ExtraChargeComponent;
use Kalaka\Pricing\Api\FeeComponent;
use Kalaka\Pricing\Api\ProposedComponentSettings;
use Kalaka\Pricing\Api\SettingsSave;

/**
 * Proposed late fee settings for an event, for a money settings preview and apply (`LateFee::propose()`). Its
 * component carries the proposed setting; the preview's own hook makes the component's apply-time version, whose
 * caller judges exactly as the apply's re-evaluation will, so the preview shows every fee that appears or goes
 * before anything is written.
 */
final readonly class ProposedLateFee implements ProposedComponentSettings
{
    /** @param array<string, mixed> $input `kalaka/set-late-fee`'s input */
    public function __construct(
        private LateFeeSetting $setting,
        private array $input,
    ) {
    }

    public function componentId(): string
    {
        return LateFeeCaller::ID;
    }

    public function component(): FeeComponent
    {
        return new ExtraChargeComponent(new LateFeeCaller(proposed: $this->setting));
    }

    public function save(): SettingsSave
    {
        return new SettingsSave(new SetLateFee(), $this->input);
    }
}
