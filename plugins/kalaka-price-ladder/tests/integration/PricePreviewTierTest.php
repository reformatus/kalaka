<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\PriceLadder;

use Kalaka\Events\PublishEvent;
use Kalaka\Forms\Api\FormCaching;
use Kalaka\Forms\Api\PricePreview;
use Kalaka\Forms\Engine\FormPage;
use Kalaka\Forms\EventFormHost;
use Kalaka\Foundation\Api\Actor\CliActor;
use Kalaka\PriceLadder\SetPriceLadder;
use Kalaka\Tests\Integration\Forms\FormsTestCase;

/**
 * S75 with the real ladder: a draft nobody has chosen a tier for yet shows nothing (owner 2026-11-30), and any
 * other refusal of the composition still shows the block's one fixed text.
 */
final class PricePreviewTierTest extends FormsTestCase
{
    private int $event = 0;

    private int $form = 0;

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case names it
    public function set_up(): void
    {
        parent::set_up();
        $this->registerPreviewBlock();
        $this->event = $this->filled();
        $this->transition(new PublishEvent(), $this->event);
        $this->saveLadder([
            ['key' => 'alap', 'label' => 'Alap ár', 'amount' => '49500'],
            ['key' => 'megosztott', 'label' => 'Megosztott ár', 'amount' => '44500'],
        ]);
        $this->form = $this->insertForm(
            $this->slotFields() . $this->tierField() . '<!-- wp:kalaka/price-preview /-->',
            ['kalaka_event_id' => $this->event]
        );
    }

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

    /** @param list<array<string, mixed>> $tiers */
    private function saveLadder(array $tiers): void
    {
        $this->runner->run(
            new SetPriceLadder(),
            ['event_id' => $this->event, 'currency' => 'HUF', 'tiers' => $tiers],
            new CliActor(null)
        );
    }

    private function tierField(): string
    {
        return $this->field('choice', 'price_tier', [
            'required' => true,
            'options' => [
                ['value' => 'alap', 'label' => 'Alap ár'],
                ['value' => 'megosztott', 'label' => 'Megosztott ár'],
            ],
        ]);
    }

    /** @param array<string, mixed> $answers */
    private function preview(array $answers): string
    {
        $form = $this->readForm($this->form);
        $host = new EventFormHost();
        $now = $this->runner->clock()->now();
        $facts = $host->facts($form, $now);
        self::assertNotNull($facts);
        $preview = $host->pricePreview($form, $this->forms->definition($form), $answers, $facts, $now);
        self::assertNotNull($preview);

        return $preview;
    }

    /** The block's markup as the page places it, through the block itself. */
    private function renderBlock(): string
    {
        return render_block([
            'blockName' => FormCaching::BLOCK,
            'attrs' => ['formId' => $this->form],
            'innerBlocks' => [],
            'innerHTML' => '',
            'innerContent' => [],
        ]);
    }

    public function testWithoutATierChosenThePreviewIsAnEmptyHiddenElement(): void
    {
        $html = $this->preview([]);

        self::assertSame('<div data-kalaka-preview hidden></div>', $html);
        self::assertStringNotContainsString('kalaka-money', $html);
        self::assertStringNotContainsString('Az összeg most nem számítható ki.', $html);

        // The page places the same element, so the script finds it and swaps the full preview in later.
        $page = $this->renderBlock();
        self::assertStringContainsString('<div data-kalaka-preview hidden></div>', $page);
        self::assertStringNotContainsString('kalaka-money-line', $page);
    }

    public function testAChosenTierIsShownWithItsOwnLabel(): void
    {
        $html = $this->preview(['price_tier' => 'megosztott']);

        self::assertStringContainsString('kalaka-money', $html);
        // One payer's group carries no heading (owner, 2026-12-14).
        self::assertStringNotContainsString('kalaka-money-payer-heading', $html);
        self::assertStringContainsString(
            '<dt>Megosztott ár</dt><dd>44' . "\u{00A0}" . '500' . "\u{00A0}" . 'Ft</dd>',
            $html
        );
        self::assertStringNotContainsString(' data-kalaka-preview hidden', $html);
    }

    public function testAnotherRefusalStillShowsTheFixedText(): void
    {
        // The tier the form still offers is no longer in the ladder: the composition refuses, and that is no
        // missing choice.
        $this->saveLadder([['key' => 'alap', 'label' => 'Alap ár', 'amount' => '49500']]);

        $html = $this->preview(['price_tier' => 'megosztott']);

        self::assertStringContainsString('Az összeg most nem számítható ki.', $html);
        self::assertStringNotContainsString('data-kalaka-preview hidden', $html);
    }
}
