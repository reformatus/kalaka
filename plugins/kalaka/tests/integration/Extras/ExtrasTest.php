<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Extras;

use Kalaka\Events\Api\Events;
use Kalaka\Foundation\Api\Actor\CliActor;
use Kalaka\Foundation\Api\Audit\Subject;
use Kalaka\Foundation\Api\Error\InvalidInput;
use Kalaka\Foundation\Api\Money\Currency;
use Kalaka\Pricing\Api\LineName;
use Kalaka\Pricing\Api\LineNames;
use Kalaka\Pricing\Api\Materializer;
use Kalaka\Pricing\Api\PreviewRow;
use Kalaka\Pricing\Api\ProposedMoneySettings;
use Kalaka\Registrations\Api\RegistrationFacts;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\RegistrationStatus;
use Kalaka\Registrations\Api\Registrations;

/**
 * Extra charges (topic 14): a charge is linked by key to the participant field with the same key, the amount is
 * multiplied by its whole answer, and each charge is its own `extras:<key>` line.
 */
final class ExtrasTest extends ExtrasTestCase
{
    public function testTheConsentWithTheChargesKeyChargesOnceAndAnAbsentOrZeroAnswerChargesNothing(): void
    {
        $this->applyCharges([self::item('ebed', 'Ebéd', '3500')]);

        $anna = $this->registerWith('00A0', ['ebed' => '1']);
        $bence = $this->registerWith('00A2', ['ebed' => '0']);
        $csilla = $this->registerWith('00A5', []);

        self::assertSame(['extras:ebed participant 3500 charge:extras:ebed:participant:1'], $this->charges($anna));
        self::assertSame([], $this->charges($bence));
        self::assertSame([], $this->charges($csilla));
    }

    public function testTheNumberFieldWithTheChargesKeyMultipliesTheAmount(): void
    {
        $this->applyCharges([self::item('ejjel', 'Éjszaka', '1000', 'number')]);

        $anna = $this->registerWith('00A0', ['ejjel' => '3']);

        self::assertSame(['extras:ejjel participant 3000 charge:extras:ejjel:participant:1'], $this->charges($anna));
    }

    public function testAChargeKeyNoFieldUsesChargesNobodyAndRaisesNothing(): void
    {
        $this->applyCharges([self::item('nincs_ilyen', 'Semmi', '1000'), self::item('ebed', 'Ebéd', '3500')]);

        $anna = $this->registerWith('00A0', ['ebed' => '1']);

        self::assertSame(['extras:ebed participant 3500 charge:extras:ebed:participant:1'], $this->charges($anna));
        self::assertSame('3500', $this->balance($anna));
    }

    public function testEveryChargeIsItsOwnLineAndAnAnswerOfNoneReversesOnlyItsLine(): void
    {
        $this->applyCharges([
            self::item('ebed', 'Ebéd', '3500'),
            self::item('ejjel', 'Éjszaka', '1000', 'number'),
        ]);

        $anna = $this->registerWith('00A0', ['ebed' => '1', 'ejjel' => '2']);
        self::assertSame('5500', $this->balance($anna));
        self::assertSame([
            'extras:ebed participant 3500 charge:extras:ebed:participant:1',
            'extras:ejjel participant 2000 charge:extras:ejjel:participant:1',
        ], $this->charges($anna), 'One line for each charge.');

        $this->writeValue($anna, 'ejjel', '1');
        $this->evaluate($anna);
        self::assertSame('4500', $this->balance($anna));

        // A charge an open registration chose is not taken out (D3): the quantity goes to 0 first, which
        // reverses that charge's line alone, and only then may the charge go.
        $this->writeValue($anna, 'ejjel', '0');
        $this->evaluate($anna);
        $this->applyCharges([self::item('ebed', 'Ebéd', '3500')]);
        self::assertSame('3500', $this->balance($anna));
        self::assertSame([
            'extras:ebed participant 3500 charge:extras:ebed:participant:1',
            'extras:ejjel participant 2000 charge:extras:ejjel:participant:1',
            'extras:ejjel participant -1000 charge:extras:ejjel:participant:2',
            'extras:ejjel participant -1000 charge:extras:ejjel:participant:3',
        ], $this->charges($anna), 'The unchosen charge reverses its own line; the other is untouched.');
    }

