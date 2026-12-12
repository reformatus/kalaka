<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Extras;

use Kalaka\Foundation\Api\Actor\CliActor;
use Kalaka\Foundation\Api\Actor\UserActor;
use Kalaka\Foundation\Api\Error\InvalidInput;
use Kalaka\Foundation\Api\Error\RuleViolation;
use Kalaka\Foundation\Api\Error\SystemFailure;
use Kalaka\Ledger\RecordPayment;
use Kalaka\Pricing\Api\BlockedMoney;
use Kalaka\Pricing\Api\Materializer;
use Kalaka\Pricing\Api\PlainAmount;
use Kalaka\Pricing\Api\ProposedMoneySettings;

/**
 * A charge's fixed payer (money.md, "Core money scope"): the participant unless set, written to that payer alone,
 * refused where the payer kind would not apply, and refused a `shareable` flag beside another payer. The extra
 * charges stay their own line whatever the payer.
 */
final class ExtrasPayerTest extends ExtrasTestCase
{
    public function testANumberChargePutsItsWholeAnswerTimesItsAmountOnItsPayer(): void
    {
        $this->usePayerKind(new TestPayerKindSource());
        $this->applySettings($this->extras->propose($this->event, [
            self::item('ejjel', 'Éjszaka', '1000', 'number', payer: TestPayerKindSource::ID),
        ]));

        $anna = $this->registerWith('00A0', ['ejjel' => '2']);

        self::assertSame(
            ['extras:ejjel congregation 2000 charge:extras:ejjel:congregation:1'],
            $this->charges($anna)
        );
        self::assertSame('0', $this->balance($anna));
        self::assertSame('2000', $this->balance($anna, TestPayerKindSource::ID));
    }

    public function testChangingThePayerShowsInThePreviewAndMovesTheAmountWithADifferenceLine(): void
    {
        $source = new TestPayerKindSource();
        $this->usePayerKind($source);
        $this->applyCharges([self::item('ebed', 'Ebéd', '3500')]);
        $anna = $this->registerWith('00A0', ['ebed' => '1']);
        self::assertSame('3500', $this->balance($anna));

        $move = $this->extras->propose($this->event, [
            self::item('ebed', 'Ebéd', '3500', payer: TestPayerKindSource::ID),
        ]);
        $rows = $this->settings->preview(
            $this->event,
            new ProposedMoneySettings(components: [$move]),
            new CliActor(null)
        );

        self::assertCount(1, $rows);
        self::assertSame('3500', PlainAmount::of($rows[0]->before['participant']));
        self::assertArrayNotHasKey(TestPayerKindSource::ID, $rows[0]->before);
        self::assertSame('0', PlainAmount::of($rows[0]->after['participant'] ?? $this->huf('0')));
        self::assertSame('3500', PlainAmount::of($rows[0]->after[TestPayerKindSource::ID]));

        $this->applySettings($move);

        self::assertSame([
            'extras:ebed congregation 3500 charge:extras:ebed:congregation:1',
            'extras:ebed participant -3500 charge:extras:ebed:participant:2',
        ], array_slice($this->charges($anna), -2));
        self::assertSame('0', $this->balance($anna), 'The participant owes nothing for it now.');
        self::assertSame('3500', $this->balance($anna, TestPayerKindSource::ID));
        self::assertSame(
            '3500',
            self::sum($this->balance($anna), $this->balance($anna, TestPayerKindSource::ID)),
            'The registration\'s total is unchanged.'
        );
    }

    public function testThePreviewAndApplyRefuseEveryD4CaseAndSaveNoNewFixedPrice(): void
    {
        $source = new TestPayerKindSource();
        $this->usePayerKind($source);

        // A shareable charge beside another payer: InvalidInput, at both steps.
        foreach (['preview', 'apply'] as $step) {
            try {
                $component = $this->extras->propose($this->event, [
                    self::item('emp', 'ÉMP', '20000', shareable: true, payer: TestPayerKindSource::ID),
                ]);
                $this->step($step, new ProposedMoneySettings($this->huf('12345'), [$component]));
                self::fail('The ' . $step . ' took a shareable congregation charge.');
            } catch (InvalidInput) {
                self::assertNull($this->settings->fixedPrice($this->event));
                self::assertSame([], $this->extras->charges($this->event));
            }
        }

        // An unknown payer kind, and a known one that does not apply: RuleViolation, no new price.
        foreach (['sponsor', TestPayerKindSource::ID] as $payer) {
            $source->applies = $payer !== TestPayerKindSource::ID;
            foreach (['preview', 'apply'] as $step) {
                try {
                    $component = $this->extras->propose($this->event, [
                        self::item('emp', 'ÉMP', '20000', payer: $payer),
                    ]);
                    $this->step($step, new ProposedMoneySettings($this->huf('12345'), [$component]));
                    self::fail('The ' . $step . ' took the payer ' . $payer . '.');
                } catch (RuleViolation $refused) {
                    self::assertStringContainsString($payer, $refused->getMessage());
                    self::assertNull($this->settings->fixedPrice($this->event));
                    self::assertSame([], $this->extras->charges($this->event));
                }
            }
        }
    }

