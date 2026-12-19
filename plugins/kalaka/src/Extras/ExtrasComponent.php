<?php

declare(strict_types=1);

namespace Kalaka\Extras;

use Kalaka\Extras\Api\Charge;
use Kalaka\Extras\Api\Extras;
use Kalaka\Extras\Api\ProvidesCharges;
use Kalaka\Extras\Charges\ChargeRecord;
use Kalaka\Extras\Charges\ChargeRepository;
use Kalaka\Foundation\Api\Error\InvalidInput;
use Kalaka\Foundation\Api\Error\SystemFailure;
use Kalaka\Foundation\Api\Money\Currency;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Pricing\Api\ConfigurableFeeComponent;
use Kalaka\Pricing\Api\FeeComponentInput;
use Kalaka\Pricing\Api\FeeStage;
use Kalaka\Pricing\Api\FeeTargets;
use Kalaka\Pricing\Api\LineName;
use Kalaka\Pricing\Api\NamedFeeComponent;
use Kalaka\Pricing\Api\NamesPayers;
use Kalaka\Pricing\Api\OwesShareable;
use Kalaka\Pricing\Api\PlainAmount;
use Kalaka\Pricing\Api\ProposedComponentSettings;
use Kalaka\Registrations\Api\RegistrationFacts;
use Kalaka\Registrations\Api\RegistrationKey;

/**
 * The extra charges' fee component, at the extras stage. A charge is linked by key: the participant field whose
 * key equals the charge's key calls it, by the field's type: a consent counts the amount once (a `1`), a number
 * field whose stored decimals are 0 counts it a positive whole `n` times, and every other type charges
 * nobody. Each charge is its own ledger line, `extras:<charge key>` (one item per charge,
 * `FeeTargets::ofItems()`), on the fixed payer the charge names (the participant unless set), or — a charge
 * with a payer question — on the payer its answer names; a called charge whose payer answer is empty or no
 * declared option owes nothing on nobody, with no warning. Named by the
 * charge's label (`NamedFeeComponent`). A charge has no condition of its
 * own; anything else (no field with
 * the key, empty, 0, negative, a field that allows decimals) charges nothing, with no warning. It reads only the
 * registration's facts and its own current settings, or the proposed ones in a preview. Support composes earlier
 * and never covers a charge. The congregation share composes earlier too and takes into its base what the
 * registration owes for the charges marked `shareable` (`shareableOwed()`, by the same rule as the lines); such a
 * charge is the participant's, and its line stays theirs: a charge with a payer question is never shareable.
 */