    public function testAWithdrawnRegistrationReversesEveryChargeLine(): void
    {
        $this->applyCharges([self::item('ebed', 'Ebéd', '3500'), self::item('ejjel', 'Éjszaka', '1000', 'number')]);
        $anna = $this->registerWith('00A0', ['ebed' => '1', 'ejjel' => '2']);
        self::assertSame('5500', $this->balance($anna));

        $this->setStatus($anna, RegistrationStatus::Withdrawn);
        $this->evaluate($anna);

        self::assertSame('0', $this->balance($anna));
        self::assertSame([
            'extras:ebed participant 3500 charge:extras:ebed:participant:1',
            'extras:ejjel participant 2000 charge:extras:ejjel:participant:1',
            'extras:ebed participant -3500 charge:extras:ebed:participant:2',
            'extras:ejjel participant -2000 charge:extras:ejjel:participant:2',
        ], $this->charges($anna), 'Each charge line is reversed.');

        $this->setStatus($anna, RegistrationStatus::Registered);
        $this->evaluate($anna);

        self::assertSame('5500', $this->balance($anna), 'Restored, the charges are owed again.');
    }

    public function testAnythingButAPositiveWholeQuantityChargesNothing(): void
    {
        $this->applyCharges([self::item('ejjel', 'Éjszaka', '1000', 'number')]);

        foreach (['00A0' => '0', '00A2' => '-2', '00A5' => '2.5', '00A8' => ''] as $code => $answer) {
            $key = $this->registerWith($code, ['ejjel' => $answer]);
            self::assertSame([], $this->charges($key));
        }
    }

    public function testAnAmountTimesAnAnswerMoneyCannotHoldChargesNobodyAndNothingThrows(): void
    {
        $this->applyCharges([
            self::item('ejjel', 'Éjszaka', '100000000000000', 'number'),
            self::item('ebed', 'Ebéd', '3500'),
        ]);

        $anna = $this->registerWith('00A0', ['ejjel' => '999999999999', 'ebed' => '1']);

        self::assertSame(['extras:ebed participant 3500 charge:extras:ebed:participant:1'], $this->charges($anna));
    }

    public function testThePreviewWritesNothingThenTheApplyConverges(): void
    {
        $this->setPrice('40000');
        $anna = $this->registerWith('00A0', ['ebed' => '1']);
        $lines = $this->lineCount();

        $rows = $this->settings->preview(
            $this->event,
            new ProposedMoneySettings(components: [
                $this->extras->propose($this->event, [self::item('ebed', 'Ebéd', '3500')]),
            ]),
            new CliActor(null)
        );

        self::assertCount(1, $rows);
        self::assertInstanceOf(PreviewRow::class, $rows[0]);
        self::assertSame('40000', self::whole($rows[0]->before['participant']));
        self::assertSame('43500', self::whole($rows[0]->after['participant']));
        self::assertSame($lines, $this->lineCount());
        self::assertSame([], $this->extras->charges($this->event));

        $this->applyCharges([self::item('ebed', 'Ebéd', '3500')]);
        self::assertSame('43500', $this->balance($anna));
        $this->applyCharges([self::item('ebed', 'Ebéd', '3500')]);
        self::assertCount(2, $this->charges($anna), 'A second apply writes nothing.');

        // A chosen charge is not taken out (D3): the registrant's answer goes to no first.
        $this->writeValue($anna, 'ebed', '0');
        $this->evaluate($anna);
        $this->applyCharges([]);
        self::assertSame([], $this->extras->charges($this->event));
        self::assertSame('40000', $this->balance($anna));
    }

