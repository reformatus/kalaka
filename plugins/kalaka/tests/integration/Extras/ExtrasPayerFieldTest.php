<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Extras;

use Kalaka\Extras\ExtrasComponent;
use Kalaka\Foundation\Api\Error\InvalidInput;
use Kalaka\Foundation\Api\Module\Contributions;
use Kalaka\Ledger\Api\Payer;
use Kalaka\ParticipantFields\Api\ParticipantFields;
use Kalaka\Registrations\Api\ItemChosen;
use Kalaka\Registrations\Api\RegistrationStatus;

/**
 * A charge's payer question (#430): the participant picks who pays the charge — themselves or their sending
 * congregation — each option fixing one payer. The amount stays the charge's rule, a called charge with no
 * payer answer owes nothing on nobody, and either save (the extras', a caller's) refuses the charge with one.
 */
final class ExtrasPayerFieldTest extends ExtrasTestCase
{
    /** @param list<array{value: string, label: string, payer: string}> $options */
    private static function payerField(array $options, string $key = 'ki_fizet'): array
    {
        return [
            'key' => $key,
            'label' => 'Ki fizeti a csomagot?',
            'options' => $options !== []
                ? $options
                : [
                    ['value' => 'en', 'label' => 'Én', 'payer' => Payer::PARTICIPANT],
                    ['value' => 'gyul', 'label' => 'A gyülekezetem', 'payer' => TestPayerKindSource::ID],
                ],
        ];
    }

    /** @param array<string, mixed> $extra */
    private static function charge(array $extra = []): array
    {
        return array_merge(self::item('csomag', 'Csomag', '5000') + ['payer_field' => self::payerField([])], $extra);
    }

    private function applyPayerCharge(): void
    {
        $this->usePayerKind(new TestPayerKindSource());
        $this->applyCharges([self::charge()]);
    }

    public function testTheSaveDeclaresThePayerQuestionAndEachAnswerFixesItsPayer(): void
    {
        $this->applyPayerCharge();

        $fields = [];
        foreach ((new ParticipantFields())->of($this->event) as $field) {
            $fields[$field->key] = $field;
        }
        $question = $fields['ki_fizet'] ?? null;
        self::assertNotNull($question);
        self::assertSame('kalaka/choice-field', $question->type);
        self::assertSame('extension', $question->source);
        self::assertTrue($question->formWritable);
        self::assertTrue($question->moneyRelevant);
        self::assertSame('extras', $question->declaredBy);
        self::assertSame('Ki fizeti a csomagot?', $question->title);
        self::assertSame(
            [
                ['value' => 'en', 'label' => 'Én', 'retired' => false],
                ['value' => 'gyul', 'label' => 'A gyülekezetem', 'retired' => false],
            ],
            $question->options
        );

        $charge = $this->extras->charges($this->event)[0];
        self::assertNotNull($charge->payerField);
        self::assertSame('ki_fizet', $charge->payerField->key);

        $mine = $this->registerWith('00A0', ['csomag' => '1', 'ki_fizet' => 'en']);
        $theirs = $this->registerWith('00A2', ['csomag' => '1', 'ki_fizet' => 'gyul']);
        self::assertSame(
            ['extras:csomag participant 5000 charge:extras:csomag:participant:1'],
            $this->charges($mine)
        );
        self::assertSame(
            ['extras:csomag congregation 5000 charge:extras:csomag:congregation:1'],
            $this->charges($theirs)
        );
    }

    public function testTheShownDocumentAppliesAgainUnchanged(): void
    {
        $this->applyPayerCharge();
        $shown = (new ExtrasComponent())->settingsToArray($this->event);

        self::assertSame([
            'charges' => [[
                'key' => 'csomag',
                'label' => 'Csomag',
                'amount' => '5000',
                'type' => 'consent',
                'shareable' => false,
                'payer' => 'participant',
                'payer_field' => self::payerField([]),
            ]],
        ], $shown);

        $this->applyCharges($shown['charges']);
        self::assertSame('ki_fizet', $this->extras->charges($this->event)[0]->payerField?->key);
    }

