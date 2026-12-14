<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Support\Offers;

use Kalaka\Events\Api\Events;
use Kalaka\Forms\Api\Forms;
use Kalaka\Forms\Api\ValidatedAnswers;
use Kalaka\Foundation\Api\Actor\CliActor;
use Kalaka\Foundation\Api\Error\InvalidInput;
use Kalaka\Foundation\Api\Error\RuleViolation;
use Kalaka\Foundation\Evaluation\EvaluateRegistration;
use Kalaka\ParticipantFields\Api\ParticipantFields;
use Kalaka\Pricing\Api\DraftFee;
use Kalaka\Pricing\Api\ProposedMoneySettings;
use Kalaka\Registrations\Api\ItemChosen;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\RegistrationStatus;
use Kalaka\Support\Directory\SaveDirectoryNode;
use Kalaka\Support\Offers\OfferClaims;
use Kalaka\Support\Offers\SupportComponent;
use Kalaka\Support\Picker\CongregationFieldType;

/**
 * #379: an offer marked automatic is granted by the congregation answer alone. The directory is synthetic
 * (a body, two districts and three parishes under them, one other root), the amounts invented. "Under the
 * node" is the stored snapshot's path containing the offer's node, the node itself included.
 */
final class AutomaticOffersTest extends OffersTestCase
{
    /** @var array<string, int> node external ID → id */
    private array $ids = [];

    /** @var array<string, list<string>> node external ID → its path's external IDs, root first */
    private array $paths = [
        'BODY-1' => ['BODY-1'],
        'DIST-1' => ['BODY-1', 'DIST-1'],
        'DIST-2' => ['BODY-1', 'DIST-2'],
        'PAR-1' => ['BODY-1', 'DIST-1', 'PAR-1'],
        'PAR-2' => ['BODY-1', 'DIST-1', 'PAR-2'],
        'PAR-3' => ['BODY-1', 'DIST-2', 'PAR-3'],
        'OTHER-1' => ['OTHER-1'],
    ];

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case names it
    public function set_up(): void
    {
        parent::set_up();
        $this->node('BODY-1', null, 'Body', 'Synthetic Body');
        $this->node('DIST-1', 'BODY-1', 'District', 'Synthetic District One');
        $this->node('DIST-2', 'BODY-1', 'District', 'Synthetic District Two');
        $this->node('PAR-1', 'DIST-1', 'Parish', 'Synthetic Parish One');
        $this->node('PAR-2', 'DIST-1', 'Parish', 'Synthetic Parish Two');
        $this->node('PAR-3', 'DIST-2', 'Parish', 'Synthetic Parish Three');
        $this->node('OTHER-1', null, 'Body', 'Synthetic Other Body');
        $this->congregationField('gyulekezet');
    }

    private function node(string $externalId, ?string $parent, string $type, string $name): void
    {
        $result = $this->runner->run(new SaveDirectoryNode(), [
            'external_id' => $externalId,
            'parent_external_id' => $parent,
            'type' => $type,
            'name' => $name,
            'aliases' => [],
            'active' => true,
        ], new CliActor(null));
        self::assertIsArray($result);
        $this->ids[$externalId] = (int) $result['id'];
    }