    public function testTheLongestChargeKeyFitsTheLedgersSourceKey(): void
    {
        $key = 'a' . str_repeat('b', 39);
        $this->declareField($key, 'kalaka/consent-field', null, 3);
        $this->applyCharges([self::item($key, 'Hosszú', '1000')]);

        $anna = $this->registerWith('00A0', [$key => '1']);

        self::assertSame('1000', $this->balance($anna));
        self::assertSame(47, strlen('extras:' . $key));
    }

    public function testOnlyAConsentAndAWholeNumberFieldChargeAndEveryOtherTypeChargesNobody(): void
    {
        $this->applyCharges([
            self::item('szoveg', 'Szöveg', '1000'),
            self::item('skala', 'Skála', '1000'),
            self::item('valasz', 'Választás', '1000'),
        ]);
        // The declaration only makes consents and numbers: the other types are rows written around it.
        $this->retypeField('szoveg', 'kalaka/text-field');
        $this->retypeField('skala', 'kalaka/scale-field');
        $this->retypeField('valasz', 'kalaka/choice-field');

        $anna = $this->registerWith('00A0', ['szoveg' => '3', 'skala' => '4', 'valasz' => '["1"]']);

        self::assertSame([], $this->charges($anna), 'A text, a scale and a choice field charge nobody.');
    }

    public function testASavedChargeIsNotChargedByANumberFieldDeclaredWithDecimalsAfterwards(): void
    {
        $this->applyCharges([self::item('uj', 'Új', '1000')]);
        $this->retypeField('uj', 'kalaka/number-field', ['decimals' => 2]);

        $anna = $this->registerWith('00A0', ['uj' => '3']);

        self::assertSame([], $this->charges($anna), 'The component is the guard: a decimals field is no multiplier.');
    }

    public function testTheDonationsKeyIsRefusedAsAChargeKeyWhateverTheFieldIs(): void
    {
        global $wpdb;
        // A whole-number field with the key (decimals 0): no other check refuses it, so only the key does.
        $wpdb->delete(
            $wpdb->prefix . 'kalaka_participant_fields',
            ['event_id' => $this->event, 'field_key' => 'adomany']
        );
        $this->declareField('adomany', 'kalaka/number-field', ['decimals' => 0], 1);

        $this->expectException(InvalidInput::class);
        $this->extras->propose($this->event, [self::item('adomany', 'Adomány', '3500')]);
    }

    public function testAnInvalidChargeIsRefusedBeforeAnythingIsSaved(): void
    {
        $this->declareField('tizedes', 'kalaka/number-field', ['decimals' => 2], 3);

        $bad = [
            [self::item('ebed', 'Ebéd', '3500'), self::item('ebed', 'Ebéd', '3000')],
            [self::item('tizedes', 'Tizedes', '3500', 'number')],
            [self::item('adomany', 'Adomány', '3500')],
            [self::item('a' . str_repeat('b', 40), 'Hosszú', '3500')],
            [['key' => 'ebed', 'label' => 'Ebéd', 'amount' => '3500', 'field' => 'ebed']],
            [['key' => 'ebed', 'label' => 'Ebéd', 'amount' => '3500', 'condition' => []]],
            [['key' => 'ebed', 'label' => 'Ebéd', 'amount' => '3500', 'shareable' => 'yes']],
        ];
        foreach ($bad as $charges) {
            try {
                $this->extras->propose($this->event, $charges);
                self::fail('Refused.');
            } catch (InvalidInput) {
                self::assertSame([], $this->extras->charges($this->event));
            }
        }
    }

    public function testAProposalSayingFalseForShareableReadsAsNotShareable(): void
    {
        $proposed = $this->extras->propose(
            $this->event,
            [['key' => 'emp', 'label' => 'ÉMP', 'amount' => '20000', 'shareable' => 'false']]
        );
        self::assertFalse($proposed->charges[0]->shareable, 'The preview reads it as the save does.');

        $this->applySettings($proposed);
        self::assertFalse($this->extras->charges($this->event)[0]->shareable);

        // The charge is the participant's alone: nothing for the share, the whole amount owed.
        $anna = $this->registerWith('00A0', ['emp' => '1']);
        self::assertSame('0', self::whole($this->extras->shareableOwed($this->facts($anna), Currency::HUF)));
        self::assertSame('20000', $this->balance($anna));
    }

