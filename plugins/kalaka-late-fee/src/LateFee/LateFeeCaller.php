<?php

declare(strict_types=1);

namespace Kalaka\LateFee;

use Kalaka\Extras\Api\ExtraChargePreviewCaller;
use Kalaka\Extras\Api\ExtraChargeSettings;
use Kalaka\Foundation\Api\Audit\Subject;
use Kalaka\Foundation\Api\Decision\Decision;
use Kalaka\Foundation\Api\Decision\DecisionInput;
use Kalaka\Foundation\Api\Decision\Decisions;
use Kalaka\Pricing\Api\FeeComponent;
use Kalaka\Pricing\Api\ProposedComponentSettings;
use Kalaka\Registrations\Api\RegistrationFacts;

/**
 * The late fee as a second caller of the event's pointed extra charge (D7, D10): it returns the charge's key
 * exactly while the registration reads `late`, so Extras composes the charge under the id `late_fee`
 * (`late_fee:<charge key>`). It points at nothing while the setting is off; a preview caller instead runs
 * the rule's `decide()` as the apply will, so a money settings preview shows the fees that would appear or go. It
 * writes nothing.
 */
final class LateFeeCaller implements ExtraChargeSettings, ExtraChargePreviewCaller
{
    /** The fee component's ID and the `late_fee:<charge key>` line's source prefix. */
    public const ID = 'late_fee';

    /**
     * @param ?list<FeeComponent> $components the money settings preview's proposed components, which its dry
     *     run judges with
     */
    public function __construct(
        private readonly ?LateFeeSetting $proposed = null,
        private readonly LateFeeSettingsRepository $settings = new LateFeeSettingsRepository(),
        private readonly bool $preview = false,
        private readonly Decisions $decisions = new Decisions(),
        private readonly ?array $components = null,
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function calledKeys(RegistrationFacts $facts): array
    {
        $setting = $this->settingOf($facts->registration->eventId);
        if ($setting === null || $setting->chargeKey === null) {
            return [];
        }
        if ($this->preview) {
            return $this->judgesLate($facts, $setting) ? [$setting->chargeKey] : [];
        }
        $current = $this->decisions->currentOf($facts->registration)[LateFeeRule::KIND] ?? null;

        return $current !== null && $current->state === LateFeeRule::LATE ? [$setting->chargeKey] : [];
    }

    /**
     * @param list<FeeComponent> $components
     */
    public function previewCaller(array $components): ExtraChargePreviewCaller
    {
        return new self(
            $this->proposed,
            $this->settings,
            true,
            $this->decisions,
            $components
        );
    }

    public function pointedKeys(int $eventId): array
    {
        $setting = $this->settingOf($eventId);

        return $setting === null || $setting->chargeKey === null ? [] : [$setting->chargeKey];
    }

    public function settingsToArray(int $eventId): array
    {
        $setting = $this->settingOf($eventId);

        return [
            'charge' => $setting?->chargeKey,
            'tiers' => $setting?->tiers,
        ];
    }

    public function settingsFromArray(int $eventId, array $settings): ProposedComponentSettings
    {
        return (new Api\LateFee())->propose($eventId, $settings);
    }

    private function settingOf(int $eventId): ?LateFeeSetting
    {
        return $this->proposed ?? $this->settings->find($eventId)?->setting();
    }

    /**
     * The preview's dry run: the rule's own `decide()` with the current decisions, `settingsApplied: true` and
     * the proposed setting and components injected, exactly as the apply re-evaluates. It charges iff the state
     * it reaches is `late`; nothing is written.
     */
    private function judgesLate(RegistrationFacts $facts, LateFeeSetting $setting): bool
    {
        $now = LateFeeJudgement::nowOf($facts);
        $current = $this->decisions->currentOf($facts->registration);
        $decisions = [];
        foreach ($current as $kind => $decision) {
            $decisions[$kind] = new Decision(
                $decision->kind,
                $decision->state,
                $decision->effectiveAt,
                $decision->recordedAt ?? $now,
                $decision->cause ?? Subject::registration($facts->registration),
            );
        }
        $input = new DecisionInput($facts->registration, $now, $decisions, true);
        $transitions = (new LateFeeRule(
            proposedSetting: $setting,
            components: $this->components,
        ))->decide($input);
        $state = $transitions === []
            ? ($decisions[LateFeeRule::KIND]->state ?? null)
            : $transitions[count($transitions) - 1]->state;

        return $state === LateFeeRule::LATE;
    }
}