    private function congregationField(string $key): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_participant_fields', [
            'event_id' => $this->event,
            'field_key' => $key,
            'version' => 1,
            'type' => CongregationFieldType::BLOCK_NAME,
            'title' => $key,
            'source' => 'form',
            'declared_by' => null,
            'created_at' => '2026-11-13 08:00:00.000000',
            'updated_at' => '2026-11-13 08:00:00.000000',
            'position' => 0,
            'form_writable' => 1,
        ]);
    }

    /** The stored answer for a leaf: its id with the snapshot of its path, as the picker stores it. */
    private function snapshot(string $leaf): string
    {
        $types = ['BODY-1' => 'Body', 'DIST-1' => 'District', 'DIST-2' => 'District',
            'PAR-1' => 'Parish', 'PAR-2' => 'Parish', 'PAR-3' => 'Parish', 'OTHER-1' => 'Body'];
        $path = [];
        foreach ($this->paths[$leaf] as $ext) {
            $path[] = ['ext' => $ext, 'type' => $types[$ext]];
        }

        return CongregationFieldType::encode($this->ids[$leaf], $path);
    }

    /** A registration (made before any offer exists) whose congregation answer is the leaf's snapshot. */
    private function registerIn(
        string $code,
        string $leaf,
        RegistrationStatus $status = RegistrationStatus::Registered,
        string $field = 'gyulekezet',
    ): RegistrationKey {
        $key = $this->register($code, $status);
        $this->writeValue($key, $field, $this->snapshot($leaf));

        return $key;
    }

    /** @return array<string, mixed> one automatic offer as the settings document carries it */
    private static function automaticOffer(string $key, string $amount, string $node = 'DIST-1'): array
    {
        return self::offer($key, $amount, node: $node) + ['automatic' => true];
    }

    public function testAnEnactedAutomaticOfferGrantsRegisteredOnesUnderTheNodeAndLeavesTheOthers(): void
    {
        // AC2, and trap 1: the registrations exist before the offer is stored, so only the apply path
        // (stored offers, whose node is a row) can grant it; a preview alone would not prove it.
        $under = $this->registerIn('00A0', 'PAR-1');
        $outside = $this->registerIn('00A2', 'PAR-3');
        $waitlisted = $this->registerIn('00A5', 'PAR-2', RegistrationStatus::Waitlisted);
        self::assertSame('30000', $this->balance($under));

        $proposed = $this->offers->propose($this->event, [self::automaticOffer('auto1', '5000')]);
        $rows = [];
        foreach (
            $this->settings->preview(
                $this->event,
                new ProposedMoneySettings(components: [$proposed]),
                new CliActor(null)
            ) as $row
        ) {
            $rows[$row->registration->code] = $row;
        }
        // The preview shows the change before anything is written.
        self::assertSame('30000.00000000', $rows['00A0']->before['participant']->amount());
        self::assertSame('25000.00000000', $rows['00A0']->after['participant']->amount());
        self::assertSame('30000.00000000', $rows['00A2']->after['participant']->amount());
        self::assertSame(RegistrationStatus::Waitlisted, $rows['00A5']->status);
        self::assertSame([], $this->lineSources($under), 'The preview wrote nothing.');

        $report = $this->applyOffers([self::automaticOffer('auto1', '5000')]);
        self::assertSame([], $report->failed());
        self::assertSame(['support:auto1 participant -5000'], $this->lineSources($under));
        self::assertSame('25000', $this->balance($under));
        self::assertSame([], $this->lineSources($outside));
        self::assertSame('30000', $this->balance($outside));
        // A waitlisted registration owes nothing yet; admitted, it gets the line.
        self::assertSame([], $this->lineSources($waitlisted));
        $this->setStatus($waitlisted, RegistrationStatus::Registered);
        self::assertSame(['support:auto1 participant -5000'], $this->lineSources($waitlisted));
        self::assertSame('25000', $this->balance($waitlisted));
    }

    public function testThePricePreviewAndTheSubmitGrantItWithNoCheckbox(): void
    {
        // AC3: no participant field is declared for the offer, and the draft shows the line.
        $this->applyOffers([self::automaticOffer('auto1', '4000')]);
        $fields = [];
        foreach ((new ParticipantFields())->of($this->event) as $field) {
            $fields[$field->key] = $field;
        }
        self::assertArrayNotHasKey('auto1', $fields);
        self::assertArrayNotHasKey('auto1_answer', $fields);

        $participant = (new Forms())->participantFacts($this->event, ['gyulekezet' => $this->snapshot('PAR-1')]);
        $draft = (new DraftFee())->of(
            $this->event,
            $participant->values,
            $participant->kinds,
            $this->utc($this->now)
        );
        self::assertNotNull($draft);
        self::assertSame('26000.00000000', $draft->targets()['participant']->amount());
        self::assertSame('-4000.00000000', $draft->byComponent['support:auto1']['participant']->amount());
        self::assertSame([], $draft->dependsOnAnswer);

        $key = $this->registerIn('00A0', 'PAR-1');
        self::assertSame(['support:auto1 participant -4000'], $this->lineSources($key));
        self::assertSame('26000', $this->balance($key));
    }

    public function testNoLineOutsideTheNodeForNoAnswerAndNoCongregationField(): void
    {
        // AC4: a sibling branch, a node of another tree, no answer at all, and no congregation field.
        $this->applyOffers([self::automaticOffer('auto1', '5000')]);
        $sibling = $this->registerIn('00A0', 'PAR-3');
        $otherTree = $this->registerIn('00A2', 'OTHER-1');
        $noAnswer = $this->register('00A5');
        foreach ([$sibling, $otherTree, $noAnswer] as $key) {
            self::assertSame([], $this->lineSources($key), $key->code);
            self::assertSame('30000', $this->balance($key), $key->code);
        }

        // An event with no congregation field: the field goes, then the same apply path grants nothing.
        global $wpdb;
        $wpdb->delete($wpdb->prefix . 'kalaka_participant_fields', [
            'event_id' => $this->event,
            'field_key' => 'gyulekezet',
        ]);
        $orphan = $this->register('00A8');
        $this->writeValue($orphan, 'gyulekezet', $this->snapshot('PAR-1'));
        self::assertSame([], $this->lineSources($orphan));
        self::assertSame('30000', $this->balance($orphan));
    }

    public function testTheNodeItselfIncludedButANodeBelowTheAnswerNot(): void
    {
        // AC4's "a node above the offer's": the offer hangs on PAR-1, the answer is elsewhere below DIST-1.
        $this->applyOffers([self::automaticOffer('leaf', '3000', 'PAR-1')]);
        $atNode = $this->registerIn('00A0', 'PAR-1');
        $beside = $this->registerIn('00A2', 'PAR-2');

        self::assertSame(['support:leaf participant -3000'], $this->lineSources($atNode));
        self::assertSame([], $this->lineSources($beside));
        self::assertSame('30000', $this->balance($beside));
    }

    public function testASecondCongregationFieldAlsoGrantsAndOnlyOnce(): void
    {
        // D9: a match in any congregation field grants the offer once.
        $this->congregationField('gyulekezet2');
        $this->applyOffers([self::automaticOffer('auto1', '5000')]);
        $key = $this->registerIn('00A0', 'PAR-3');
        $this->writeValue($key, 'gyulekezet2', $this->snapshot('PAR-1'));
        self::assertSame(['support:auto1 participant -5000'], $this->lineSources($key));

        $this->writeValue($key, 'gyulekezet', $this->snapshot('PAR-2'));
        self::assertSame(['support:auto1 participant -5000'], $this->lineSources($key));
        self::assertSame('25000', $this->balance($key));
    }

    public function testTheLineIsCappedAtTheFeeAndTogetherWithASelectedOfferNeverAboveIt(): void
    {
        // AC5: below the fee the line equals the fee; a fee of 0 gets no line.
        $this->setPrice('3000');
        $this->applyOffers([self::automaticOffer('auto1', '5000')]);
        $key = $this->registerIn('00A0', 'PAR-1');
        self::assertSame(['support:auto1 participant -3000'], $this->lineSources($key));
        self::assertSame('0', $this->balance($key));

        $this->setPrice('0');
        $free = $this->registerIn('00A2', 'PAR-1');
        self::assertSame([], $this->lineSources($free));
        self::assertSame('0', $this->balance($free));
    }

    public function testAutomaticAndSelectedTogetherCapInTheOffersOrder(): void
    {
        // AC5: the two together never exceed the fee, the earlier offer first.
        $this->applyOffers([self::automaticOffer('auto1', '20000'), self::offer('masik', '15000')]);
        $key = $this->registerSelecting('00A0', 'masik');
        $this->writeValue($key, 'gyulekezet', $this->snapshot('PAR-1'));

        self::assertSame(
            ['support:auto1 participant -20000', 'support:masik participant -10000'],
            $this->lineSources($key)
        );
        self::assertSame('0', $this->balance($key));
    }

    public function testAChangedCongregationAnswerTakesAndRestoresTheLine(): void
    {
        // AC6: staff change the answer from under the node to outside it, and back.
        $this->applyOffers([self::automaticOffer('auto1', '5000')]);
        $key = $this->registerIn('00A0', 'PAR-1');
        self::assertSame('25000', $this->balance($key));

        $this->writeValue($key, 'gyulekezet', $this->snapshot('PAR-3'));
        self::assertSame([], $this->lineSources($key));
        self::assertSame('30000', $this->balance($key));

        $this->writeValue($key, 'gyulekezet', $this->snapshot('PAR-2'));
        self::assertSame(['support:auto1 participant -5000'], $this->lineSources($key));
        self::assertSame('25000', $this->balance($key));
    }

    public function testARetiredFieldAndADeactivatedNodeStillGrant(): void
    {
        // D9: a retired field's stored answer still counts, and a node switched off since keeps granting.
        global $wpdb;
        $this->applyOffers([self::automaticOffer('auto1', '5000')]);
        $key = $this->registerIn('00A0', 'PAR-1');

        $wpdb->update(
            $wpdb->prefix . 'kalaka_participant_fields',
            ['retired_at' => '2026-11-14 08:00:00.000000'],
            ['event_id' => $this->event, 'field_key' => 'gyulekezet']
        );
        $this->runner->run(new SaveDirectoryNode(), [
            'external_id' => 'PAR-1',
            'parent_external_id' => 'DIST-1',
            'type' => 'Parish',
            'name' => 'Synthetic Parish One',
            'aliases' => [],
            'active' => false,
        ], new CliActor(null));
        $this->runner->run(
            new EvaluateRegistration(),
            ['event_id' => $key->eventId, 'code' => $key->code],
            new CliActor(null)
        );

        self::assertSame(['support:auto1 participant -5000'], $this->lineSources($key));
        self::assertSame('25000', $this->balance($key));
    }

    public function testAReimportedDirectoryKeepsTheStoredPathAndTheAmount(): void
    {
        // AC7: the leaf moves to the other district in the directory; the stored snapshot does not move.
        $this->applyOffers([self::automaticOffer('auto1', '5000')]);
        $key = $this->registerIn('00A0', 'PAR-1');
        self::assertSame('25000', $this->balance($key));
        $lines = $this->lineCount();

        $this->node('PAR-1', 'DIST-2', 'Parish', 'Synthetic Parish One');
        $this->runner->run(
            new EvaluateRegistration(),
            ['event_id' => $key->eventId, 'code' => $key->code],
            new CliActor(null)
        );

        self::assertSame(['support:auto1 participant -5000'], $this->lineSources($key));
        self::assertSame('25000', $this->balance($key));
        self::assertSame($lines, $this->lineCount());
    }

    public function testAutomaticWithARequestOrALimitIsRefusedAndNothingIsSaved(): void
    {
        // AC8/D6.
        $this->applyOffers([self::offer('diak', '5000')]);
        $bad = [
            'automatic with a request' => [self::offer('auto1', '5000', request: true) + ['automatic' => true]],
            'automatic with a limit' => [self::offer('auto1', '5000', limit: 5) + ['automatic' => true]],
            'automatic with a limit of zero' => [self::offer('auto1', '5000', limit: 0) + ['automatic' => true]],
        ];
        foreach ($bad as $what => $offers) {
            try {
                $this->applyOffers($offers);
                self::fail('Accepted: ' . $what);
            } catch (InvalidInput) {
                self::assertSame(['diak'], array_map(
                    static fn ($offer): string => $offer->key,
                    $this->offers->offers($this->event)
                ), $what);
            }
        }
        $price = $this->settings->fixedPrice($this->event);
        self::assertTrue($price !== null && $price->isEqualTo($this->huf('30000')));
    }

    public function testTurningASelectedOfferAutomaticIsRefusedLikeRemovingIt(): void
    {
        // AC9/D7: today's refusal, nothing saved.
        $this->applyOffers([self::offer('diak', '5000')]);
        $key = $this->registerSelecting('00A0', 'diak');
        self::assertSame('25000', $this->balance($key));

        try {
            $this->applyOffers([self::offer('diak', '5000') + ['automatic' => true]]);
            self::fail('The save went through.');
        } catch (RuleViolation $refused) {
            self::assertInstanceOf(ItemChosen::class, $refused);
            self::assertSame('kalaka_item_chosen', $refused->errorCode());
        }
        $stored = $this->offers->offers($this->event);
        self::assertCount(1, $stored);
        self::assertFalse($stored[0]->automatic);
        self::assertSame('25000', $this->balance($key));
    }

    public function testTurningAutomaticOffRemovingItOrChangingItIsAnOrdinaryPriceChange(): void
    {
        // D7's other half: off, out, or a new amount/node all go through preview and apply.
        $this->applyOffers([self::automaticOffer('auto1', '5000')]);
        $key = $this->registerIn('00A0', 'PAR-1');
        self::assertSame('25000', $this->balance($key));

        $this->applyOffers([self::offer('auto1', '5000')]);
        self::assertSame([], $this->lineSources($key));
        self::assertSame('30000', $this->balance($key));

        $this->applyOffers([self::automaticOffer('auto1', '7000')]);
        self::assertSame('23000', $this->balance($key));

        $this->applyOffers([]);
        self::assertSame([], $this->offers->offers($this->event));
        self::assertSame('30000', $this->balance($key));
    }

    public function testAnAutomaticOfferIsRemovedThoughARegistrationStillTicksItsOldConsent(): void
    {
        // D7: the consent of the offer's selected days may stay on the form; ticking it selects nothing.
        $this->applyOffers([self::offer('diak', '5000')]);
        $this->applyOffers([self::automaticOffer('diak', '5000')]);
        $key = $this->registerSelecting('00A0', 'diak');

        $this->applyOffers([]);

        self::assertSame([], $this->offers->offers($this->event));
        self::assertSame('30000', $this->balance($key));
    }

    public function testAutomaticClaimsNoSeatAndHasNoPool(): void
    {
        // Trap 3: a stored `1` for a since-automatic offer takes no seat, and no pool variable exists for it.
        $this->applyOffers([self::automaticOffer('auto1', '5000'), self::offer('diak', '3000')]);
        $event = (new Events())->find($this->event) ?? throw new \LogicException();
        $answers = new ValidatedAnswers(['auto1' => '1', 'diak' => '1'], ['auto1' => '1', 'diak' => '1']);

        $claims = (new OfferClaims())->claims($event, $answers);
        self::assertSame(['diak'], array_map(static fn ($claim): string => $claim->fieldKey, $claims));
        $pools = (new OfferClaims())->pools($event);
        self::assertSame(['diak'], array_map(static fn ($entry): string => $entry->fieldKey, $pools));
    }

    public function testTheSettingsPrintAutomaticAlwaysAndApplyBackUnchanged(): void
    {
        // AC10/D1: always printed, and a file without it means not automatic.
        $this->applyOffers([self::offer('diak', '5000'), self::automaticOffer('auto1', '7000')]);

        $component = new SupportComponent();
        $shown = $component->settingsToArray($this->event);
        self::assertSame(
            [false, true],
            array_map(static fn (array $offer): bool => $offer['automatic'], $shown['offers'])
        );
        $component->settingsFromArray($this->event, $shown);

        $proposed = $this->offers->propose($this->event, [self::offer('diak', '5000')]);
        self::assertFalse($proposed->offers[0]->automatic);
        self::assertSame(
            [false, true],
            array_map(static fn ($offer): bool => $offer->automatic, $this->offers->offers($this->event))
        );
    }
}
