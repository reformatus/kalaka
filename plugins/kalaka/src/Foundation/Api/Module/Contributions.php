<?php

declare(strict_types=1);

namespace Kalaka\Foundation\Api\Module;

use Kalaka\Forms\Api\BlockHost;
use Kalaka\Forms\Api\FieldType;
use Kalaka\Forms\Api\SlotRequirement;
use Kalaka\Extras\Api\ExtraChargeCaller;
use Kalaka\Extras\Api\ExtraChargeComponent;
use Kalaka\Extras\Api\ExtraChargeSettings;
use Kalaka\Extras\Api\SettingsExtraChargeComponent;
use Kalaka\Forms\Api\ThemeAdapter;
use Kalaka\Foundation\Api\Decision\DecisionRule;
use Kalaka\Foundation\Api\Periodic\PeriodicStep;
use Kalaka\Foundation\Api\Periodic\TimeRule;
use Kalaka\Foundation\Api\Seed\Seeder;
use Kalaka\Foundation\Api\SiteWarning\SiteWarning;
use Kalaka\Foundation\Decision\DecisionRules;
use Kalaka\Ledger\Api\Payer;
use Kalaka\Ledger\Api\PayerKind;
use Kalaka\Ledger\Api\PayerKindInput;
use Kalaka\Ledger\Api\PayerKindSource;
use Kalaka\Payments\Api\OnlineRefs;
use Kalaka\Payments\Api\PaymentProvider;
use Kalaka\Pricing\Api\ConfirmationRule;
use Kalaka\Pricing\Api\FeeComponent;
use Kalaka\Registrations\Api\RequestSource;
use Kalaka\Registrations\Api\SeatClaimSource;
use Kalaka\Pricing\Api\Retention;
use Kalaka\Pricing\Api\RetentionRule;

/** Typed extension-point methods are added together with the first module that needs each. */
final class Contributions
{
    private static ?self $current = null;

    /** @var list<Seeder> */
    private array $seeders = [];

    /** @var list<SiteWarning> */
    private array $siteWarnings = [];

    /** @var array<string, FieldType> */
    private array $fieldTypes = [];

    /** @var list<SlotRequirement> */
    private array $slotRequirements = [];

    /** @var list<ThemeAdapter> */
    private array $themeAdapters = [];

    /** @var list<BlockHost> */
    private array $blockHosts = [];

    /** @var list<PeriodicStep> */
    private array $periodicSteps = [];

    /** @var array<string, DecisionRule> by kind */
    private array $decisionRules = [];

    /** @var array<string, TimeRule> by name */
    private array $timeRules = [];

    /** @var array<string, ExtraChargeCaller> by component ID */
    private array $extraChargeCallers = [];

    /** @var list<RequestSource> */
    private array $requestSources = [];

    /** @var array<string, PaymentProvider> */
    private array $paymentProviders = [];

    /** @var array<string, FeeComponent> */
    private array $feeComponents = [];

    /** @var array<string, RetentionRule> */
    private array $retentionRules = [];

    /** @var list<SeatClaimSource> */
    private array $seatClaimSources = [];

    /** @var array<string, PayerKindSource> by payer-kind ID */
    private array $payerKindSources = [];

    /** The contributions of this request's boot; empty before the boot has finished. */
    public static function current(): self
    {
        return self::$current ?? new self();
    }

    /**
     * Called by the boot only, once every module has contributed.
     *
     * @internal
     */
    public static function record(self $contributions): void
    {
        self::$current = $contributions;
    }

    public function seeder(Seeder $seeder): void
    {
        $this->seeders[] = $seeder;
    }

    /**
     * In contribution order: core modules in boot order, then extensions.
     *
     * @return list<Seeder>
     */
    public function seeders(): array
    {
        return $this->seeders;
    }

    /** A standing condition to show as a site warning (foundation.md, "Site warnings"). */
    public function siteWarning(SiteWarning $warning): void
    {
        $this->siteWarnings[] = $warning;
    }

