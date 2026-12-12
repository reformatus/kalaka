<?php

declare(strict_types=1);

namespace Kalaka\Extras\Api;

use Kalaka\Extras\Api\Extras;
use Kalaka\Extras\CallerCharges;
use Kalaka\Foundation\Api\Error\InvalidInput;
use Kalaka\Foundation\Api\Module\Contributions;
use Kalaka\Foundation\Api\Money\Currency;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Pricing\Api\ConfigurableFeeComponent;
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
 * One extra-charge caller as its own fee component (money.md, "Late fee"; D7, D10): the components Extras
 * registers for every `Contributions::extraChargeCaller()`, under the caller's id, so its line is
 * `<caller id>:<charge key>` and the blocked-money check follows the caller's id with no change. The charge is
 * the event's own: its amount, label and payer are read as they are now, and its `shareable` amount joins the
 * congregation share's base by the same rule as the extras lines. The charge is counted once: a form field that
 * calls it wins and this component adds nothing (the precedence `CallerCharges::owners()` holds). A caller with
 * settings carries them through `Pricing\Api\ConfigurableFeeComponent`, delegated to `ExtraChargeSettings`.
 */
final class ExtraChargeComponent implements
    ConfigurableFeeComponent,
    NamedFeeComponent,
    OwesShareable,
    PreviewableFeeComponent
{
    /** @param ?list<Charge> $proposedCharges the charges a preview composes with, in place of the stored ones */
    public function __construct(
        private readonly ExtraChargeCaller $caller,
        private readonly ?array $proposedCharges = null,
    ) {
    }

    /**
     * The preview's apply-time version: the caller answers as the apply's re-evaluation will, and the charges
     * are the proposed list (so an amount, payer or `shareable` flag the file changes is the one the apply
     * saves). The proposed component list is where the extras component tells its charges.
     *
     * @param list<\Kalaka\Pricing\Api\FeeComponent> $components
     */
    public function forPreview(int $eventId, array $components): \Kalaka\Pricing\Api\FeeComponent
    {
        $caller = $this->caller instanceof ExtraChargePreviewCaller
            ? $this->caller->previewCaller($components)
            : $this->caller;
        $charges = null;
        foreach ($components as $component) {
            if ($component->id() === \Kalaka\Extras\ExtrasComponent::ID && $component instanceof ProvidesCharges) {
                $charges = $component->charges($eventId);
                break;
            }
        }

        return new self($caller, $charges);
    }

    public function id(): string
    {
        return $this->caller->id();
    }

    public function stage(): FeeStage
    {
        return FeeStage::Extras;
    }

    public function targets(FeeComponentInput $input): FeeTargets
    {
        $items = [];
        foreach ($this->keptLines($input->facts) as $key => [$line, , $payer]) {
            $items[$key] = [$payer => $line];
        }

        return $items === [] ? FeeTargets::none() : FeeTargets::ofItems($items);
    }

    /**
     * What the registration owes for the caller's charges marked `shareable`, by the same rule as the lines
     * (money.md, "Congregation share").
     */
    public function shareableOwed(RegistrationFacts $facts, Currency $currency): Money
    {
        $owed = Money::zero($currency);
        foreach ($this->keptLines($facts) as [$line, $shareable]) {
            if ($shareable) {
                $owed = $owed->plus($line);
            }
        }

        return $owed;
    }

    /**
     * @param list<?string> $items
     * @return array<string, LineName>
     */
    public function lineNames(RegistrationKey $registration, array $items): array
    {
        $asked = array_map(static fn (?string $item): string => (string) $item, $items);
        $names = [];
        // Any charge of the event that is asked for, not only the one pointed at now: a line written before the
        // caller was switched off or re-pointed keeps its label.
        foreach ($this->chargesOf($registration->eventId) as $key => $charge) {
            if (in_array($key, $asked, true)) {
                $names[$key] = new LineName(LineName::COMPONENT, $charge->label);
            }
        }

        return $names;
    }

    public function settingsToArray(int $eventId): array
    {
        return $this->caller instanceof ExtraChargeSettings
            ? $this->caller->settingsToArray($eventId)
            : [];
    }

    public function settingsFromArray(int $eventId, array $settings): ProposedComponentSettings
    {
        if (!$this->caller instanceof ExtraChargeSettings) {
            throw new InvalidInput();
        }

        return $this->caller->settingsFromArray($eventId, $settings);
    }

    /**
     * The caller's lines, keyed by charge key, with whether each is shareable and its payer: only the charges
     * this caller owns, read as they are now.
     *
     * @return array<string, array{0: Money, 1: bool, 2: string}>
     */
    private function keptLines(RegistrationFacts $facts): array
    {
        $charges = $this->chargesOf($facts->registration->eventId);
        $lines = [];
        foreach ($this->ownedKeys($facts->registration->eventId, $facts) as $key) {
            $charge = $charges[$key] ?? null;
            if ($charge === null) {
                continue;
            }
            $lines[$key] = [$charge->amount, $charge->shareable, $charge->payer];
        }

        return $lines;
    }

    /**
     * The keys this caller owns for the facts: the first caller's in contribution order, no key a form calls.
     *
     * @return list<string>
     */
    private function ownedKeys(int $eventId, RegistrationFacts $facts): array
    {
        $owners = CallerCharges::owners($facts, $this->callersWithProposed());
        $mine = [];
        foreach ($owners as $key => $owner) {
            if ($owner === $this->caller->id()) {
                $mine[] = $key;
            }
        }

        return $mine;
    }

    /**
     * The registered callers with this component's caller in place of the one under its ID: a preview composes
     * its proposed caller, so the ownership is judged with the proposed settings.
     *
     * @return list<ExtraChargeCaller>
     */
    private function callersWithProposed(): array
    {
        $callers = [];
        $found = false;
        foreach (Contributions::current()->extraChargeCallers() as $registered) {
            if ($registered->id() === $this->caller->id()) {
                $callers[] = $this->caller;
                $found = true;
            } else {
                $callers[] = $registered;
            }
        }
        if (!$found) {
            $callers[] = $this->caller;
        }

        return $callers;
    }

    /** @return array<string, Charge> by key, the proposed ones in a preview */
    private function chargesOf(int $eventId): array
    {
        $charges = [];
        foreach ($this->proposedCharges ?? (new Extras())->charges($eventId) as $charge) {
            $charges[$charge->key] = $charge;
        }

        return $charges;
    }
}
