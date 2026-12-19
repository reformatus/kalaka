<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Forms;

use Kalaka\Events\Api\Events;
use Kalaka\Extras\Charges\SetExtraCharges;
use Kalaka\Extras\Donation\DonationComponent;
use Kalaka\Forms\Api\FormCaching;
use Kalaka\Forms\Api\PricePreview;
use Kalaka\Forms\Api\Value;
use Kalaka\Forms\Engine\FormPage;
use Kalaka\Forms\Engine\Rest\FormRoutes;
use Kalaka\Forms\EventFormHost;
use Kalaka\Forms\PricePreviewMarkup;
use Kalaka\Foundation\Api\Actor\CliActor;
use Kalaka\Foundation\Api\Audit\Subject;
use Kalaka\Foundation\Api\Error\SystemFailure;
use Kalaka\Foundation\Api\Module\Contributions;
use Kalaka\Foundation\Api\Money\Currency;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Foundation\Api\UseCase\Context;
use Kalaka\Foundation\Api\UseCase\Runner;
use Kalaka\Ledger\Api\Payer;
use Kalaka\ParticipantFields\Api\ParticipantField;
use Kalaka\ParticipantFields\Api\ParticipantFields;
use Kalaka\Pricing\Api\ComposedFee;
use Kalaka\Pricing\Api\DraftFee;
use Kalaka\Pricing\Api\FeeComponent;
use Kalaka\Pricing\Api\FeeComponentInput;
use Kalaka\Pricing\Api\FeeStage;
use Kalaka\Pricing\Api\FeeTargets;
use Kalaka\Pricing\Api\LineNames;
use Kalaka\Pricing\Api\Materializer;
use Kalaka\Pricing\Api\NamedFeeComponent;
use Kalaka\Pricing\CoreFeeComponents;
use Kalaka\Pricing\ManualFees;
use Kalaka\Registrations\Api\RegistrationFacts;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\RegistrationStatus;
use Kalaka\Tests\Integration\Extras\TestPayerKindSource;
use Kalaka\Tests\Integration\Foundation\AdminProbe;
use Kalaka\Tests\Integration\Pricing\TierComponent;
use WP_REST_Response;

/**
 * S75: the price preview block, and `core/columns` held fully. The typical IVK page: one two-column row, the
 * questions on the left and the money block on the right.
 */