    /** The registration's facts, as the share asks for them. */
    private function facts(RegistrationKey $key): RegistrationFacts
    {
        $event = (new Events())->find($this->event);
        self::assertNotNull($event);
        $facts = (new Registrations())->factsOf($key, $event, $this->runner->clock()->now());
        self::assertNotNull($facts);

        return $facts;
    }

    public function testShareableOwedIsWhatTheRegistrationOwesForTheChargesMarkedShareable(): void
    {
        $this->applyCharges([
            self::item('ebed', 'Ebéd', '3500'),
            self::item('emp', 'ÉMP', '20000', shareable: true),
            self::item('ejjel', 'Éjszaka', '10000', 'number', true),
        ]);

        // A consent counts once, a whole number n times; the lunch is not shareable.
        $anna = $this->registerWith('00A0', ['ebed' => '1', 'emp' => '1', 'ejjel' => '2']);
        self::assertSame('40000', self::whole($this->extras->shareableOwed($this->facts($anna), Currency::HUF)));

        // Nothing chosen, and an answer of 0, owe nothing for the shareable charges.
        $bence = $this->registerWith('00A2', []);
        self::assertSame('0', self::whole($this->extras->shareableOwed($this->facts($bence), Currency::HUF)));
        $csilla = $this->registerWith('00A5', ['emp' => '0', 'ejjel' => '0']);
        self::assertSame('0', self::whole($this->extras->shareableOwed($this->facts($csilla), Currency::HUF)));

        // The non-shareable lunch alone never reaches the share.
        $lunch = $this->registerWith('01A1', ['ebed' => '1']);
        self::assertSame('0', self::whole($this->extras->shareableOwed($this->facts($lunch), Currency::HUF)));
        self::assertSame('3500', $this->balance($lunch));
    }

    public function testShareableOwedReadsTheProposedChargesOfAPreview(): void
    {
        $this->applyCharges([self::item('emp', 'ÉMP', '20000')]);
        $key = $this->registerWith('00A0', ['emp' => '1']);
        self::assertSame('0', $this->whole($this->extras->shareableOwed($this->facts($key), Currency::HUF)));

        // Switching `shareable` on: the preview reads it before the apply does.
        $proposed = $this->extras->propose($this->event, [self::item('emp', 'ÉMP', '20000', shareable: true)])->charges;
        self::assertSame(
            '20000',
            $this->whole($this->extras->shareableOwed($this->facts($key), Currency::HUF, $proposed))
        );
        self::assertSame('0', $this->whole($this->extras->shareableOwed($this->facts($key), Currency::HUF)));
    }

    public function testEachChargeLineIsNamedWithItsOwnLabelAndARemovedOnesWithNothing(): void
    {
        $this->applyCharges([self::item('ebed', 'Ebéd', '3500'), self::item('ejjel', 'Éjszaka', '1000', 'number')]);
        $anna = $this->registerWith('00A0', ['ebed' => '1', 'ejjel' => '2']);

        $names = (new LineNames())->of($anna, [
            new Subject(Materializer::SOURCE, null, 'extras:ebed'),
            new Subject(Materializer::SOURCE, null, 'extras:ejjel'),
            new Subject(Materializer::SOURCE, null, 'extras:korabbi'),
        ]);

        self::assertSame([LineName::COMPONENT, 'Ebéd'], [$names['extras:ebed']->type, $names['extras:ebed']->label]);
        self::assertSame('Éjszaka', $names['extras:ejjel']->label);
        // A charge no longer in the event's settings names nothing, as before.
        self::assertSame(LineName::FEE, $names['extras:korabbi']->type);
    }
}
