<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Pricing;

use Kalaka\Events\Api\Events;
use Kalaka\Extras\Api\Extras;
use Kalaka\Foundation\Api\Actor\CliActor;
use Kalaka\Foundation\Api\Actor\SystemActor;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Forms\Api\Forms;
use Kalaka\Forms\PricePreviewMarkup;
use Kalaka\Ledger\Api\Payer;
use Kalaka\Ledger\RecordCharge;
use Kalaka\Pricing\Api\ComposedFee;
use Kalaka\Pricing\Api\DraftFee;
use Kalaka\Pricing\Api\FeeComponentFailed;
use Kalaka\Pricing\Api\FeeComponentInput;
use Kalaka\Pricing\Api\FeeStage;
use Kalaka\Pricing\Api\FeeTargets;
use Kalaka\Pricing\Api\ProposedMoneySettings;
use Kalaka\Pricing\CoreFeeComponents;
use Kalaka\Pricing\FeeComposer;
use Kalaka\Registrations\Api\Registrations;

/**
 * S75: the draft's read-only composition is the submit's composition over the same answers, and it reads
 * nothing a real registration stored (the manual fees, the seats it holds).
 */
final class DraftFeeTest extends PricingTestCase
{
    private function forms(): Forms
    {
        return new Forms();
    }

    public function testADraftsCompositionIsTheRegistrationsCompositionForTheSameAnswers(): void
    {
        $this->declareParticipantField($this->event, 'price_tier', [['value' => 'korai', 'label' => 'Korai']]);
        $components = new CoreFeeComponents([new TierComponent('10000', 'tier', true)]);
        $key = $this->register('00A0');
        $this->writeValue($key, 'price_tier', 'korai');
        $event = (new Events())->find($this->event) ?? throw new \LogicException();
        $now = $this->utc($this->now);

        $facts = (new Registrations())->factsOf($key, $event, $now) ?? throw new \LogicException();
        $submitted = (new FeeComposer())->compose($facts, $event->currency, $now, $components->list());

        $participant = $this->forms()->participantFacts($this->event, ['price_tier' => 'korai']);
        $draft = (new DraftFee(components: $components))->of(
            $this->event,
            $participant->values,
            $participant->kinds,
            $now
        );
        self::assertNotNull($draft);
        self::assertEquals($submitted, $draft->byComponent);
        self::assertSame('10000.00000000', $draft->targets()['participant']->amount());
    }

    public function testADraftReadsNeitherAManualFeeNorTheRegistrationWithThePlaceholderCode(): void
    {
        $this->declareParticipantField($this->event, 'price_tier', [['value' => 'korai', 'label' => 'Korai']]);
        $components = new CoreFeeComponents([new TierComponent('10000', 'tier', true)]);
        $participant = $this->forms()->participantFacts($this->event, ['price_tier' => 'korai']);
        $now = $this->utc($this->now);

        $before = (new DraftFee(components: $components))->of(
            $this->event,
            $participant->values,
            $participant->kinds,
            $now
        );
        $key = $this->register(DraftFee::PLACEHOLDER_CODE);
        $this->runner->run(new RecordCharge(), [
            'event_id' => $this->event,
            'code' => $key->code,
            'amount' => '3000',
            'currency' => 'HUF',
            'title' => 'Teszt kirándulás',
            'idempotency_key' => 'draft-leak',
        ], new SystemActor());
        $after = (new DraftFee(components: $components))->of(
            $this->event,
            $participant->values,
            $participant->kinds,
            $now
        );

        self::assertNotNull($before);
        self::assertNotNull($after);
        self::assertEquals($before->targets(), $after->targets());
    }

    public function testABlockedEventSaysItCannotSayInsteadOfComposingWithoutTheComponent(): void
    {
        // The support component writes its line, then it is no longer registered.
        $this->useComponents(new SupportComponent('2000'));
        $this->setPrice('10000');
        $this->register('00A0');
        $this->useComponents();
        $participant = $this->forms()->participantFacts($this->event, []);

        try {
            (new DraftFee())->of($this->event, $participant->values, $participant->kinds, $this->utc($this->now));
            self::fail('The draft composed a blocked event.');
        } catch (FeeComponentFailed $failed) {
            self::assertSame('support', $failed->componentId);
        }
        self::assertStringContainsString('Az összeg most nem számítható ki.', PricePreviewMarkup::cannotSay());
    }

