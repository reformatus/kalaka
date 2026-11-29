<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Support\Offers;

use Kalaka\Foundation\Api\Actor\SystemActor;
use Kalaka\Forms\Api\Forms;
use Kalaka\Ledger\RecordCharge;
use Kalaka\Pricing\Api\DraftFee;
use Kalaka\Pricing\Api\PendingFee;

/**
 * S75: the support offers in a draft's composition. A selected offer awaiting its request is reported pending,
 * never subtracted; a limited offer applies while its pool has a place left; nothing a real registration stored
 * reaches the preview.
 */
final class DraftOffersTest extends OffersTestCase
{
    private function participant(array $stored): \Kalaka\Forms\Api\ParticipantFacts
    {
        return (new Forms())->participantFacts($this->event, $stored);
    }

    public function testASelectedOfferAwaitingItsRequestIsPendingAndNotSubtracted(): void
    {
        $this->applyOffers([
            self::offer('keret', '5000', true, 2),
            self::offer('szabad', '2000'),
        ]);
        $participant = $this->participant(['keret' => '1', 'szabad' => '1']);
        $draft = (new DraftFee())->of(
            $this->event,
            $participant->values,
            $participant->kinds,
            $this->utc($this->now)
        );
        self::assertNotNull($draft);

        // Only the answered offer is subtracted; the one awaiting its request is pending.
        self::assertSame('28000.00000000', $draft->targets()['participant']->amount());
        self::assertCount(1, $draft->pending);
        self::assertInstanceOf(PendingFee::class, $draft->pending[0]);
        self::assertSame('keret', $draft->pending[0]->key);
        self::assertSame('Teszt támogatás keret', $draft->pending[0]->label);
        self::assertSame('5000.00000000', $draft->pending[0]->amount->amount());
    }

    public function testAPendingOfferNeverShrinksALaterOffersLine(): void
    {
        // Base 6000: the request offer (5000) is pending, the plain offer (2000) applies in full, as after a
        // submit; the pending amount is capped by what the line leaves (4000).
        $this->setPrice('6000');
        $this->applyOffers([
            self::offer('keret', '5000', true),
            self::offer('szabad', '2000'),
        ]);
        $participant = $this->participant(['keret' => '1', 'szabad' => '1']);
        $draft = (new DraftFee())->of($this->event, $participant->values, $participant->kinds, $this->utc($this->now));
        self::assertNotNull($draft);

        self::assertSame('4000.00000000', $draft->targets()['participant']->amount());
        self::assertCount(1, $draft->pending);
        self::assertSame('4000.00000000', $draft->pending[0]->amount->amount());
    }

    public function testARealRegistrationWithThePlaceholderCodeLeavesTheDraftUnchanged(): void
    {
        $this->applyOffers([self::offer('keret', '5000', true, 2)]);
        $participant = $this->participant(['keret' => '1']);
        $now = $this->utc($this->now);
        $before = (new DraftFee())->of($this->event, $participant->values, $participant->kinds, $now);
        self::assertNotNull($before);

        // A real registration under the placeholder code itself, with a manual fee and the offer's held seat.
        $key = $this->register(DraftFee::PLACEHOLDER_CODE);
        $this->writeValue($key, 'keret', '1');
        $this->holdSeat($key, 'keret');
        $this->runner->run(new RecordCharge(), [
            'event_id' => $this->event,
            'code' => $key->code,
            'amount' => '3000',
            'currency' => 'HUF',
            'title' => 'Teszt kirándulás',
            'idempotency_key' => 'draft-offer-leak',
        ], new SystemActor());

        $after = (new DraftFee())->of($this->event, $participant->values, $participant->kinds, $now);
        self::assertNotNull($after);
        self::assertEquals($before->targets(), $after->targets());
        self::assertEquals($before->pending, $after->pending);
    }
}
