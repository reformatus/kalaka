<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Ledger;

use Kalaka\Ledger\Api\ChargeTotal;
use Kalaka\Ledger\Api\LineKind;

/** `chargeTotalsOf()`: the charge lines summed per source and payer; payments never count. */
final class ChargeTotalsTest extends LedgerTestCase
{
    public function testChargesAreSummedPerSourceAndPayerAndNothingElseCounts(): void
    {
        $anna = $this->registration();
        $other = $this->registration('00A0');
        $this->record(
            $this->line($anna, LineKind::Charge, '40000', 'charge:fixed_price:participant:1'),
            $this->line($anna, LineKind::Charge, '5000', 'charge:fixed_price:participant:2'),
            $this->line($anna, LineKind::Charge, '-20000', 'charge:share:participant:1', source: 'share'),
            $this->line(
                $anna,
                LineKind::Charge,
                '20000',
                'charge:share:congregation:1',
                payer: 'congregation',
                source: 'share'
            ),
            $this->fitted($anna, LineKind::ManualPayment, '-30000', 'pay:1'),
            $this->line($other, LineKind::Charge, '40000', 'charge:fixed_price:participant:1'),
        );

        $totals = array_map(
            static fn (ChargeTotal $total): string => $total->source->type . '/' . $total->source->key . ' '
                . $total->payer . ' ' . rtrim(rtrim($total->total->amount(), '0'), '.') . ' ' . $total->lines,
            $this->ledger->chargeTotalsOf($anna)
        );

        self::assertSame([
            'fee_component/fixed_price participant 45000 2',
            'fee_component/share congregation 20000 1',
            'fee_component/share participant -20000 1',
        ], $totals);
    }

    public function testAnEventsNonZeroChargedComponentsAreSummedPerRegistrationPayerAndSource(): void
    {
        $anna = $this->registration();
        $other = $this->registration('00A0');
        $this->record(
            // A source reversed on one payer is zero there, not an entry.
            $this->line($anna, LineKind::Charge, '40000', 'charge:fixed_price:participant:1'),
            $this->line($anna, LineKind::Charge, '-40000', 'charge:fixed_price:participant:2'),
            // Two payers of one share: the event-wide sum cancels, each payer's does not.
            $this->line($anna, LineKind::Charge, '-20000', 'charge:share:participant:1', source: 'share'),
            $this->line(
                $anna,
                LineKind::Charge,
                '20000',
                'charge:share:congregation:1',
                payer: 'congregation',
                source: 'share'
            ),
            // An item of a component that owes per item is its own source key.
            $this->line($anna, LineKind::Charge, '3000', 'charge:extras:emp:participant:1', source: 'extras:emp'),
            // Another registration of the event counts too (its source is the event's).
            $this->line($other, LineKind::Charge, '1000', 'charge:support:participant:1', source: 'support'),
        );

        self::assertSame(
            ['extras', 'share', 'support'],
            $this->ledger->chargedComponentIdsOf(self::EVENT, 'fee_component')
        );
        // An excepted component takes its per-item keys with it; one whose ID only starts another's does not.
        self::assertSame(
            ['support'],
            $this->ledger->chargedComponentIdsOf(self::EVENT, 'fee_component', ['extras', 'share'])
        );
        self::assertSame(
            ['extras', 'support'],
            $this->ledger->chargedComponentIdsOf(self::EVENT, 'fee_component', ['extra', 'share'])
        );
    }
}
