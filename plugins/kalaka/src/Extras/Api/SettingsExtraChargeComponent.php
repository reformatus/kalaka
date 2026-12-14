<?php

declare(strict_types=1);

namespace Kalaka\Extras\Api;

use Kalaka\Foundation\Api\Money\Currency;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Pricing\Api\ConfigurableFeeComponent;
use Kalaka\Pricing\Api\FeeComponent;
use Kalaka\Pricing\Api\FeeComponentInput;
use Kalaka\Pricing\Api\FeeStage;
use Kalaka\Pricing\Api\FeeTargets;
use Kalaka\Pricing\Api\LineName;
use Kalaka\Pricing\Api\NamedFeeComponent;
use Kalaka\Pricing\Api\OwesShareable;
use Kalaka\Pricing\Api\PreviewableFeeComponent;
use Kalaka\Pricing\Api\ProposedComponentSettings;
use Kalaka\Registrations\Api\RegistrationFacts;
use Kalaka\Registrations\Api\RegistrationKey;

/**
 * A caller's component when the caller has settings: the wrapper `ExtraChargeComponent` plus the money settings
 * document's read and write of them. A caller without settings gets the plain component and therefore never
 * appears in the file, so `show`'s output reads back unchanged (`SettingsDocument`).
 */
final class SettingsExtraChargeComponent implements
    ConfigurableFeeComponent,
    NamedFeeComponent,
    OwesShareable,
    PreviewableFeeComponent
{
    public function __construct(
        private readonly ExtraChargeComponent $component,
        private readonly ExtraChargeSettings $settings,
    ) {
    }

    public function id(): string
    {
        return $this->component->id();
    }

    public function stage(): FeeStage
    {
        return $this->component->stage();
    }

    public function targets(FeeComponentInput $input): FeeTargets
    {
        return $this->component->targets($input);
    }

    public function shareableOwed(RegistrationFacts $facts, Currency $currency): Money
    {
        return $this->component->shareableOwed($facts, $currency);
    }

    /** @param list<?string> $items */
    public function lineNames(RegistrationKey $registration, array $items): array
    {
        return $this->component->lineNames($registration, $items);
    }

    /** @param list<FeeComponent> $components */
    public function forPreview(int $eventId, array $components): FeeComponent
    {
        return $this->component->forPreview($eventId, $components);
    }

    public function settingsToArray(int $eventId): array
    {
        return $this->settings->settingsToArray($eventId);
    }

    public function settingsFromArray(int $eventId, array $settings): ProposedComponentSettings
    {
        return $this->settings->settingsFromArray($eventId, $settings);
    }
}
