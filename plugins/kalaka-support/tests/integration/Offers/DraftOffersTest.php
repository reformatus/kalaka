<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Support\Offers;

use Kalaka\Events\Api\Events;
use Kalaka\Forms\Api\Form;
use Kalaka\Forms\Api\FormPlacement;
use Kalaka\Forms\Api\Forms;
use Kalaka\Forms\EventFormHost;
use Kalaka\Foundation\Api\Actor\SystemActor;
use Kalaka\Foundation\ObjectCache;
use Kalaka\Ledger\RecordCharge;
use Kalaka\Pricing\Api\DraftFee;
use Kalaka\Pricing\CoreFeeComponents;
use Kalaka\Support\Offers\OfferClaims;
use Kalaka\Tests\Integration\Pricing\ShareComponent;

/**
 * S75: the support offers in a draft's composition. A selected offer awaiting its request is composed as if
 * granted, and a second composition without it decides which payer's amount the answer moves; a limited offer
 * reads the form's places left, so it does not apply while the event is full; nothing a real registration
 * stored reaches the preview.
 */
final class DraftOffersTest extends OffersTestCase
{
    private function participant(array $stored): \Kalaka\Forms\Api\ParticipantFacts
    {
        return (new Forms())->participantFacts($this->event, $stored);
    }

    /**
     * The draft of these answers, composed as granted.
     *
     * @param array<string, string> $stored
     * @param array<string, \Kalaka\Forms\Api\Value> $computed the form's pool values (`poolValues()`)
     */
    private function draft(
        array $stored,
        array $computed = [],
        ?CoreFeeComponents $components = null
    ): \Kalaka\Pricing\Api\ComposedFee {
        $participant = $this->participant($stored);

        return (new DraftFee(components: $components))->of(
            $this->event,
            $participant->values,
            $participant->kinds,
            $this->utc($this->now),
            $computed
        ) ?? throw new \LogicException();
    }

    /**
     * The places left of the offers' pools as the registration form's facts read them: what the price preview
     * passes to the draft (`seats_left.<offer key>.1`, 0 while the event is full).
     *
     * @return array<string, \Kalaka\Forms\Api\Value>
     */
    private function poolValues(string ...$offers): array
    {
        $event = (new Events())->find($this->event) ?? throw new \LogicException();
        $facts = (new EventFormHost())->factsFor(
            new Form(1, $this->event, FormPlacement::Registration, null, false, 1),
            $event,
            null,
            $this->utc($this->now),
            null
        );
        $values = [];
        foreach ($offers as $offer) {
            $key = OfferClaims::seatsLeftKey($offer);
            if ($facts->has($key)) {
                $values[$key] = $facts->get($key);
            }
        }

        return $values;
    }

    /** The event's "full" latch, with a capacity, as the seat tests set it: every pool reads 0 then. */
    private function markEventFull(): void
    {
        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'kalaka_events',
            ['capacity' => 1, 'is_full' => 1],
            ['id' => $this->event]
        );
        ObjectCache::clear();
    }

    public function testAPendingOfferIsComposedAsGrantedAndItsPayerIsMarked(): void
    {
        $this->applyOffers([
            self::offer('keret', '5000', true),
            self::offer('szabad', '2000'),
        ]);
        $draft = $this->draft(['keret' => '1', 'szabad' => '1']);

        // Both offers subtract: the one awaiting its request as if granted, in the offers' order.
        self::assertSame('23000.00000000', $draft->targets()['participant']->amount());
        self::assertSame('-5000.00000000', $draft->byComponent['support:keret']['participant']->amount());
        self::assertSame('-2000.00000000', $draft->byComponent['support:szabad']['participant']->amount());
        // Without granting it the participant would owe 28 000: the answer moves that amount.
        self::assertSame(['participant'], $draft->dependsOnAnswer);
        // And the line it moves is the itemised source the preview notes, alone.
        self::assertSame(['support:keret'], $draft->linesDependOnAnswer);
    }

    public function testAPendingOfferIsCappedLikeAnApprovedOne(): void
    {
        // Base 6000, in the offers' order: the request offer takes 5000, the plain one the 1000 left.
        $this->setPrice('6000');
        $this->applyOffers([
            self::offer('keret', '5000', true),
            self::offer('szabad', '2000'),
        ]);
        $draft = $this->draft(['keret' => '1', 'szabad' => '1']);

        self::assertSame('0.00000000', $draft->targets()['participant']->amount());
        self::assertSame('-5000.00000000', $draft->byComponent['support:keret']['participant']->amount());
        self::assertSame('-1000.00000000', $draft->byComponent['support:szabad']['participant']->amount());
        self::assertSame(['participant'], $draft->dependsOnAnswer);
    }

    public function testAPendingOfferMovesTheCongregationAmountAndMarksIt(): void
    {
        // The share on, full mode: the congregation takes the base after support (X' = max(0, min(base, base
        // - support))), so the pending offer moves the congregation's part to 23 000, not the participant's.
        $this->applyOffers([
            self::offer('keret', '5000', true),
            self::offer('szabad', '2000'),
        ]);
        $draft = $this->draft(
            ['keret' => '1', 'szabad' => '1'],
            [],
            new CoreFeeComponents([new ShareComponent('30000')])
        );

        self::assertSame('0.00000000', $draft->targets()['participant']->amount());
        self::assertSame('23000.00000000', $draft->targets()['congregation']->amount());
        self::assertSame(['congregation'], $draft->dependsOnAnswer);
    }

    public function testALimitedOfferAppliesOnlyWhileTheFormsPlacesLeftArePositive(): void
    {
        $this->applyOffers([self::offer('keret', '5000', false, 2)]);
        $pools = $this->poolValues('keret');
        self::assertSame('2', $pools['seats_left.keret.1']->data);
        self::assertSame('25000.00000000', $this->draft(['keret' => '1'], $pools)->targets()['participant']->amount());

        // A full event reads every pool as 0 on a registration form: the limited offer does not apply.
        $this->markEventFull();
        $pools = $this->poolValues('keret');
        self::assertSame('0', $pools['seats_left.keret.1']->data);
        $draft = $this->draft(['keret' => '1'], $pools);
        self::assertSame('30000.00000000', $draft->targets()['participant']->amount());
        self::assertSame([], $draft->dependsOnAnswer);
        self::assertSame([], $draft->linesDependOnAnswer);
    }

    public function testARealRegistrationWithThePlaceholderCodeLeavesTheDraftUnchanged(): void
    {
        $this->applyOffers([self::offer('keret', '5000', true)]);
        $stored = ['keret' => '1'];
        $pools = ['seats_left.keret.1' => \Kalaka\Forms\Api\EventValues::places(2)];
        $before = $this->draft($stored, $pools);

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

        $after = $this->draft($stored, $pools);
        self::assertEquals($before->targets(), $after->targets());
        self::assertSame($before->dependsOnAnswer, $after->dependsOnAnswer);
        self::assertSame($before->linesDependOnAnswer, $after->linesDependOnAnswer);
    }
}