    /**
     * In contribution order.
     *
     * @return list<SiteWarning>
     */
    public function siteWarnings(): array
    {
        return $this->siteWarnings;
    }

    /**
     * A field type is an outside point (modules-and-extensions.md, "The extension surface"). One
     * type per block name; a second contribution for the same block fails the contributing module.
     */
    public function fieldType(FieldType $type): void
    {
        $name = $type->blockName();
        if (isset($this->fieldTypes[$name])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a block name, never output
            throw new \InvalidArgumentException('Field type already contributed for block ' . $name . '.');
        }
        $this->fieldTypes[$name] = $type;
    }

    /**
     * In contribution order.
     *
     * @return array<string, FieldType> by block name
     */
    public function fieldTypes(): array
    {
        return $this->fieldTypes;
    }

    /**
     * A requirement on an event's registration form is an outside point (modules-and-extensions.md, "The
     * extension surface"): participant field keys the form must hold (`Forms\Api\SlotRequirement`).
     */
    public function slotRequirement(SlotRequirement $requirement): void
    {
        $this->slotRequirements[] = $requirement;
    }

    /**
     * In contribution order.
     *
     * @return list<SlotRequirement>
     */
    public function slotRequirements(): array
    {
        return $this->slotRequirements;
    }

    /**
     * A theme adapter is an outside point (modules-and-extensions.md, "The extension surface"). At most
     * one applies: the first, in contribution order, that returns an adaptation for the active theme.
     */
    public function themeAdapter(ThemeAdapter $adapter): void
    {
        $this->themeAdapters[] = $adapter;
    }

    /**
     * In contribution order.
     *
     * @return list<ThemeAdapter>
     */
    public function themeAdapters(): array
    {
        return $this->themeAdapters;
    }

    /**
     * A post type other than a form whose editor may insert some of the form-only blocks (Forms'
     * `BlockGate`), e.g. the condition blocks in a mail body. Data only.
     */
    public function blockHost(BlockHost $host): void
    {
        $this->blockHosts[] = $host;
    }

    /**
     * In contribution order.
     *
     * @return list<BlockHost>
     */
    public function blockHosts(): array
    {
        return $this->blockHosts;
    }

    /**
     * Work to run at the end of every periodic run (foundation.md, "Deferred work").
     */
    public function periodicStep(PeriodicStep $step): void
    {
        $this->periodicSteps[] = $step;
    }

    /**
     * In contribution order.
     *
     * @return list<PeriodicStep>
     */
    public function periodicSteps(): array
    {
        return $this->periodicSteps;
    }

    /**
     * An extension's transition rule for one decision kind (foundation.md, "Facts, decisions and computed
     * values"): core writes the records, runs the extension's rules before money and its own after money. A kind
     * is contributed once; a malformed one fails the contributing module.
     */
    public function decisionRule(DecisionRule $rule): void
    {
        DecisionRules::assertDeclarable($rule);
        $kind = $rule->kind();
        if ($kind === ConfirmationRule::KIND) {
            // Core owns this kind; refusing it here fails the contributing module instead of the boot's
            // extension-rule collection.
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a decision kind, never output
            throw new \InvalidArgumentException('Decision kind is core\'s: ' . $kind . '.');
        }
        if (isset($this->decisionRules[$kind])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a decision kind, never output
            throw new \InvalidArgumentException('Decision kind already contributed: ' . $kind . '.');
        }
        $this->decisionRules[$kind] = $rule;
    }

    /**
     * In contribution order.
     *
     * @return list<DecisionRule>
     */
    public function decisionRules(): array
    {
        return array_values($this->decisionRules);
    }

