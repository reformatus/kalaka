<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\LateFee;

use Kalaka\Extras\Api\Extras;
use Kalaka\Foundation\Api\Actor\CliActor;
use Kalaka\Foundation\Api\Entry\CommandFailure;
use Kalaka\Foundation\Api\Error\InvalidInput;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Foundation\Api\UseCase\Runner;
use Kalaka\Pricing\Api\PlainAmount;
use Kalaka\Pricing\Api\ProposedMoneySettings;
use Kalaka\Pricing\Api\ProposedComponentSettings;
use Kalaka\Pricing\Cli\SettingsDocument;
use Kalaka\Extras\Api\ChargePointed;
use Kalaka\Registrations\Api\RegistrationKey;

/**
 * AC1, AC10, AC15 and AC16: the setting is a money settings component, refused when it points at no consent-type
 * charge or removes the pointed one; the first apply judges passed deadlines and its preview lists each fee before
 * anything is written; a file without the late fee reverses its lines; and a changed deadline waits for an apply,
 * whose preview shows the fees that go or appear.
 */
final class LateFeeSettingsTest extends LateFeeTestCase
{
    /** @return list<array<string, mixed>> */
    private function preview(?string $charge, ?array $tiers = null): array
    {
        return $this->settings->preview(
            $this->event,
            new ProposedMoneySettings(components: [
                $this->lateFee->propose($this->event, ['charge' => $charge, 'tiers' => $tiers]),
            ]),
            new CliActor(null)
        );
    }

    private static function amount(array $row, string $payer = 'participant'): string
    {
        $money = $row[$payer] ?? null;

        return $money instanceof Money ? PlainAmount::of($money) : '0';
    }


    public function testMoreThanFiftyTiersOrAMalformedTierKeyIsRefused(): void
    {
        $this->charge('keses');

        $tiers = array_map(static fn (int $i): string => 'tier_' . $i, range(1, 51));
        try {
            $this->lateFee->propose($this->event, ['charge' => 'keses', 'tiers' => $tiers]);
            self::fail('51 tiers were taken.');
        } catch (InvalidInput) {
            self::assertNull($this->lateFee->setting($this->event));
        }

        foreach (['Normal', 'a b', '', str_repeat('a', 65)] as $tier) {
            try {
                $this->lateFee->propose($this->event, ['charge' => 'keses', 'tiers' => [$tier]]);
                self::fail('The tier key "' . $tier . '" was taken.');
            } catch (InvalidInput) {
                self::assertNull($this->lateFee->setting($this->event));
            }
        }
    }

    public function testAnApplyPointingAtAHeldKeyClosesTheFormAndTurningOffReopensIt(): void
    {
        $this->declareField('keses', 'kalaka/consent-field', null, 9);
        $this->charge('keses');
        $block = static fn (string $name, array $attrs): string => serialize_block([
            'blockName' => $name,
            'attrs' => $attrs,
            'innerBlocks' => [],
            'innerHTML' => '',
            'innerContent' => [],
        ]);
        $content = $block('kalaka/name-field', ['key' => 'name', 'label' => 'Név', 'displayName' => true])
            . $block('kalaka/email-field', ['key' => 'email', 'label' => 'E-mail', 'contactEmail' => true])
            . $block('kalaka/consent-field', ['key' => 'keses', 'label' => 'Késedelmi díj']);
        // Written around the save check, as a form saved before the late fee pointed here looks.
        $check = [\Kalaka\Forms\DefinitionCheck::class, 'onInsert'];
        remove_filter('wp_insert_post_data', $check, 20);
        try {
            $formId = wp_insert_post([
                'post_type' => 'kalaka_form',
                'post_status' => 'publish',
                'post_title' => 'Regisztráció',
                'post_content' => $content,
                'meta_input' => [
                    'kalaka_event_id' => $this->event,
                    'kalaka_placement' => 'registration',
                ],
            ], true);
        } finally {
            add_filter('wp_insert_post_data', $check, 20, 2);
        }
        self::assertIsInt($formId);
        $form = (new \Kalaka\Forms\Api\Forms())->form($formId);
        self::assertNotNull($form);
        self::assertNotNull((new \Kalaka\Forms\Api\Forms())->definition($form, serving: true));

        $this->applyLateFee('keses');
        $stored = \Kalaka\Forms\BrokenForms::stored();
        self::assertTrue(
            (bool) array_filter($stored, static fn (string $line): bool => str_contains($line, '#' . $formId)),
            'The apply closed the form and listed it: ' . implode('; ', $stored)
        );
        try {
            (new \Kalaka\Forms\Api\Forms())->definition($form, serving: true);
            self::fail('The closed form should not serve.');
        } catch (\Kalaka\Foundation\Api\Error\SystemFailure $failure) {
            self::assertStringContainsString('pointed_charge_field keses', $failure->getMessage());
        }

        $this->applyLateFee(null);
        self::assertNotNull((new \Kalaka\Forms\Api\Forms())->definition($form, serving: true));
    }