    public function testACalledChargeWithNoPayerAnswerOwesNothingOnNobody(): void
    {
        $this->applyPayerCharge();

        $unanswered = $this->registerWith('00A0', ['csomag' => '1']);
        $unknown = $this->registerWith('00A2', ['csomag' => '1', 'ki_fizet' => 'senki']);
        $uncalled = $this->registerWith('00A5', ['csomag' => '0', 'ki_fizet' => 'en']);

        foreach ([$unanswered, $unknown, $uncalled] as $key) {
            self::assertSame([], $this->charges($key), $key->code);
            self::assertSame('0', $this->balance($key), $key->code);
            self::assertSame('0', $this->balance($key, TestPayerKindSource::ID), $key->code);
        }
    }

    public function testChangingAndClearingThePayerAnswerMovesAndReversesTheLine(): void
    {
        $this->applyPayerCharge();
        $anna = $this->registerWith('00A0', ['csomag' => '1', 'ki_fizet' => 'en']);
        self::assertSame('5000', $this->balance($anna));

        $this->writeValue($anna, 'ki_fizet', 'gyul');
        $this->evaluate($anna);
        self::assertSame('0', $this->balance($anna), 'The participant\'s line is reversed.');
        self::assertSame('5000', $this->balance($anna, TestPayerKindSource::ID));

        $this->writeValue($anna, 'ki_fizet', '');
        $this->evaluate($anna);
        self::assertSame('0', $this->balance($anna, TestPayerKindSource::ID), 'Clearing reverses the line.');
        self::assertNotSame(
            [],
            array_filter(
                $this->charges($anna),
                static fn (string $line): bool => str_starts_with($line, 'extras:csomag congregation -5000 ')
            ),
            'The congregation line is reversed by a line of its own.'
        );
    }

    public function testChangingAnOptionsPayerMovesTheLineOnReprice(): void
    {
        $this->applyPayerCharge();
        $anna = $this->registerWith('00A0', ['csomag' => '1', 'ki_fizet' => 'en']);

        $this->applyCharges([self::charge(['payer_field' => self::payerField([
            ['value' => 'en', 'label' => 'Én', 'payer' => TestPayerKindSource::ID],
            ['value' => 'gyul', 'label' => 'A gyülekezetem', 'payer' => Payer::PARTICIPANT],
        ])])]);

        self::assertSame('0', $this->balance($anna));
        self::assertSame('5000', $this->balance($anna, TestPayerKindSource::ID));
    }

    public function testTheCongregationsOptionIsNotTiedToTheShareMode(): void
    {
        $this->usePayerKind(new TestPayerKindSource());
        $this->setPrice('30000');
        $this->applyCharges([self::charge()]);

        $anna = $this->registerWith('00A0', ['csomag' => '1', 'ki_fizet' => 'gyul']);

        self::assertSame('30000', $this->balance($anna), 'The participant pays their own base fee.');
        self::assertSame('5000', $this->balance($anna, TestPayerKindSource::ID));
    }

