<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Forms;

use Kalaka\Events\Api\Events;
use Kalaka\Forms\Api\FormCaching;
use Kalaka\Forms\Api\PricePreview;
use Kalaka\Forms\Engine\FormPage;
use Kalaka\Forms\Engine\Rest\FormRoutes;
use Kalaka\Forms\EventFormHost;
use Kalaka\Forms\PricePreviewMarkup;
use Kalaka\Foundation\Api\Actor\CliActor;
use Kalaka\Foundation\Api\Error\SystemFailure;
use Kalaka\Foundation\Api\Money\Currency;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Foundation\Api\UseCase\Context;
use Kalaka\Foundation\Api\UseCase\Runner;
use Kalaka\ParticipantFields\Api\ParticipantFields;
use Kalaka\Pricing\Api\ComposedFee;
use Kalaka\Registrations\Api\RegistrationFacts;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\RegistrationStatus;
use Kalaka\Tests\Integration\Foundation\AdminProbe;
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

    /** The preview block's own markup, from its wrapper to its close (it holds no nested element of that tag). */
    private function previewOf(string $html): string
    {
        self::assertSame(1, preg_match('#<div[^>]*data-kalaka-preview[^>]*>.*?</div>#s', $html, $match));

        return $match[0];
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

    /** A draft fee over no answers, with the note on the payer whose amount a pending offer moves. */
    private function draftFee(array $dependsOnAnswer): ComposedFee
    {
        $event = (new Events())->find($this->published()) ?? throw new \LogicException();
        $now = Runner::current()->clock()->now();
        $facts = new RegistrationFacts(
            new RegistrationKey($event->id, '00A0'),
            RegistrationStatus::Registered,
            $now,
            $event,
            $now,
        );
        $huf = static fn (string $amount): Money => Money::of($amount, Currency::HUF);

        return new ComposedFee($facts, $event->currency, [
            'support:keret' => ['participant' => $huf('-5000')],
            'tier' => ['participant' => $huf('28000')],
            'share' => ['participant' => $huf('-23000'), 'congregation' => $huf('23000')],
        ], [], $dependsOnAnswer);
    }

    public function testTheNoteMarksOnlyTheAmountsAPendingOfferMoves(): void
    {
        $congregation = PricePreviewMarkup::html($this->draftFee(['congregation']));
        self::assertStringContainsString('Gyülekezeti hozzájárulás <em>(elbírálástól függ)</em>:', $congregation);
        self::assertStringNotContainsString('Fizetendő összeg <em>', $congregation);

        $participant = PricePreviewMarkup::html($this->draftFee(['participant']));
        self::assertStringContainsString('Fizetendő összeg <em>(elbírálástól függ)</em>:', $participant);
        self::assertStringNotContainsString('Gyülekezeti hozzájárulás <em>', $participant);

        // No separate list or marker for an offer that awaits its request.
        self::assertStringNotContainsString('függőben', $congregation . $participant);
    }
}