    public function testWithTheSharePluginOffAStoredCongregationChargeKeepsItsPayerAndItsPaymentsWork(): void
    {
        // No payer-kind source is contributed: the share plugin is off.
        $this->saveChargesDirectly([self::item('emp', 'ÉMP', '20000', payer: TestPayerKindSource::ID)]);
        $anna = $this->registerWith('00A0', ['emp' => '1']);

        self::assertSame(
            ['extras:emp congregation 20000 charge:extras:emp:congregation:1'],
            $this->charges($anna)
        );
        self::assertSame('0', $this->balance($anna));
        self::assertSame('20000', $this->balance($anna, TestPayerKindSource::ID));

        // Payments can be recorded against it (it has lines), and compose no different amount.
        $this->runner->run(new RecordPayment(), [
            'event_id' => $anna->eventId,
            'code' => $anna->code,
            'payer' => TestPayerKindSource::ID,
            'amount' => '20000',
            'currency' => 'HUF',
            'method' => 'bank_transfer',
            'value_date' => '2026-11-29',
            'idempotency_key' => 'k_congregation_1',
        ], new UserActor($this->fullAccessUser()));
        self::assertSame('0', $this->balance($anna, TestPayerKindSource::ID));
        self::assertCount(1, $this->charges($anna), 'No line was added by the payment or a new evaluation.');

        // A money settings change that carries the charge is refused until the plugin is back or the payer changes.
        foreach (['preview', 'apply'] as $step) {
            try {
                $this->step($step, new ProposedMoneySettings($this->huf('12345')));
                self::fail('The ' . $step . ' carried a charge naming a payer that does not apply.');
            } catch (RuleViolation) {
                self::assertNull($this->settings->fixedPrice($this->event));
                self::assertSame(TestPayerKindSource::ID, $this->extras->charges($this->event)[0]->payer);
            }
        }
    }

    public function testWithTheSharePluginOffAnEventWhoseShareWroteALineIsBlockedAndTheChargeKeepsItsPayer(): void
    {
        $this->saveChargesDirectly([self::item('emp', 'ÉMP', '20000', payer: TestPayerKindSource::ID)]);
        $anna = $this->registerWith('00A0', ['emp' => '1']);

        // A line of the share, whose component is not registered now. Written behind the ledger, so its own
        // run is not evaluated (the event is blocked now).
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_ledger_lines', [
            'event_id' => $anna->eventId,
            'code' => $anna->code,
            'kind' => 'charge',
            'payer' => TestPayerKindSource::ID,
            'amount' => '100',
            'currency' => 'HUF',
            'source_type' => Materializer::SOURCE,
            'source_event_id' => null,
            'source_key' => 'share',
            'idempotency_key' => 'charge:share:congregation:1',
            'value_date' => null,
            'paid_at' => null,
            'recorded_at' => '2026-11-30 08:00:00.000000',
            'method' => null,
            'correction' => 0,
        ]);

        self::assertContains('share', (new BlockedMoney())->missingComponents($this->event));

        foreach (['preview', 'apply'] as $step) {
            try {
                $this->step($step, new ProposedMoneySettings($this->huf('12345')));
                self::fail('The ' . $step . ' ran on a blocked event.');
            } catch (SystemFailure $blocked) {
                self::assertStringContainsString('share', $blocked->getMessage());
                self::assertSame(TestPayerKindSource::ID, $this->extras->charges($this->event)[0]->payer);
            }
        }
    }

    private function step(string $step, ProposedMoneySettings $proposed): void
    {
        if ($step === 'preview') {
            $this->settings->preview($this->event, $proposed, new CliActor(null));

            return;
        }
        $this->settings->apply($this->event, $proposed, new CliActor(null));
    }

    private static function sum(string ...$amounts): string
    {
        $total = 0;
        foreach ($amounts as $amount) {
            $total += (int) $amount;
        }

        return (string) $total;
    }
}