    public function testTheSaveRefusesEveryMalformedPayerQuestion(): void
    {
        $this->usePayerKind(new TestPayerKindSource());
        $options = self::payerField([])['options'];
        $cases = [
            'shareable with a payer question' => [self::item('csomag', 'Csomag', '5000', shareable: true)
                + ['payer_field' => self::payerField([])]],
            'the payer key is the charge\'s own' => [
                self::charge(['payer_field' => self::payerField($options, 'csomag')]),
            ],
            'the payer key is the donation\'s' => [
                self::charge(['payer_field' => self::payerField($options, 'adomany')]),
            ],
            'the payer key is another charge\'s' => [
                self::item('masik', 'Másik', '100'),
                self::charge(['payer_field' => self::payerField($options, 'masik')]),
            ],
            'a charge key is an earlier payer key' => [
                self::charge(),
                self::item('ki_fizet', 'Ki?', '100'),
            ],
            'two charges share a payer key' => [
                self::charge(),
                self::item('masik', 'Másik', '100') + ['payer_field' => self::payerField($options)],
            ],
            'duplicate option values' => [self::charge(['payer_field' => self::payerField([
                $options[0],
                ['value' => 'en', 'label' => 'Megint én', 'payer' => TestPayerKindSource::ID],
            ])])],
            'one option' => [self::charge(['payer_field' => self::payerField([$options[0]])])],
            'eleven options' => [self::charge(['payer_field' => self::payerField(array_map(
                static fn (int $i): array => [
                    'value' => 'opt' . $i,
                    'label' => 'O' . $i,
                    'payer' => Payer::PARTICIPANT,
                ],
                range(1, 11)
            ))])],
            'a malformed payer key' => [self::charge(['payer_field' => self::payerField($options, 'Ki')])],
            'a malformed option value' => [self::charge(['payer_field' => self::payerField([
                ['value' => 'Én', 'label' => 'Én', 'payer' => Payer::PARTICIPANT],
                $options[1],
            ])])],
        ];
        foreach ($cases as $name => $charges) {
            try {
                $this->extras->propose($this->event, $charges);
                self::fail('The save took: ' . $name);
            } catch (InvalidInput) {
                self::assertSame([], $this->extras->charges($this->event), $name);
            }
        }
    }

    public function testRemovingAHeldPayerAnswerIsRefusedButChangingItsPayerIsAllowed(): void
    {
        $this->applyPayerCharge();
        $this->registerWith('00A0', ['csomag' => '1', 'ki_fizet' => 'en']);
        $options = self::payerField([])['options'];

        $cases = [
            'removing the held option' => [self::charge(['payer_field' => self::payerField([
                $options[1],
                ['value' => 'mas', 'label' => 'Más', 'payer' => Payer::PARTICIPANT],
            ])])],
            'removing the payer question' => [self::item('csomag', 'Csomag', '5000')],
            'changing the payer key' => [self::charge(['payer_field' => self::payerField($options, 'ki2')])],
        ];
        foreach ($cases as $name => $charges) {
            try {
                $this->extras->propose($this->event, $charges);
                self::fail('The save took: ' . $name);
            } catch (ItemChosen) {
                self::assertSame('ki_fizet', $this->extras->charges($this->event)[0]->payerField?->key, $name);
            }
        }

        // Changing the held option's payer is allowed; the re-evaluation moves the line.
        $anna = $this->registerWith('00A2', ['csomag' => '1', 'ki_fizet' => 'en']);
        $this->applyCharges([self::charge(['payer_field' => self::payerField([
            ['value' => 'en', 'label' => 'Én', 'payer' => TestPayerKindSource::ID],
            $options[1],
        ])])]);
        self::assertSame('5000', $this->balance($anna, TestPayerKindSource::ID));
    }

    public function testAWithdrawnRegistrationsPayerAnswerBlocksNothing(): void
    {
        $this->applyPayerCharge();
        $gone = $this->register('00A0', RegistrationStatus::Withdrawn);
        $this->writeValue($gone, 'csomag', '1');
        $this->writeValue($gone, 'ki_fizet', 'en');

        $this->applyCharges([self::item('csomag', 'Csomag', '5000')]);
        self::assertNull($this->extras->charges($this->event)[0]->payerField);
    }

    public function testACallerPointingAtTheChargeRefusesItsPayerQuestion(): void
    {
        $this->usePayerKind(new TestPayerKindSource());
        $with = clone Contributions::current();
        $with->extraChargeCaller(new TestPayerChargeCaller());
        Contributions::record($with);

        try {
            $this->extras->propose($this->event, [self::charge()]);
            self::fail('The save gave a payer question to a pointed charge.');
        } catch (InvalidInput) {
            self::assertSame([], $this->extras->charges($this->event));
        }
    }
}