final class PricePreviewTest extends FormsTestCase
{
    /** The preview block as the build registers it (`Blocks/price-preview/render.php`). */
    private function registerPreviewBlock(): void
    {
        if (\WP_Block_Type_Registry::get_instance()->is_registered(PricePreview::BLOCK)) {
            return;
        }
        register_block_type(PricePreview::BLOCK, [
            'api_version' => 3,
            'attributes' => [],
            'render_callback' => static fn (): string => FormPage::pricePreviewBlock(),
        ]);
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case names it
    public function set_up(): void
    {
        parent::set_up();
        Runner::publish($this->runner);
        $this->registerPreviewBlock();
        $GLOBALS['wp_rest_server'] = null;
    }

    private const PREVIEW = '<!-- wp:kalaka/price-preview /-->';

    /** One `core/columns` row with two `core/column`s: the questions left, the money block right. */
    private function twoColumns(string $left, string $right): string
    {
        return '<!-- wp:columns --><div class="wp-block-columns"><!-- wp:column -->'
            . '<div class="wp-block-column">' . $left . '</div><!-- /wp:column -->'
            . '<!-- wp:column --><div class="wp-block-column">' . $right . '</div><!-- /wp:column -->'
            . '</div><!-- /wp:columns -->';
    }

    /** A page of a multi-page form, as the form page block marks it. */
    private function page(string $inner): string
    {
        return '<!-- wp:kalaka/form-page -->' . $inner . '<!-- /wp:kalaka/form-page -->';
    }

    /** @param array<string, mixed> $condition */
    private function branch(string $name, array $condition, string $inner): string
    {
        return '<!-- wp:kalaka/' . $name . ' ' . wp_json_encode(['condition' => $condition]) . ' -->'
            . $inner . '<!-- /wp:kalaka/' . $name . ' -->';
    }

    /** @return array<string, mixed> */
    private function equals(string $key, string $value): array
    {
        return ['match' => 'all', 'items' => [['key' => $key, 'operator' => 'equals', 'value' => $value]]];
    }

    private function openForm(string $content): int
    {
        return $this->insertForm($content, ['kalaka_event_id' => $this->published()]);
    }

    private function render(int $formId): string
    {
        return render_block([
            'blockName' => FormCaching::BLOCK,
            'attrs' => ['formId' => $formId],
            'innerBlocks' => [],
            'innerHTML' => '',
            'innerContent' => [],
        ]);
    }

    /** @param array<array-key, mixed>|string $body */
    private function post(int $form, string $what, array|string $body): WP_REST_Response
    {
        $request = new \WP_REST_Request('POST', '/' . FormRoutes::NAMESPACE . '/forms/' . $form . '/' . $what);
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(is_string($body) ? $body : (string) wp_json_encode($body));

        return rest_do_request($request);
    }

    /** @return array<string, mixed> */
    private function data(WP_REST_Response $response): array
    {
        $data = $response->get_data();
        self::assertIsArray($data);

        return $data;
    }

    /** The preview block's own markup: its wrapper `div` and everything it holds, found by balanced `div` tags. */
    private function previewOf(string $html): string
    {
        self::assertSame(
            1,
            preg_match('#<div[^>]*data-kalaka-preview[^>]*>#', $html, $opening, PREG_OFFSET_CAPTURE)
        );
        $body = substr($html, $opening[0][1]);
        preg_match_all('#</?div\b[^>]*>#', $body, $tags, PREG_OFFSET_CAPTURE);
        $depth = 0;
        foreach ($tags[0] as [$tag, $at]) {
            $depth += str_starts_with($tag, '</') ? -1 : 1;
            if ($depth === 0) {
                return substr($body, 0, $at + strlen($tag));
            }
        }
        self::fail('The preview wrapper is not closed.');
    }

    public function testAFieldInsideAColumnIsParsedValidatedAndPrefilled(): void
    {
        $left = $this->slotFields()
            . $this->field('choice', 'mode', ['options' => [
                ['value' => 'with', 'label' => 'Megjegyzéssel'],
                ['value' => 'plain', 'label' => 'Megjegyzés nélkül'],
            ]])
            . $this->branch('if', $this->equals('mode', 'with'), $this->field('text', 'note'));
        $form = $this->openForm($this->page($this->twoColumns($left, self::PREVIEW)));
        $definition = $this->forms->definition($this->readForm($form));
        self::assertSame(
            ['name', 'email', 'mode', 'note'],
            array_map(static fn (\Kalaka\Forms\Api\FormField $field): string => $field->key, $definition->fields)
        );

        // Prefill reaches a field inside a column inside a condition block, as it does at the top level.
        $page = (new FormPage(new PrefillingHost(new EventFormHost(), ['note' => 'Előre'])))->open($form);
        self::assertStringContainsString('name="note"', $page->content);
        self::assertStringContainsString('value="Előre"', $page->content);

        // Submit validation walks it, and its answer is kept.
        $event = (new Events())->find($this->readForm($form)->eventId) ?? throw new \LogicException();
        $now = Runner::current()->clock()->now();
        $validated = $this->forms->validate(
            $definition,
            ['name' => 'Teszt Elek', 'email' => 'teszt@example.org', 'mode' => 'with', 'note' => 'Megjegyzés'],
            $this->forms->submitFacts($this->readForm($form), $event, false, $now, null)
        );
        self::assertSame('Megjegyzés', $validated->stored()['note']);
    }

    public function testThePreviewInItsColumnAndTheRefetchGiveTheSameMarkup(): void
    {
        $form = $this->openForm($this->page($this->twoColumns($this->slotFields(), self::PREVIEW)));

        $page = $this->render($form);
        self::assertStringContainsString('wp-block-column', $page);
        $preview = $this->previewOf($page);
        self::assertStringContainsString('kalaka-money', $preview);
        self::assertStringNotContainsString('style=', $preview);
        // The money block sits in the right column: two column wrappers precede it. WordPress adds its layout
        // classes to the wrappers on render.
        self::assertMatchesRegularExpression(
            '#(<div class="wp-block-column[ "].*){2}data-kalaka-preview#s',
            $page
        );

        $response = $this->post($form, 'availability', [
            'version' => $this->readForm($form)->version,
            'answers' => ['name' => 'Teszt Elek', 'email' => 'teszt@example.org'],
        ]);
        self::assertSame(200, $response->get_status());
        $data = $this->data($response);
        self::assertArrayHasKey(PricePreview::BLOCK, $data['parts']);
        self::assertSame($preview, $data['parts'][PricePreview::BLOCK]);
    }

    public function testABlockedEventShowsTheCannotSayTextAndNoAmount(): void
    {
        $event = $this->published();
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_registrations', [
            'event_id' => $event,
            'code' => '00A0',
            'version' => 1,
            'status' => 'registered',
            'secret' => 'secret',
            'created_at' => '2026-11-30 08:00:00.000000',
            'registered_at' => '2026-11-30 08:00:00.000000',
        ]);
        // A charge of `support`, which no component registers now: the event's money is blocked.
        $wpdb->insert($wpdb->prefix . 'kalaka_ledger_lines', [
            'event_id' => $event,
            'code' => '00A0',
            'kind' => 'charge',
            'payer' => 'participant',
            'amount' => '2000',
            'currency' => 'HUF',
            'source_type' => 'fee_component',
            'source_event_id' => null,
            'source_key' => 'support',
            'idempotency_key' => 'charge:support:participant:1',
            'value_date' => null,
            'paid_at' => null,
            'recorded_at' => '2026-11-30 08:00:00.000000',
            'method' => null,
            'correction' => 0,
        ]);
        $form = $this->insertForm(
            $this->page($this->twoColumns($this->slotFields(), self::PREVIEW)),
            ['kalaka_event_id' => $event, 'kalaka_placement' => 'registration']
        );