    public function testAChargeWithAPayerQuestionIsRefused(): void
    {
        $this->charge('keses');
        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'kalaka_extras_charges',
            ['payer_field' => wp_json_encode([
                'key' => 'ki_fizet',
                'label' => 'Ki fizeti?',
                'options' => [
                    ['value' => 'en', 'label' => 'Én', 'payer' => 'participant'],
                    ['value' => 'gyul', 'label' => 'A gyülekezetem', 'payer' => 'congregation'],
                ],
            ])],
            ['event_id' => $this->event, 'charge_key' => 'keses']
        );

        try {
            $this->lateFee->propose($this->event, ['charge' => 'keses']);
            self::fail('The late fee took a charge with a payer question.');
        } catch (InvalidInput) {
            self::assertNull($this->lateFee->setting($this->event));
        }
    }

    public function testAChargeThatIsNoConsentChargeIsRefused(): void
    {
        $this->declareField('ar', 'kalaka/number-field', ['decimals' => 0]);
        $this->charge('ar');

        try {
            $this->lateFee->propose($this->event, ['charge' => 'ar']);
            self::fail('The late fee took a number charge.');
        } catch (InvalidInput) {
            self::assertNull($this->lateFee->setting($this->event));
        }

        try {
            $this->lateFee->propose($this->event, ['charge' => 'nincs']);
            self::fail('The late fee took a charge the event does not have.');
        } catch (InvalidInput) {
            self::assertNull($this->lateFee->setting($this->event));
        }
    }

    public function testRemovingThePointedChargeIsRefusedAtThePreviewAndTheApply(): void
    {
        $this->charge('keses');
        $this->setLateFee('keses');

        try {
            (new Extras())->propose($this->event, []);
            self::fail('The preview removed the pointed charge.');
        } catch (ChargePointed $pointed) {
            self::assertSame('keses', $pointed->chargeKey);
            self::assertNotNull($this->lateFee->setting($this->event));
        }

        try {
            $this->runner->run(
                new \Kalaka\Extras\Charges\SetExtraCharges(),
                ['event_id' => $this->event, 'currency' => 'HUF', 'charges' => []],
                new CliActor(null)
            );
            self::fail('The apply removed the pointed charge.');
        } catch (ChargePointed $pointed) {
            self::assertSame('keses', $pointed->chargeKey);
            self::assertCount(1, (new Extras())->charges($this->event));
        }
    }


    public function testTheCliNamesTheLateFeeWhenItRefusesRemovingThePointedCharge(): void
    {
        $this->charge('keses');
        $this->setLateFee('keses');
        $document = ['components' => ['extras' => ['charges' => []]]];

        try {
            (new SettingsDocument())->proposed($this->event, $document);
            self::fail('The file removed the pointed charge.');
        } catch (CommandFailure $failure) {
            self::assertStringContainsString('pointed at by an extension', $failure->getMessage());
            self::assertStringNotContainsString('an offer is selected', $failure->getMessage());
        }
    }

    public function testTheFirstApplyJudgesPassedDeadlinesAndThePreviewShowsTheFeeBeforeAnythingIsWritten(): void
    {
        $this->setPrice('20000');
        $this->charge('keses');
        $this->dueDays(3);
        $key = $this->register('00A0');
        $this->moveTo('2026-12-08 09:00:00');

        $rows = $this->preview('keses');
        self::assertCount(1, $rows);
        self::assertSame('20000', self::amount($rows[0]->before));
        self::assertSame('25000', self::amount($rows[0]->after));
        self::assertSame([], $this->lateLines($key), 'The preview writes nothing.');
        self::assertNull($this->lateState($key));

        $this->applyLateFee('keses');

        self::assertSame('late', $this->lateState($key));
        self::assertSame(
            ['late_fee:keses participant 5000 charge:late_fee:keses:participant:1'],
            $this->lateLines($key)
        );
    }

    public function testAFileWithoutTheLateFeeShowsTheLinesGoingAndTheApplyReversesThem(): void
    {
        $this->setPrice('20000');
        $this->charge('keses');
        $this->dueDays(3);
        $key = $this->register('00A0');
        $this->moveTo('2026-12-08 09:00:00');
        $this->applyLateFee('keses');
        self::assertSame('25000', $this->balance($key));

        $rows = $this->preview(null);
        self::assertSame('25000', self::amount($rows[0]->before));
        self::assertSame('20000', self::amount($rows[0]->after));

        $this->applyLateFee(null);

        self::assertSame('late', $this->lateState($key), 'The judgement stays.');
        self::assertSame('20000', $this->balance($key), 'The lines reverse to zero.');
        self::assertSame(
            [
                'late_fee:keses participant 5000 charge:late_fee:keses:participant:1',
                'late_fee:keses participant -5000 charge:late_fee:keses:participant:2',
            ],
            $this->lateLines($key)
        );
    }



    public function testAShortenedStillFutureDeadlineMovesOnApplyAndIsJudgedThere(): void
    {
        $this->setPrice('20000');
        $this->charge('keses');
        $this->setLateFee('keses');
        $this->dueDays(30);
        $key = $this->register('00A0');
        $this->evaluate($key);
        self::assertSame(['open 2026-12-30 23:00:00'], $this->lateRecords($key));

        $this->dueDays(20);
        $this->moveTo('2026-12-12 09:00:00');
        $this->evaluate($key);
        self::assertSame(['open 2026-12-30 23:00:00'], $this->lateRecords($key), 'No record moves without an apply.');

        $this->preview('keses');
        $this->applyLateFee('keses');
        self::assertSame(
            ['open 2026-12-30 23:00:00', 'open 2026-12-20 23:00:00'],
            $this->lateRecords($key),
            'The apply moves the open record to the new due.'
        );

        $this->moveTo('2026-12-21 09:00:00');
        $this->evaluate($key);
        self::assertSame('late', $this->lateState($key));
        self::assertSame(
            ['late_fee:keses participant 5000 charge:late_fee:keses:participant:1'],
            $this->lateLines($key)
        );
    }

    public function testAnExtendedDeadlineMovesOnApplyAndIsJudgedOnlyThere(): void
    {
        $this->setPrice('20000');
        $this->charge('keses');
        $this->setLateFee('keses');
        $this->dueDays(3);
        $key = $this->register('00A0');
        $this->evaluate($key);

        $this->dueDays(30);
        $this->moveTo('2026-12-02 09:00:00');
        $this->applyLateFee('keses');
        self::assertSame(
            ['open 2026-12-03 23:00:00', 'open 2026-12-30 23:00:00'],
            $this->lateRecords($key)
        );

        $this->moveTo('2026-12-05 09:00:00');
        $this->evaluate($key);
        self::assertSame('open', $this->lateState($key));

        $this->moveTo('2026-12-31 09:00:00');
        $this->evaluate($key);
        self::assertSame('late', $this->lateState($key));
    }

    public function testAnApplyWithAnUnchangedDeadlineWritesNoRecord(): void
    {
        $this->setPrice('20000');
        $this->charge('keses');
        $this->setLateFee('keses');
        $this->dueDays(7);
        $key = $this->register('00A0');
        $this->evaluate($key);
        $records = $this->lateRecords($key);

        $this->applyLateFee('keses');
        self::assertSame($records, $this->lateRecords($key), 'Nothing moved, nothing written.');

        $this->evaluate($key);
        $this->evaluate($key);
        self::assertSame($records, $this->lateRecords($key), 'Two ordinary evaluations write nothing the second time.');
    }

    public function testAShortenedDeadlineWithoutApplyJudgesAtTheRecordedDeadlineWithItsCutoff(): void
    {
        $this->setPrice('20000');
        $this->charge('keses');
        $this->setLateFee('keses');
        $this->dueDays(30);
        $key = $this->register('00A0');
        $this->evaluate($key);
        $this->dueDays(3);
        $this->payOn($key, '20000', '2026-12-11');
        $this->moveTo('2026-12-31 09:00:00');
        $this->evaluate($key);

        self::assertSame(
            ['open 2026-12-30 23:00:00', 'on_time 2026-12-30 23:00:00'],
            $this->lateRecords($key),
            'Judged at the recorded deadline, valued before it: on time.'
        );
        self::assertSame([], $this->lateLines($key));
    }

    public function testAShortenedDeadlineAloneChargesNothingUntilAnApply(): void
    {
        $this->setPrice('20000');
        $this->charge('keses');
        $this->setLateFee('keses');
        $this->dueDays(30);
        $key = $this->register('00A0');
        $this->dueDays(3);
        $this->moveTo('2026-12-12 09:00:00');
        $this->payOn($key, '1000', '2026-12-11');
        $this->evaluate($key);

        self::assertSame('open', $this->lateState($key), 'A shortened setting alone charges nothing.');
        self::assertSame([], $this->lateLines($key));

        $rows = $this->preview('keses');
        self::assertSame('20000', self::amount($rows[0]->before));
        self::assertSame('25000', self::amount($rows[0]->after), 'The apply previews the fee.');

        $this->applyLateFee('keses');
        self::assertSame('late', $this->lateState($key));
        self::assertSame(
            ['late_fee:keses participant 5000 charge:late_fee:keses:participant:1'],
            $this->lateLines($key)
        );
    }

    public function testAnExtendedDeadlineIsJudgedOnlyAtTheNewDue(): void
    {
        $this->setPrice('20000');
        $this->charge('keses');
        $this->setLateFee('keses');
        $this->dueDays(3);
        $key = $this->register('00A0');
        $this->dueDays(30);
        $this->moveTo('2026-12-05 09:00:00');
        $this->evaluate($key);
        self::assertSame('open', $this->lateState($key));

        $this->moveTo('2026-12-31 09:00:00');
        $this->evaluate($key);
        self::assertSame('late', $this->lateState($key));
    }

    public function testAFileThatNamesNoLateFeeStillPreviewsTheDeadlineChange(): void
    {
        $this->setPrice('20000');
        $this->charge('keses');
        $this->dueDays(3);
        $key = $this->register('00A0');
        $this->moveTo('2026-12-08 09:00:00');
        $this->applyLateFee('keses');
        self::assertSame('late', $this->lateState($key));
        $this->dueDays(30);

        $proposed = new ProposedMoneySettings(fixedPrice: $this->huf('20000'));
        $rows = $this->settings->preview($this->event, $proposed, new CliActor(null));
        self::assertSame('25000', self::amount($rows[0]->before));
        self::assertSame('20000', self::amount($rows[0]->after), 'The apply will drop the fee; so must the preview.');

        $this->settings->apply($this->event, $proposed, new CliActor(null));
        self::assertSame('open', $this->lateState($key));
        self::assertSame('20000', $this->balance($key));
    }

    public function testAnOnTimeRegistrationWhoseFeeGrowsPreviewsNoLateFee(): void
    {
        $this->setPrice('20000');
        $this->charge('keses');
        $this->setLateFee('keses');
        $this->dueDays(7);
        $key = $this->register('00A0');
        $this->payOn($key, '20000', '2026-12-01');
        $this->moveTo('2026-12-08 09:00:00');
        $this->evaluate($key);
        self::assertSame('on_time', $this->lateState($key));

        $rows = $this->settings->preview(
            $this->event,
            new ProposedMoneySettings(fixedPrice: $this->huf('25000')),
            new CliActor(null)
        );
        self::assertSame('20000', self::amount($rows[0]->before));
        self::assertSame('25000', self::amount($rows[0]->after), 'On time stays on time; no late fee appears.');
    }

    public function testAChangedPointedChargeAmountIsTheProposedOne(): void
    {
        $this->setPrice('20000');
        $this->charge('keses', '5000');
        $this->dueDays(3);
        $key = $this->register('00A0');
        $this->moveTo('2026-12-08 09:00:00');
        $this->applyLateFee('keses');

        $charges = (new Extras())->propose($this->event, [
            ['key' => 'keses', 'label' => 'Késedelmi díj', 'amount' => '7000'],
        ]);
        $rows = $this->settings->preview(
            $this->event,
            new ProposedMoneySettings(components: [$charges]),
            new CliActor(null)
        );
        self::assertSame('25000', self::amount($rows[0]->before));
        self::assertSame('27000', self::amount($rows[0]->after), 'The proposed charge amount is the previewed one.');
    }

    public function testAChangedDeadlineWaitsForAnApplyWhosePreviewShowsTheFeeGoingAndItComesBack(): void
    {
        $this->setPrice('20000');
        $this->charge('keses');
        $this->dueDays(3);
        $key = $this->register('00A0');
        $this->moveTo('2026-12-08 09:00:00');
        $this->applyLateFee('keses');
        self::assertSame('late', $this->lateState($key));

        $this->dueDays(30);
        $this->evaluate($key);
        self::assertSame('late', $this->lateState($key), 'A changed event setting alone judges nothing again.');
        self::assertSame('25000', $this->balance($key));

        $rows = $this->preview('keses');
        self::assertSame('25000', self::amount($rows[0]->before));
        self::assertSame('20000', $this->amount($rows[0]->after));

        $this->applyLateFee('keses');
        self::assertSame('open', $this->lateState($key));
        self::assertSame('20000', $this->balance($key));

        $this->dueDays(3);
        $rows = $this->preview('keses');
        self::assertSame('20000', self::amount($rows[0]->before));
        self::assertSame('25000', $this->amount($rows[0]->after));

        $this->applyLateFee('keses');
        self::assertSame('late', $this->lateState($key));
        self::assertSame('25000', $this->balance($key));
    }
}