    /**
     * Work that falls due over time on one event (foundation.md, "Deferred work"): the rule names the
     * registrations that became due in the run's window and writes nothing. Its name is `[a-z][a-z0-9_]*`,
     * unique, and appears in the error log and in a kept window; a malformed or repeated name fails the
     * contributing module.
     */
    public function timeRule(TimeRule $rule): void
    {
        $name = $rule->name();
        if (preg_match('/\A[a-z][a-z0-9_]*\z/', $name) !== 1) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a rule name, never output
            throw new \InvalidArgumentException('Invalid time rule name ' . $name . '.');
        }
        if (isset($this->timeRules[$name])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a rule name, never output
            throw new \InvalidArgumentException('Time rule already contributed: ' . $name . '.');
        }
        $this->timeRules[$name] = $rule;
    }

    /**
     * In contribution order.
     *
     * @return list<TimeRule>
     */
    public function timeRules(): array
    {
        return array_values($this->timeRules);
    }

    /**
     * A second caller of an extra charge (money.md, "Late fee"; `Extras\Api\ExtraChargeCaller`): Extras
     * registers one fee component under the caller's ID, with the charge's amount, label, payer and `shareable`
     * rule, so its lines are `<caller id>:<charge key>` and the blocked-money check follows it as any component.
     * The caller's ID is the component's (`[a-z][a-z0-9_]*`, unique); a malformed or repeated one fails the
     * contributing module.
     */
    public function extraChargeCaller(ExtraChargeCaller $caller): void
    {
        $id = $caller->id();
        if (preg_match('/\A[a-z][a-z0-9_]{0,49}\z/', $id) !== 1) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a caller ID, never output
            throw new \InvalidArgumentException('Invalid extra charge caller ID ' . $id . '.');
        }
        if (isset($this->extraChargeCallers[$id])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a caller ID, never output
            throw new \InvalidArgumentException('Extra charge caller already contributed: ' . $id . '.');
        }
        $this->extraChargeCallers[$id] = $caller;
        // The component is registered in the same contribution: the composition and the blocked check see it
        // from the first evaluation on (a component ID that repeats another's refuses the module).
        $component = new ExtraChargeComponent($caller);
        $this->feeComponent($caller instanceof ExtraChargeSettings
            ? new SettingsExtraChargeComponent($component, $caller)
            : $component);
    }

    /**
     * In contribution order.
     *
     * @return list<ExtraChargeCaller>
     */
    public function extraChargeCallers(): array
    {
        return array_values($this->extraChargeCallers);
    }

    /**
     * Where requests come from: an inside point (modules-and-extensions.md, "The extension surface"). A module
     * that has requests to answer (support offers, aid) says which a registration has and writes the answer to
     * its own field.
     */
    public function requestSource(RequestSource $source): void
    {
        $this->requestSources[] = $source;
    }

    /**
     * In contribution order.
     *
     * @return list<RequestSource>
     */
    public function requestSources(): array
    {
        return $this->requestSources;
    }

    /**
     * A payment provider is an outside point, the payments port (money.md, "Payments"). Which one a site uses is
     * `Payments\Api\PaymentProviders::active()`: the first contributed. One ID per provider; a second
     * contribution with the same ID fails the contributing module.
     */
    public function paymentProvider(PaymentProvider $provider): void
    {
        $id = $provider->id();
        if (preg_match(OnlineRefs::PROVIDER_PATTERN, $id) !== 1 || isset($this->paymentProviders[$id])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a provider ID, never output
            throw new \InvalidArgumentException('Payment provider ID invalid or already contributed: ' . $id . '.');
        }
        $this->paymentProviders[$id] = $provider;
    }

    /**
     * In contribution order.
     *
     * @return list<PaymentProvider>
     */
    public function paymentProviders(): array
    {
        return array_values($this->paymentProviders);
    }

    /**
     * A fee component is an inside point (modules-and-extensions.md, "The extension surface"; money.md,
     * "Materializer"). Its ID is `[a-z][a-z0-9_]*`, at most 50 characters, and unique: a malformed or repeated
     * ID fails the contributing module (Pricing refuses one that is core's own).
     */
    public function feeComponent(FeeComponent $component): void
    {
        $id = $component->id();
        // `retention` is core's own line key (money.md, "Withdrawal, removal and substitution").
        if ($id === 'retention' || preg_match('/\A[a-z][a-z0-9_]{0,49}\z/', $id) !== 1) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a component ID, never output
            throw new \InvalidArgumentException('Invalid fee component ID ' . $id . '.');
        }
        if (isset($this->feeComponents[$id])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a component ID, never output
            throw new \InvalidArgumentException('Fee component already contributed: ' . $id . '.');
        }
        $this->feeComponents[$id] = $component;
    }

    /**
     * A retention rule is an inside point (modules-and-extensions.md, "The extension surface"). Its ID is
     * `[a-z][a-z0-9_]*`, at most 20 characters, and unique: a malformed or repeated ID fails the contributing
     * module; core's own two IDs are refused here too.
     */
    public function retentionRule(RetentionRule $rule): void
    {
        $id = $rule->id();
        if (in_array($id, Retention::CORE_RULES, true) || preg_match('/\A[a-z][a-z0-9_]{0,19}\z/', $id) !== 1) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a rule ID, never output
            throw new \InvalidArgumentException('Invalid retention rule ID ' . $id . '.');
        }
        if (isset($this->retentionRules[$id])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a rule ID, never output
            throw new \InvalidArgumentException('Retention rule already contributed: ' . $id . '.');
        }
        $this->retentionRules[$id] = $rule;
    }

    /**
     * In contribution order.
     *
     * @return list<RetentionRule>
     */
    public function retentionRules(): array
    {
        return array_values($this->retentionRules);
    }

    /**
     * In contribution order.
     *
     * @return list<FeeComponent>
     */
    public function feeComponents(): array
    {
        return array_values($this->feeComponents);
    }

    /**
     * Where a registration submit's seat claims come from, by the answers (`Registrations\Api\SeatClaimSource`). Data
     * only: the source locks and writes nothing, the submit's use case takes the seats.
     */
    public function seatClaimSource(SeatClaimSource $source): void
    {
        $this->seatClaimSources[] = $source;
    }

    /**
     * In contribution order.
     *
     * @return list<SeatClaimSource>
     */
    public function seatClaimSources(): array
    {
        return $this->seatClaimSources;
    }

    /**
     * A payer kind is declared (modules-and-extensions.md, "The extension surface"; money.md, "Ledger"): the source
     * gives its kind, an ID of the form `Payer::isValid()` and a Hungarian label, and says per event whether it
     * applies there (`PayerKindSource::appliesTo()`, a plain read of the module's own setting that runs inside the
     * record use cases, in the admin detail read and in the participant status read, fires no hooks and writes
     * nothing; a throw rolls the use case back, and in the two reads it is contained: the kind is treated as not
     * applying and logged); the source runs no other code. The participant is core's and cannot be declared again; a
     * repeated ID fails the contributing module. [UNAPPROVED N149, N366]
     */
    public function payerKindSource(PayerKindSource $source): void
    {
        $kind = $source->kind();
        if (!Payer::isValid($kind->id) || $kind->id === Payer::PARTICIPANT || $kind->label === '') {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a payer-kind ID, never output
            throw new \InvalidArgumentException('Invalid payer kind ' . $kind->id . '.');
        }
        if (isset($this->payerKindSources[$kind->id])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a payer-kind ID, never output
            throw new \InvalidArgumentException('Payer kind already contributed: ' . $kind->id . '.');
        }
        $this->payerKindSources[$kind->id] = $source;
    }

    /**
     * Every contributed payer-kind source, in contribution order.
     *
     * @return list<PayerKindSource>
     */
    public function payerKindSources(): array
    {
        return array_values($this->payerKindSources);
    }
}