        $preview = $this->previewOf($this->render($form));

        self::assertStringContainsString('Az összeg most nem számítható ki.', $preview);
        self::assertStringNotContainsString('Fizetendő összeg', $preview);
    }

    public function testTwoPreviewsOnOnePageAreRefused(): void
    {
        $form = $this->openForm($this->page($this->twoColumns($this->slotFields() . self::PREVIEW, self::PREVIEW)));

        try {
            $this->forms->definition($this->readForm($form));
            self::fail('A second price preview on one page must refuse the definition.');
        } catch (SystemFailure $failure) {
            self::assertStringContainsString('price_preview_count', $failure->getMessage());
        }
    }

    public function testTheMoneyKeysJoinTheTriggersOnlyWithThePreviewBlock(): void
    {
        $event = $this->published();
        $this->runner->run(
            new AdminProbe(static function (array $input, Context $context) use ($event): void {
                (new ParticipantFields())->declareExtensionField(
                    $context,
                    $event,
                    'tamogatas',
                    'kalaka/consent-field',
                    'Támogatás',
                    null,
                    true,
                    'test_module',
                    moneyRelevant: true
                );
            }),
            [],
            new CliActor(null)
        );
        $with = $this->insertForm(
            $this->slotFields() . $this->field('consent', 'tamogatas') . self::PREVIEW,
            ['kalaka_event_id' => $event]
        );
        $without = $this->insertForm(
            $this->slotFields() . $this->field('consent', 'tamogatas'),
            ['kalaka_event_id' => $event]
        );

        self::assertContains('tamogatas', $this->forms->definition($this->readForm($with))->triggers);
        self::assertNotContains('tamogatas', $this->forms->definition($this->readForm($without))->triggers);
    }

    /**
     * A form-made donation field drives the preview on an event whose extras were never saved: the donation is
     * charged by the key alone, and its component declares that key, so the trigger is there before any field row
     * has claimed it money relevant.
     */
    public function testTheDonationKeyJoinsTheTriggersWithoutSavedExtras(): void
    {
        $form = $this->openForm(
            $this->page($this->slotFields() . $this->field('number', DonationComponent::KEY) . self::PREVIEW)
        );
        $eventId = $this->readForm($form)->eventId;

        $donation = array_values(array_filter(
            (new ParticipantFields())->of($eventId),
            static fn (ParticipantField $field): bool => $field->key === DonationComponent::KEY
        ));
        self::assertCount(1, $donation);
        // The form declared it (no extras' save): a form field a stored claim never marked money relevant.
        self::assertSame(ParticipantField::SOURCE_FORM, $donation[0]->source);
        self::assertFalse($donation[0]->moneyRelevant);

        self::assertContains(
            DonationComponent::KEY,
            $this->forms->definition($this->readForm($form))->triggers
        );
    }

    /**
     * AC6 (#430): the preview shows a payer-question charge's line under the payer its answer names, the
     * keys it refreshes on include the payer question's key, and no payer answer shows no line.
     */
    public function testThePreviewShowsAPayerQuestionChargeUnderThePayerItsAnswerNames(): void
    {
        $with = clone Contributions::current();
        $with->payerKindSource(new TestPayerKindSource());
        Contributions::record($with);

        $eventId = $this->published();
        $this->runner->run(new SetExtraCharges(), [
            'event_id' => $eventId,
            'currency' => 'HUF',
            'charges' => [[
                'key' => 'csomag',
                'label' => 'Csomag',
                'amount' => '5000',
                'payer_field' => [
                    'key' => 'ki_fizet',
                    'label' => 'Ki fizeti a csomagot?',
                    'options' => [
                        ['value' => 'en', 'label' => 'Én', 'payer' => 'participant'],
                        ['value' => 'gyul', 'label' => 'A gyülekezetem', 'payer' => 'congregation'],
                    ],
                ],
            ]],
        ], $this->admin);
        $form = $this->insertForm(
            $this->slotFields()
                . $this->field('consent', 'csomag')
                . $this->field('choice', 'ki_fizet', ['options' => [
                    ['value' => 'en', 'label' => 'Én'],
                    ['value' => 'gyul', 'label' => 'A gyülekezetem'],
                ]])
                . self::PREVIEW,
            ['kalaka_event_id' => $eventId]
        );

        $triggers = $this->forms->definition($this->readForm($form))->triggers;
        self::assertContains('csomag', $triggers);
        self::assertContains('ki_fizet', $triggers, 'The preview refreshes when the payer answer changes.');

        $line = ['Csomag', '5' . "\u{00A0}" . '000' . "\u{00A0}" . 'Ft'];
        $base = ['name' => 'Teszt Elek', 'email' => 'teszt@example.org'];

        $mine = $this->payerPreview($form, $base + ['csomag' => true, 'ki_fizet' => 'en']);
        self::assertContains($line, $this->linesOf($this->groupOf($mine, 'participant')));
        self::assertStringNotContainsString('kalaka-money-payer--congregation', $mine);

        $theirs = $this->payerPreview($form, $base + ['csomag' => true, 'ki_fizet' => 'gyul']);
        self::assertStringNotContainsString('Csomag', $this->groupOf($theirs, 'participant'));
        self::assertContains($line, $this->linesOf($this->groupOf($theirs, 'congregation')));
        self::assertStringContainsString(
            '<h3 class="kalaka-money-payer-heading">Gyülekezet</h3>',
            $theirs
        );

        $unanswered = $this->payerPreview($form, $base + ['csomag' => true]);
        self::assertStringNotContainsString('Csomag', $unanswered);
    }

    /** @param array<string, mixed> $answers */
    private function payerPreview(int $formId, array $answers): string
    {
        $form = $this->readForm($formId);
        $host = new EventFormHost();
        $now = $this->runner->clock()->now();
        $facts = $host->facts($form, $now);
        self::assertNotNull($facts);
        $preview = $host->pricePreview($form, $this->forms->definition($form), $answers, $facts, $now);
        self::assertNotNull($preview);

        return $preview;
    }

    /**
     * A composition of a published event over the given lines, stages, moved payers and lines, and answers.
     *
     * @param array<string, array<string, Money>> $byComponent
     * @param array<string, FeeStage> $stages
     * @param list<string> $dependsOnAnswer
     * @param list<string> $linesDependOnAnswer
     * @param array<string, Value> $fieldValues
     */
    private function fee(
        array $byComponent,
        array $stages = [],
        array $dependsOnAnswer = [],
        array $linesDependOnAnswer = [],
        array $fieldValues = []
    ): ComposedFee {
        $event = (new Events())->find($this->published()) ?? throw new \LogicException();
        $now = Runner::current()->clock()->now();
        $facts = new RegistrationFacts(
            new RegistrationKey($event->id, '00A0'),
            RegistrationStatus::Registered,
            $now,
            $event,
            $now,
            $fieldValues,
        );

        return new ComposedFee(
            $facts,
            $event->currency,
            $byComponent,
            $stages,
            $dependsOnAnswer,
            $linesDependOnAnswer
        );
    }

    /**
     * A draft fee over no answers: the participant's 28 000 Ft base with a 5 000 Ft support reduction and the
     * congregation's 23 000 Ft share, and the payers and lines the test says an unanswered request moves.
     *
     * @param list<string> $dependsOnAnswer
     * @param list<string> $linesDependOnAnswer
     */
    private function draftFee(array $dependsOnAnswer = [], array $linesDependOnAnswer = []): ComposedFee
    {
        $huf = static fn (string $amount): Money => Money::of($amount, Currency::HUF);

        return $this->fee([
            'support:keret' => ['participant' => $huf('-5000')],
            'tier' => ['participant' => $huf('28000')],
            'share' => ['participant' => $huf('-23000'), 'congregation' => $huf('23000')],
        ], [
            'support' => FeeStage::Support,
            'tier' => FeeStage::Tier,
            'share' => FeeStage::Share,
        ], $dependsOnAnswer, $linesDependOnAnswer);
    }

    public function testTheNoteMarksTheLineAPendingOfferMovesAndNeverTheTotal(): void
    {
        $html = PricePreviewMarkup::html($this->draftFee(['participant'], ['support:keret']));

        // The note rides on the line the answer moves, right after its name.
        self::assertStringContainsString(
            '<div class="kalaka-money-line kalaka-money-line--pending"><dt>Díj <em>(elbírálástól függ)</em></dt>'
            . '<dd>' . "\u{2212}" . '5' . "\u{00A0}" . '000' . "\u{00A0}" . 'Ft</dd></div>',
            $html
        );
        // Only that line carries it: the other lines and the total keep their plain labels.
        self::assertSame(1, substr_count($html, 'elbírálástól függ'));
        self::assertStringNotContainsString('Fizetendő összeg <em>', $html);
        self::assertStringNotContainsString('Gyülekezeti hozzájárulás <em>', $html);
        self::assertStringContainsString('Fizetendő összeg:</dt>', $html);
        self::assertStringContainsString('Gyülekezeti hozzájárulás:</dt>', $html);
    }

    /**
     * A pending aid request composed as if granted (owner clarification, 2026-12-15): the composition carries
     * its line like a pending offer's — a negative amount, the note `(elbírálástól függ)` in its label, and
     * the as-if-granted total. The composition without an aid line is the one an asked amount of zero (the
     * stated amount covers the participant's part), no aid, or no request produces: no aid line, no note, and
     * the total unchanged. The derivation itself is tested with the component in the aid suite; here the line
     * is unnamed, so it reads „Díj” as the support line above does.
     */
    public function testAPendingAidRequestShowsAsIfGrantedAndNoLineOtherwise(): void
    {
        $huf = static fn (string $amount): Money => Money::of($amount, Currency::HUF);
        $stages = ['tier' => FeeStage::Tier, 'aid' => FeeStage::Aid];
        $granted = $this->fee([
            'tier' => ['participant' => $huf('28000')],
            'aid:award' => ['participant' => $huf('-18000')],
        ], $stages, ['participant'], ['aid:award']);
        $without = $this->fee([
            'tier' => ['participant' => $huf('28000')],
        ], $stages);

        $with = PricePreviewMarkup::html($granted);
        $group = $this->groupOf($with, 'participant');
        self::assertSame(
            [
                ['Részvételi díj', '28' . "\u{00A0}" . '000' . "\u{00A0}" . 'Ft'],
                [
                    'Díj <em>(elbírálástól függ)</em>',
                    "\u{2212}" . '18' . "\u{00A0}" . '000' . "\u{00A0}" . 'Ft',
                ],
            ],
            $this->linesOf($group)
        );
        self::assertSame(1, substr_count($with, 'elbírálástól függ'));
        // The total is the as-if-granted one: 28 000 less the 18 000 the aid would reduce it by.
        self::assertSame('10' . "\u{00A0}" . '000' . "\u{00A0}" . 'Ft', $this->totalOf($with, 'participant'));

        $plain = PricePreviewMarkup::html($without);
        self::assertStringNotContainsString('elbírálástól függ', $plain);
        self::assertSame(
            [['Részvételi díj', '28' . "\u{00A0}" . '000' . "\u{00A0}" . 'Ft']],
            $this->linesOf($this->groupOf($plain, 'participant'))
        );
        self::assertSame('28' . "\u{00A0}" . '000' . "\u{00A0}" . 'Ft', $this->totalOf($plain, 'participant'));
    }

    /** One payer's group alone carries no heading; with two groups both are headed. */
    public function testOneGroupsHeadingIsOmittedAndTwoGroupsAreBothHeaded(): void
    {
        $huf = static fn (string $amount): Money => Money::of($amount, Currency::HUF);
        $one = PricePreviewMarkup::html($this->fee([
            'fixed_price' => ['participant' => $huf('1000')],
        ]));
        self::assertStringNotContainsString('kalaka-money-payer-heading', $one);
        self::assertStringNotContainsString('<h3', $one);

        $two = PricePreviewMarkup::html($this->draftFee());
        self::assertSame(2, substr_count($two, 'kalaka-money-payer-heading'));
        self::assertStringContainsString('<h3 class="kalaka-money-payer-heading">Jelentkező</h3>', $two);
        self::assertStringContainsString('<h3 class="kalaka-money-payer-heading">', $two);
    }

    /** One payer group's total text, as the markup shows it. */
    private function totalOf(string $html, string $payer): string
    {
        self::assertSame(
            1,
            preg_match(
                '#<div class="kalaka-money-total"><dt>[^<]*</dt><dd>(.*?)</dd></div>#s',
                $this->groupOf($html, $payer),
                $match
            )
        );

        return $match[1];
    }

    /**
     * The ÉMP case: a 44 500 Ft base, the 20 000 Ft shareable „Éves Mentorprogram” extra and the congregation
     * taking 20 000 Ft. The event's charge is saved, so the extra's line carries its own label (read by
     * `LineNames`); the share plugin is not loaded in core's suite, so its line reads the unnamed „Díj” there.
     */
    public function testThePreviewListsEachPayersLinesInOrderAndItsTotal(): void
    {
        $eventId = $this->published();
        $this->runner->run(new SetExtraCharges(), [
            'event_id' => $eventId,
            'currency' => 'HUF',
            'charges' => [
                ['key' => 'emp', 'label' => 'Éves Mentorprogram', 'amount' => '20000', 'shareable' => true],
            ],
        ], $this->admin);
        $event = (new Events())->find($eventId) ?? throw new \LogicException();
        $now = Runner::current()->clock()->now();
        $facts = new RegistrationFacts(
            new RegistrationKey($eventId, '00A0'),
            RegistrationStatus::Registered,
            $now,
            $event,
            $now,
        );
        $huf = static fn (string $amount): Money => Money::of($amount, Currency::HUF);
        $fee = new ComposedFee($facts, $event->currency, [
            'fixed_price' => ['participant' => $huf('44500')],
            'extras:emp' => ['participant' => $huf('20000')],
            'share' => ['participant' => $huf('-20000'), 'congregation' => $huf('20000')],
        ], [
            'fixed_price' => FeeStage::Tier,
            'extras' => FeeStage::Extras,
            'share' => FeeStage::Share,
        ]);

        $html = PricePreviewMarkup::html($fee);
        $participant = $this->groupOf($html, 'participant');
        $congregation = $this->groupOf($html, 'congregation');

        // The participant first: the payer kind's own label, then the base, the extra and the share's reduction.
        self::assertStringContainsString('<h3 class="kalaka-money-payer-heading">Jelentkező</h3>', $participant);
        self::assertSame(
            [
                ['Részvételi díj', '44' . "\u{00A0}" . '500' . "\u{00A0}" . 'Ft'],
                ['Éves Mentorprogram', '20' . "\u{00A0}" . '000' . "\u{00A0}" . 'Ft'],
                ['Díj', "\u{2212}" . '20' . "\u{00A0}" . '000' . "\u{00A0}" . 'Ft'],
            ],
            $this->linesOf($participant)
        );
        self::assertStringContainsString(
            '<div class="kalaka-money-total"><dt>Fizetendő összeg:</dt>'
            . '<dd>44' . "\u{00A0}" . '500' . "\u{00A0}" . 'Ft</dd></div>',
            $participant
        );

        // Then the congregation: the share's own positive line and its total.
        self::assertStringContainsString('kalaka-money-payer--congregation', $congregation);
        self::assertSame(
            [['Díj', '20' . "\u{00A0}" . '000' . "\u{00A0}" . 'Ft']],
            $this->linesOf($congregation)
        );
        self::assertStringContainsString(
            '<dd>20' . "\u{00A0}" . '000' . "\u{00A0}" . 'Ft</dd></div>',
            $congregation
        );

        // Composition order, the participant's group before the congregation's.
        self::assertLessThan(
            strpos($html, 'kalaka-money-payer--congregation'),
            strpos($html, 'kalaka-money-payer--participant')
        );
        // Each payer's lines sum to its total, which is what `targets()` says.
        self::assertSame($fee->targets()['participant']->amount(), '44500.00000000');
        self::assertSame($fee->targets()['congregation']->amount(), '20000.00000000');
    }

    public function testTheWrapperStaysOnEveryVariant(): void
    {
        foreach ([PricePreviewMarkup::html($this->draftFee()), PricePreviewMarkup::cannotSay()] as $html) {
            self::assertStringContainsString('data-kalaka-preview', $html);
            self::assertStringContainsString('kalaka-money', $html);
        }
        self::assertStringContainsString('Az összeg most nem számítható ki.', PricePreviewMarkup::cannotSay());
    }

    /**
     * A participant who owes nothing still sees its own group: a 0 Ft tier gives no line, so the group holds the
     * total alone and reads „Fizetendő összeg: 0 Ft”; the congregation, which has no line, gets no group.
     */
    public function testAParticipantWhoOwesNothingStillSeesTheTotal(): void
    {
        $event = (new Events())->find($this->published()) ?? throw new \LogicException();
        $participant = $this->forms->participantFacts($event->id, []);
        $fee = (new DraftFee(components: new CoreFeeComponents([
            new TierComponent('0', 'price_ladder', true),
        ])))->of($event->id, $participant->values, $participant->kinds, Runner::current()->clock()->now());
        self::assertNotNull($fee);

        $html = PricePreviewMarkup::html($fee);
        $group = $this->groupOf($html, 'participant');

        // One group only: no heading above it (owner, 2026-12-14).
        self::assertStringNotContainsString('kalaka-money-payer-heading', $group);
        self::assertSame([], $this->linesOf($group));
        self::assertStringContainsString(
            '<div class="kalaka-money-total"><dt>Fizetendő összeg:</dt>'
            . '<dd>0' . "\u{00A0}" . 'Ft</dd></div>',
            $group
        );
        self::assertStringNotContainsString('kalaka-money-payer--congregation', $html);
    }

    /**
     * Core's fixed price never takes a tier's name in the preview: only another tier-stage line reads the
     * `price_tier` answer's text, and the fixed price keeps the status page's word.
     */
    public function testTheFixedPriceKeepsItsOwnWordWhateverTierTheAnswersChose(): void
    {
        $huf = static fn (string $amount): Money => Money::of($amount, Currency::HUF);
        $fee = $this->fee([
            'fixed_price' => ['participant' => $huf('49500')],
            'tier' => ['participant' => $huf('20000')],
        ], [
            'fixed_price' => FeeStage::Tier,
            'tier' => FeeStage::Tier,
        ], fieldValues: ['price_tier' => Value::choice(['korai'], 'Korai ár')]);

        self::assertSame(
            [
                ['Részvételi díj', '49' . "\u{00A0}" . '500' . "\u{00A0}" . 'Ft'],
                ['Korai ár', '20' . "\u{00A0}" . '000' . "\u{00A0}" . 'Ft'],
            ],
            $this->linesOf($this->groupOf(PricePreviewMarkup::html($fee), 'participant'))
        );
    }

    /**
     * A draft asks no name for a line that owes nothing: with no manual fee on the event, the manual-fees
     * component is never read for its names (a source with no amount has no line to name).
     */
    public function testThePreviewAsksNoNameForASourceThatOwesNothing(): void
    {
        $event = (new Events())->find($this->published()) ?? throw new \LogicException();
        $participant = $this->forms->participantFacts($event->id, []);
        $fee = (new DraftFee())->of(
            $event->id,
            $participant->values,
            $participant->kinds,
            Runner::current()->clock()->now()
        );
        self::assertNotNull($fee);
        $key = new RegistrationKey($event->id, DraftFee::PLACEHOLDER_CODE);

        // The spy sees the read: asking the manual component for its names reads its facts.
        [, $asked] = $this->queriesDuring(static function () use ($key): void {
            (new LineNames())->of($key, [new Subject(Materializer::SOURCE, null, ManualFees::ID)]);
        });
        self::assertNotSame([], self::manualFeeReads($asked));

        // The preview asks no such name: a source with no amount behind it names no line.
        [$html, $rendered] = $this->queriesDuring(static fn (): string => PricePreviewMarkup::html($fee));
        self::assertStringContainsString('Fizetendő összeg:', $html);
        self::assertSame([], self::manualFeeReads($rendered));
    }

    /**
     * Failure isolation in the preview: a component whose `lineNames()` throws is contained by `LineNames` like
     * any other read outside a transaction, so the preview still renders and the line reads „Díj”.
     */
    public function testAThrowingLineNameStillRendersTheLineAsFee(): void
    {
        $broken = new class implements FeeComponent, NamedFeeComponent {
            public function id(): string
            {
                return 'broken';
            }

            public function stage(): FeeStage
            {
                return FeeStage::Extras;
            }

            public function targets(FeeComponentInput $input): FeeTargets
            {
                return new FeeTargets([Payer::PARTICIPANT => Money::of('1000', $input->currency)]);
            }

            public function lineNames(RegistrationKey $registration, array $items): array
            {
                throw new \RuntimeException('Teszt hiba a névadásban.');
            }
        };
        $contributions = clone Contributions::current();
        $contributions->feeComponent($broken);
        Contributions::record($contributions);

        $fee = $this->fee([
            'broken' => ['participant' => Money::of('1000', Currency::HUF)],
        ], ['broken' => FeeStage::Extras]);
        $html = '';
        $log = $this->capturedErrorLog(static function () use ($fee, &$html): void {
            $html = PricePreviewMarkup::html($fee);
        });

        self::assertSame(
            [['Díj', '1' . "\u{00A0}" . '000' . "\u{00A0}" . 'Ft']],
            $this->linesOf($this->groupOf($html, 'participant'))
        );
        self::assertStringContainsString('Fizetendő összeg:', $html);
        self::assertStringContainsString('line names of fee component broken failed', $log);
    }

    /**
     * The statements run by the given work, and its answer.
     *
     * @return array{0: mixed, 1: list<string>}
     */
    private function queriesDuring(\Closure $work): array
    {
        $queries = [];
        $record = static function (string $query) use (&$queries): string {
            $queries[] = $query;

            return $query;
        };
        add_filter('query', $record);
        try {
            $answer = $work();
        } finally {
            remove_filter('query', $record);
        }

        return [$answer, $queries];
    }

    /**
     * @param list<string> $queries
     * @return list<string> the statements that read the event's manual fees
     */
    private static function manualFeeReads(array $queries): array
    {
        return array_values(array_filter(
            $queries,
            static fn (string $query): bool => str_contains($query, 'kalaka_manual_fees')
        ));
    }

    /** The markup of one payer's group, from its `section` to its close. */
    private function groupOf(string $html, string $payer): string
    {
        self::assertSame(
            1,
            preg_match(
                '#<section class="kalaka-money-payer kalaka-money-payer--' . $payer . '">.*?</section>#s',
                $html,
                $match
            )
        );

        return $match[0];
    }

    /**
     * One payer's lines as name and amount text, in the order the group lists them.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function linesOf(string $group): array
    {
        preg_match_all('#<div class="kalaka-money-line[^"]*"><dt>(.*?)</dt><dd>(.*?)</dd></div>#s', $group, $matches);

        return array_map(null, $matches[1], $matches[2]);
    }
}
