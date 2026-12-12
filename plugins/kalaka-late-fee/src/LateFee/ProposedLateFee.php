<?php

declare(strict_types=1);

namespace Kalaka\LateFee;

use Kalaka\Extras\Api\ExtraChargeComponent;
use Kalaka\Pricing\Api\FeeComponent;
use Kalaka\Pricing\Api\ProposedComponentSettings;
use Kalaka\Pricing\Api\SettingsSave;

/**
 * Proposed late fee settings for an event, for a money settings preview and apply (`LateFee::propose()`). Its
 * component composes the caller in preview mode: the charge it points at is counted when the judgement would be
 * `late` now, so the preview shows every fee that appears or goes before anything is written.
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
        return new ExtraChargeComponent(new LateFeeCaller(proposed: $this->setting, preview: true));
    }

    public function save(): SettingsSave
    {
        return new SettingsSave(new SetLateFee(), $this->input);
    }
}
