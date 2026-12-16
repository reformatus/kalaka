<?php

declare(strict_types=1);

namespace Kalaka\Pricing\Api;

use Kalaka\Foundation\Api\Money\Currency;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Registrations\Api\RegistrationFacts;

/**
 * What the fee composition says a registration owes now (money.md, "Materializer"): per component and payer,
 * from the event's current settings and the registration's facts. A value only; nothing is written.
 */
final readonly class ComposedFee
{
    /**
     * @param array<string, array<string, Money>> $byComponent line source key (a component's ID, or `<ID>:<item>`)
     *                                                         → payer → amount owed
     * @param list<string> $dependsOnAnswer the payers whose target an unanswered request (a selected offer, an aid
     *     request) moves (a draft's read only; S75); nothing shows it now: the preview notes the lines
     *     (`$linesDependOnAnswer`), and the composition itself is as granted
     * @param list<string> $linesDependOnAnswer the sources (`byComponent`'s keys) whose amount for any payer an
     *     unanswered request (a selected offer, an aid request) moves (a draft's read only; S75): the price preview
     *     notes those lines, and the composition itself is as granted. [UNAPPROVED N1757]
     * @param list<FeeComponent> $components the components the fee was composed from (a decision that reuses a
     *     confirmation check reads its thresholds); empty means the registered ones
     */
    public function __construct(
        public RegistrationFacts $facts,
        public Currency $currency,
        public array $byComponent,
        /** @var array<string, FeeStage> component ID → its stage, for `totalBefore()` */
        public array $stages = [],
        public array $dependsOnAnswer = [],
        public array $linesDependOnAnswer = [],
        public array $components = [],
    ) {
    }

    /**
     * What the payer owes from the components of the stages before the given one, in composition order: the
     * "part" a later stage's component sees as its earlier-stage total. Zero when the payer owes nothing there.
     * A read of the composition; no component, line or ledger is touched.
     */
    public function totalBefore(FeeStage $stage, string $payer): Money
    {
        $total = Money::zero($this->currency);
        $order = array_flip(array_map(static fn (FeeStage $s): string => $s->value, FeeStage::cases()));
        foreach ($this->byComponent as $source => $owed) {
            $own = $this->stages[explode(':', $source)[0]] ?? null;
            if ($own === null || $order[$own->value] >= $order[$stage->value] || !isset($owed[$payer])) {
                continue;
            }
            $total = $total->plus($owed[$payer]);
        }

        return $total;
    }

    /**
     * Each payer's target: the sum of what it owes for every component, in payer order.
     *
     * @return array<string, Money> by payer-kind ID
     */
    public function targets(): array
    {
        $targets = [];
        foreach ($this->byComponent as $owed) {
            foreach ($owed as $payer => $amount) {
                $targets[$payer] = isset($targets[$payer]) ? $targets[$payer]->plus($amount) : $amount;
            }
        }
        ksort($targets, SORT_STRING);

        return $targets;
    }
}