    /**
     * The draft composition of the answers, over the given components (core's and the share's, else core's).
     *
     * @param array<string, string> $answers field key → the answer
     */
    private function draft(array $answers, ?CoreFeeComponents $components = null): ComposedFee
    {
        $participant = $this->forms()->participantFacts($this->event, $answers);
        $draft = (new DraftFee(components: $components ?? new CoreFeeComponents()))->of(
            $this->event,
            $participant->values,
            $participant->kinds,
            $this->utc($this->now)
        );
        self::assertNotNull($draft);

        return $draft;
    }

    /** @return array<string, mixed> an extra charge as the money settings document carries it */
    private static function charge(string $key, string $label, string $amount, bool $shareable): array
    {
        return ['key' => $key, 'label' => $label, 'amount' => $amount, 'shareable' => $shareable];
    }

    /**
     * Saves the event's extra charges through a money settings apply (`ShareTest`'s own helper).
     *
     * @param list<array<string, mixed>> $charges
     */
    private function applyExtras(array $charges): void
    {
        $report = $this->settings->apply(
            $this->event,
            new ProposedMoneySettings(components: [(new Extras())->propose($this->event, $charges)]),
            new CliActor(null)
        );
        self::assertSame([], $report->failed());
    }

    public function testTheDraftFullShareMovesAShareableExtraChargeToTheCongregation(): void
    {
        $this->setPrice('44500');
        $this->applyExtras([self::charge('emp', 'ÉMP', '20000', true)]);
        // `Kalaka\Share`'s `full` mode, as the core suite's share double stands in for it: the congregation
        // takes the whole share base, here the 44 500 Ft base price and the 20 000 Ft ÉMP (the double takes at
        // most the base it reads). The share plugin is not loaded in core's suite.
        $components = new CoreFeeComponents([new ShareComponent('64500')]);

        $draft = $this->draft(['emp' => '1'], $components);
        self::assertSame('20000.00000000', $draft->byComponent['extras:emp']['participant']->amount());
        self::assertSame('-64500.00000000', $draft->byComponent['share']['participant']->amount());
        self::assertSame('64500.00000000', $draft->byComponent['share']['congregation']->amount());
        // The charge moves with the base price: the participant owes nothing, the congregation 64 500 Ft.
        self::assertSame('0.00000000', $draft->targets()['participant']->amount());
        self::assertSame('64500.00000000', $draft->targets()['congregation']->amount());

        $html = PricePreviewMarkup::html($draft);
        // Each payer's group: a section headed with the payer kind's own label, the lines, then the total.
        self::assertStringContainsString('<h3 class="kalaka-money-payer-heading">Jelentkező</h3>', $html);
        self::assertStringContainsString('<dt>Részvételi díj</dt>', $html);
        self::assertStringContainsString('<dt>ÉMP</dt>', $html);
        self::assertStringContainsString(
            '<dt>Díj</dt><dd>' . "\u{2212}" . '64' . "\u{00A0}" . '500' . "\u{00A0}" . 'Ft</dd>',
            $html
        );
        self::assertStringContainsString('Fizetendő összeg:</dt><dd>0' . "\u{00A0}" . 'Ft</dd>', $html);
        self::assertStringContainsString(
            'Gyülekezeti hozzájárulás:</dt><dd>64' . "\u{00A0}" . '500' . "\u{00A0}" . 'Ft</dd>',
            $html
        );

        // The same ÉMP not shareable stays the participant's: the draft then moves 20 000 Ft fewer to the
        // congregation, the amount this test is about.
        $this->applyExtras([self::charge('emp', 'ÉMP', '20000', false)]);
        $plain = $this->draft(['emp' => '1'], $components);
        self::assertSame('20000.00000000', $plain->targets()['participant']->amount());
        self::assertSame('44500.00000000', $plain->targets()['congregation']->amount());
    }

    public function testTheSecondCompositionAlsoNamesTheLinesAnUnansweredRequestMoves(): void
    {
        $this->setPrice('10000');
        // A support offer that needs its request: composed as granted in the preview, absent without the grant.
        $offer = new ClosureComponent(
            'support',
            FeeStage::Support,
            static fn (FeeComponentInput $input): FeeTargets => $input->assumeGranted
                ? new FeeTargets([Payer::PARTICIPANT => Money::of('-2000', $input->currency)])
                : FeeTargets::none(),
        );

        $draft = $this->draft([], new CoreFeeComponents([$offer]));

        self::assertSame('-2000.00000000', $draft->byComponent['support']['participant']->amount());
        self::assertSame(['participant'], $draft->dependsOnAnswer);
        self::assertSame(['support'], $draft->linesDependOnAnswer);
    }
}
