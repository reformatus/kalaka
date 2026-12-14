<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Forms;

use Kalaka\Forms\Api\FormCaching;
use Kalaka\Forms\Api\SignUp;
use WP_UnitTestCase;

/** The forms a page places (S74's handoff): the block and the shortcode, never an escaped shortcode. */
final class PlacedFormsTest extends WP_UnitTestCase
{
    public function testTheBlockAndTheShortcodePlaceForms(): void
    {
        $content = '<!-- wp:kalaka/form {"formId":12} /-->[et_pb_text][kalaka_form id="14"][/et_pb_text]';

        self::assertSame([12, 14], FormCaching::formIds($content));
    }

    public function testAnEscapedShortcodeBesideARealOnePlacesOneForm(): void
    {
        self::assertSame([14], FormCaching::formIds('Teszt: [[kalaka_form id="5"]] [kalaka_form id="14"]'));
    }

    public function testAnEscapedShortcodeAlonePlacesNoForm(): void
    {
        self::assertSame([], FormCaching::formIds('Teszt: [[kalaka_form id="5"]]'));
    }

    /** Divi 5 stores a module's text in the block comment's attribute JSON, its quotes as `\u0022` and its `<`/`>` as `\u003c`/`\u003e`: over the raw content that ID reads as 0. */
    public function testADivi5ModuleWithAQuotedShortcodeInItsAttributesPlacesTheForm(): void
    {
        $content = '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"'
            . '\u003cp\u003e[kalaka_form id=\u002242\u0022]\u003c/p\u003e"}}}} -->'
            . '<p>[kalaka_form id=\u002242\u0022]</p><!-- /wp:divi/text -->';

        self::assertSame([42], FormCaching::formIds($content));
        self::assertTrue(FormCaching::placesForm($content));
    }

    public function testADivi5ModuleWithAnUnquotedShortcodeInItsAttributesPlacesTheForm(): void
    {
        $content = '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"'
            . '\u003cp\u003e[kalaka_form id=43]\u003c/p\u003e"}}}} -->x<!-- /wp:divi/text -->';

        self::assertSame([43], FormCaching::formIds($content));
    }

    /** The same shape `serialize_block()` writes for a Divi 5 module, a shortcode block and an inner block. */
    public function testShortcodesInBlockAttributesPlaceForms(): void
    {
        $divi = static fn (string $html): string => serialize_block([
            'blockName' => 'divi/text',
            'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => $html]]]],
            'innerBlocks' => [],
            'innerHTML' => '',
            'innerContent' => [],
        ]);
        $shortcodeBlock = static fn (string $text): string => serialize_block([
            'blockName' => 'core/shortcode',
            'attrs' => ['shortcode' => $text],
            'innerBlocks' => [],
            'innerHTML' => '',
            'innerContent' => [],
        ]);
        // A classic post, quoted and unquoted.
        self::assertSame([44], FormCaching::formIds('[kalaka_form id="44"]'));
        self::assertSame([44], FormCaching::formIds('[kalaka_form id=44]'));
        // A Divi 5 module, quoted and unquoted, through `serialize_block()`.
        self::assertSame([42], FormCaching::formIds($divi('<p>[kalaka_form id="42"]</p>')));
        self::assertSame([42], FormCaching::formIds($divi('<p>[kalaka_form id=42]</p>')));
        // A shortcode block.
        self::assertSame([45], FormCaching::formIds($shortcodeBlock('[kalaka_form id="45"]')));
        self::assertSame([45], FormCaching::formIds($shortcodeBlock('[kalaka_form id=45]')));
        // An inner block's attribute.
        $nested = serialize_block([
            'blockName' => 'divi/section',
            'attrs' => [],
            'innerBlocks' => [[
                'blockName' => 'divi/text',
                'attrs' => ['content' => ['value' => '[kalaka_form id="46"]']],
                'innerBlocks' => [],
                'innerHTML' => '',
                'innerContent' => [],
            ]],
            'innerHTML' => '',
            'innerContent' => [null],
        ]);
        self::assertSame([46], FormCaching::formIds($nested));
    }

    public function testAShortcodeInAnEditorOnlyNamePlacesNothing(): void
    {
        $content = serialize_block([
            'blockName' => 'divi/text',
            'attrs' => [
                'metadata' => ['name' => '[kalaka_form id="48"]'],
                'module' => ['meta' => ['adminLabel' => ['desktop' => ['value' => '[kalaka_form id="49"]']]]],
            ],
            'innerBlocks' => [],
            'innerHTML' => '',
            'innerContent' => [],
        ]);

        self::assertSame([], FormCaching::formIds($content));
    }

    public function testAnEscapedShortcodeInBlockAttributesStaysLiteral(): void
    {
        $content = serialize_block([
            'blockName' => 'divi/text',
            'attrs' => ['content' => ['value' => '[[kalaka_form id="47"]]']],
            'innerBlocks' => [],
            'innerHTML' => '',
            'innerContent' => [],
        ]);

        self::assertSame([], FormCaching::formIds($content));
    }

    public function testSignUpsPageFindsADivi5PagePlacingTheForm(): void
    {
        $content = '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"'
            . '\u003cp\u003e[kalaka_form id=\u0022424242\u0022]\u003c/p\u003e"}}}} -->'
            . 'x<!-- /wp:divi/text -->';
        $page = self::factory()->post->create([
            'post_type' => 'page',
            'post_status' => 'publish',
            'post_content' => 'x',
        ]);

        // The exact stored shape: writing it through a post insert would unslash the `\uXXXX` sequences away.
        global $wpdb;
        $wpdb->update($wpdb->posts, ['post_content' => $content], ['ID' => $page]);
        clean_post_cache($page);

        self::assertSame([424242], FormCaching::formIds((string) get_post_field('post_content', $page)));
        self::assertSame(get_permalink($page), SignUp::page(424242));
    }
}
