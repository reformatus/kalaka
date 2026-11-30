<?php

declare(strict_types=1);

namespace Kalaka\PriceLadder;

use Kalaka\Forms\Api\Value;
use Kalaka\Foundation\Api\Error\InvalidInput;
use Kalaka\Ledger\Api\Payer;
use Kalaka\PriceLadder\Api\PriceLadder;
use Kalaka\PriceLadder\Api\Tier;
use Kalaka\Pricing\Api\ConfigurableFeeComponent;
use Kalaka\Pricing\Api\FeeComponentInput;
use Kalaka\Pricing\Api\FeeStage;
use Kalaka\Pricing\Api\FeeTargets;
use Kalaka\Pricing\Api\LineName;
use Kalaka\Pricing\Api\NamedFeeComponent;
use Kalaka\Pricing\Api\PlainAmount;
use Kalaka\Pricing\Api\ProposedComponentSettings;
use Kalaka\Pricing\Api\ProvidesBase;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\Registrations;

/**
 * The price ladder's fee component, at the tier stage: the chosen tier's current amount, owed by the
 * participant (`TierSelection`: the tier chosen in `price_tier`; no answer, or a tier no longer in the ladder,
 * refuses). An event with tiers has its base from the ladder (`providesBase()`), so core's fixed price is not
 * charged. It puts the applied tier into the facts of the later stages as the
 * computed value `price_tier.applied`, never stored. It reads the ladder as it is now (no tariff snapshot), or
 * the proposed tiers in a preview. The ladder sets only the base price; who pays how much of it is decided by
 * the registrant's answers (the share extension, S29), never by the tier. It names its one line
 * (`NamedFeeComponent`): the chosen tier's own label, from the registration's current `price_tier` value.
 */
final class PriceLadderComponent implements ProvidesBase, ConfigurableFeeComponent, NamedFeeComponent
{
    public const ID = 'price_ladder';

    /** The declarer the ladder's participant field stores (`declared_by`): the module's ID. */
    public const DECLARER = 'price_ladder';

    /** The participant field the ladder declares, a choice of its tiers (the owner's ruling 2026-11-19). */
    public const FIELD = 'price_tier';

    /** The field's title, the declarer's text. */
    public const FIELD_TITLE = 'Díjkategória';

    /** The computed value of the applied tier, for the later stages. */
    public const APPLIED = 'price_tier.applied';

    /** @param list<Tier>|null $proposed the tiers to compose with instead of the stored ones (a preview) */
    public function __construct(
        private readonly TierRepository $tiers = new TierRepository(),
        private readonly TierSelection $selection = new TierSelection(),
        private readonly ?array $proposed = null,
        private readonly Registrations $registrations = new Registrations(),
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function stage(): FeeStage
    {
        return FeeStage::Tier;
    }

    public function providesBase(int $eventId): bool
    {
        return $this->tiersOf($eventId) !== [];
    }

    public function targets(FeeComponentInput $input): FeeTargets
    {
        $tiers = $this->tiersOf($input->registration->eventId);
        if ($tiers === []) {
            return FeeTargets::none();
        }
        $tier = $this->selection->select($tiers, self::chosen($input));
        $computed = [self::APPLIED => Value::choice([$tier->key], $tier->label)];

        return new FeeTargets(
            $tier->amount->isPositive() ? [Payer::PARTICIPANT => $tier->amount] : [],
            computed: $computed
        );
    }

    /**
     * The tier-stage line is named by the tier the registration currently has in `price_tier` (money.md,
     * "Ledger": a charge line stores no name; the table asks the component). The name comes from the current
     * answer, never from the line, so a changed tier choice relabels the earlier tier lines too. No answer, or one
     * whose tier is no longer in the ladder, names nothing, so the line keeps its unnamed words („Részvételi díj”
     * on the status page, „Díj” in the admin). [UNAPPROVED N1762]
     *
     * @param list<?string> $items
     * @return array<array-key, LineName>
     */
    public function lineNames(RegistrationKey $registration, array $items): array
    {
        if (!in_array(null, $items, true) && !in_array('', $items, true)) {
            return [];
        }
        $chosen = $this->registrations->values($registration)[self::FIELD] ?? null;
        foreach ($this->tiersOf($registration->eventId) as $tier) {
            if ($tier->key === $chosen) {
                return ['' => new LineName(LineName::COMPONENT, $tier->label)];
            }
        }

        return [];
    }

    public function settingsToArray(int $eventId): array
    {
        $tiers = [];
        foreach ((new PriceLadder())->tiers($eventId) as $tier) {
            $item = ['key' => $tier->key, 'label' => $tier->label, 'amount' => PlainAmount::of($tier->amount)];
            $tiers[] = $tier->limit === null ? $item : $item + ['limit' => $tier->limit];
        }

        return ['tiers' => $tiers];
    }

    public function settingsFromArray(int $eventId, array $settings): ProposedComponentSettings
    {
        $tiers = $settings['tiers'] ?? null;
        if (array_keys($settings) !== ['tiers'] || !is_array($tiers) || !array_is_list($tiers)) {
            throw new InvalidInput();
        }

        return (new PriceLadder())->propose($eventId, $tiers);
    }

    /** The tier the registration chose in `price_tier`, or null: no answer, or no such field yet. */
    private static function chosen(FeeComponentInput $input): ?string
    {
        if (!$input->facts->has(self::FIELD)) {
            return null;
        }
        $data = $input->facts->get(self::FIELD)->data;

        return is_array($data) && $data !== [] ? $data[0] : null;
    }

    /** @return list<Tier> */
    private function tiersOf(int $eventId): array
    {
        return $this->proposed ?? array_map(
            static fn (TierRecord $record): Tier => $record->tier(),
            $this->tiers->forEvent($eventId)
        );
    }
}
