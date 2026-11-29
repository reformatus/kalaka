<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Pricing;

use Kalaka\Events\Api\Events;
use Kalaka\Foundation\Api\Actor\SystemActor;
use Kalaka\Forms\Api\Forms;
use Kalaka\Ledger\RecordCharge;
use Kalaka\Pricing\Api\DraftFee;
use Kalaka\Pricing\Api\FeeComposer;
use Kalaka\Pricing\CoreFeeComponents;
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
}