final class ExtrasComponent implements
    ConfigurableFeeComponent,
    NamedFeeComponent,
    OwesShareable,
    NamesPayers,
    ProvidesCharges
{
    public const ID = 'extras';

    /** @param list<Charge>|null $proposed the charges to compose with instead of the stored ones (a preview) */
    public function __construct(
        private readonly ChargeRepository $charges = new ChargeRepository(),
        private readonly ?array $proposed = null,
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function stage(): FeeStage
    {
        return FeeStage::Extras;
    }

    public function targets(FeeComponentInput $input): FeeTargets
    {
        $items = [];
        foreach ($this->keptLines($input->facts, $input->currency) as $key => [$line, , $payer]) {
            $items[$key] = [$payer => $line];
        }

        return $items === [] ? FeeTargets::none() : FeeTargets::ofItems($items);
    }

    /**
     * The payer-kind IDs the charges name: the stored ones now, or the proposed ones in a preview
     * (`Pricing\Api\MoneySettings` asks before a save, so a payer kind a charge names is judged against the
     * proposed settings).
     *
     * @return list<string>
     */
    public function namedPayers(int $eventId): array
    {
        $payers = [];
        foreach ($this->chargesOf($eventId) as $charge) {
            if ($charge->payerField !== null) {
                foreach ($charge->payerField->options as $option) {
                    $payers[$option->payer] = true;
                }
                continue;
            }
            $payers[$charge->payer] = true;
        }

        return array_map('strval', array_keys($payers));
    }

    /**
     * What the registration owes for the charges marked `shareable`: their lines by the same rule as `targets()`,
     * so a consent counts once, a whole number n times, and nothing owed adds nothing. In the event's currency.
     */
    public function shareableOwed(RegistrationFacts $facts, Currency $currency): Money
    {
        $owed = Money::zero($currency);
        foreach ($this->keptLines($facts, $currency) as [$line, $shareable]) {
            if ($shareable) {
                // The pass keeps only what its running total holds, and every line is positive, so a subset fits.
                $owed = $owed->plus($line);
            }
        }

        return $owed;
    }

    /**
     * The lines both reads use, keyed by the charge's key, with whether the charge is shareable and its payer:
     * each charge that is called and whose amount the running total holds. A charge whose sum Money cannot hold
     * is dropped here, never the component (`FeeTargets::ofItems()` would otherwise fail it), so `targets()` and
     * `shareableOwed()` never disagree about a line.
     *
     * @return array<string, array{0: Money, 1: bool, 2: string}> charge key => its line, whether it is
     *     shareable and its payer-kind ID
     */
    private function keptLines(RegistrationFacts $facts, Currency $currency): array
    {
        $lines = [];
        $total = Money::zero($currency);
        foreach ($this->chargesOf($facts->registration->eventId) as $charge) {
            $line = self::line($facts, $charge, $currency);
            $payer = $line === null ? null : self::payerOf($facts, $charge);
            if ($line === null || $payer === null) {
                continue;
            }
            try {
                $total = $total->plus($line);
            } catch (SystemFailure) {
                continue;
            }
            $lines[$charge->key] = [$line, $charge->shareable, $payer];
        }

        return $lines;
    }

    /**
     * Each asked charge's label, read by event the way the lines are (`chargesOf()`, the proposed ones in a
     * preview): a removed charge's lines carry no name, as before.
     *
     * @param list<?string> $items
     * @return array<string, LineName>
     */
    public function lineNames(RegistrationKey $registration, array $items): array
    {
        $asked = array_map(static fn (?string $item): string => (string) $item, $items);
        $names = [];
        foreach ($this->chargesOf($registration->eventId) as $charge) {
            if (in_array($charge->key, $asked, true)) {
                $names[$charge->key] = new LineName(LineName::COMPONENT, $charge->label);
            }
        }

        return $names;
    }

    public function settingsToArray(int $eventId): array
    {
        $charges = [];
        foreach ((new Extras())->charges($eventId) as $charge) {
            $item = [
                'key' => $charge->key,
                'label' => $charge->label,
                'amount' => PlainAmount::of($charge->amount),
                'type' => $charge->type,
                'shareable' => $charge->shareable,
                'payer' => $charge->payer,
            ];
            if ($charge->payerField !== null) {
                $item['payer_field'] = [
                    'key' => $charge->payerField->key,
                    'label' => $charge->payerField->label,
                    'options' => array_map(
                        static fn ($option): array => [
                            'value' => $option->value,
                            'label' => $option->label,
                            'payer' => $option->payer,
                        ],
                        $charge->payerField->options
                    ),
                ];
            }
            $charges[] = $item;
        }

        return ['charges' => $charges];
    }

    public function settingsFromArray(int $eventId, array $settings): ProposedComponentSettings
    {
        $charges = $settings['charges'] ?? null;
        if (array_keys($settings) !== ['charges'] || !is_array($charges) || !array_is_list($charges)) {
            throw new InvalidInput();
        }

        return (new Extras())->propose($eventId, $charges);
    }

    /**
     * The event's charges in order: the proposed ones in a preview, the stored ones otherwise.
     *
     * @return list<Charge>
     */
    public function charges(int $eventId): array
    {
        return $this->chargesOf($eventId);
    }

    /**
     * The event's charges in order: the proposed ones in a preview, the stored ones otherwise.
     *
     * @return list<Charge>
     */
    private function chargesOf(int $eventId): array
    {
        return $this->proposed ?? array_map(
            static fn (ChargeRecord $record): Charge => $record->charge(),
            $this->charges->forEvent($eventId)
        );
    }

    /**
     * The charge's line, or nothing owed: no call, an amount times an answer or a sum Money cannot hold (the
     * evaluation never throws on a user's answer).
     */
    private static function line(RegistrationFacts $facts, Charge $charge, Currency $currency): ?Money
    {
        $quantity = self::quantity($facts, $charge->key);
        if ($quantity <= 0) {
            return null;
        }
        try {
            return $charge->amount->times($quantity);
        } catch (SystemFailure) {
            return null;
        }
    }

    /**
     * Whether the form calls the charge with that key: its field holds a positive answer (the rule `quantity()`
     * uses). A caller steps aside for a form that calls the same charge (money.md, "Late fee": counted once).
     */
    public static function calledByForm(RegistrationFacts $facts, string $key): bool
    {
        return self::quantity($facts, $key) > 0;
    }

    /**
     * The payer a called charge's line lands on: the fixed payer of a charge without a payer question, or the
     * payer the payer answer names — nothing when the charge has a payer question and the answer is empty or
     * no declared option (such a charge owes nothing on nobody).
     */
    private static function payerOf(RegistrationFacts $facts, Charge $charge): ?string
    {
        if ($charge->payerField === null) {
            return $charge->payer;
        }
        try {
            $value = $facts->get($charge->payerField->key);
        } catch (SystemFailure) {
            return null;
        }
        // A choice fact's data is the list of chosen values; the payer question takes one answer.
        $data = $value->data;
        $answer = is_string($data) ? $data : null;
        if (is_array($data) && count($data) === 1) {
            $answer = reset($data) ?: null;
        }
        if ($answer === null) {
            return null;
        }

        return $charge->payerField->payerFor($answer);
    }

    /**
     * The answer's whole value, by the field's type: `1` for a ticked consent, a positive whole number for a
     * number field whose stored decimals are 0 (N13), and nothing for every other type, a number field that
     * allows decimals, or a key no field declares.
     */
    private static function quantity(RegistrationFacts $facts, string $key): int
    {
        $kind = $facts->fieldKind($key);
        if ($kind === null) {
            return 0;
        }
        try {
            $value = $facts->get($key);
        } catch (SystemFailure) {
            return 0;
        }
        if (!is_string($value->data)) {
            return 0;
        }
        if ($kind->isConsent()) {
            return $value->data === '1' ? 1 : 0;
        }
        if (!$kind->isNumber() || $kind->decimals !== 0 || preg_match('/\A[0-9]+\z/', $value->data) !== 1) {
            return 0;
        }

        return (int) $value->data;
    }
}
