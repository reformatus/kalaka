<?php

declare(strict_types=1);

namespace Kalaka\Forms\Api;

/**
 * A page that shows a Kaláka form is never cached (N6): it carries a submit token of its own, and a
 * cached copy would hand one visitor's token to the next.
 *
 * Forms calls `preventCaching()` on `template_redirect` for a singular page whose content holds the
 * form block `kalaka/form` or the `[kalaka_form]` shortcode, before any output. The form renderer
 * (p04: the block and the shortcode) calls it again when it renders, as the backstop for a form
 * placed where that check cannot see it (a widget, a template part): then the headers may be sent
 * already, but `DONOTCACHEPAGE` still stops the page-cache plugins, which read it at the end of the
 * request.
 */
final class FormCaching
{
    public const BLOCK = 'kalaka/form';

    public const SHORTCODE = 'kalaka_form';

    /** The value of `Cache-Control` on the form's page and on every answer of its routes (`Engine\Rest\FormRoutes`). */
    public const CACHE_CONTROL = 'no-cache, must-revalidate, max-age=0, no-store, private';

    /** `DONOTCACHEPAGE`, and while no output is sent `nocache_headers()` with `Cache-Control: no-store`. */
    public static function preventCaching(): void
    {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        if (headers_sent()) {
            return;
        }
        nocache_headers();
        header('Cache-Control: ' . self::CACHE_CONTROL);
    }

    /**
     * Whether the content places a form: the block or the shortcode. The shortcode is matched by its tag
     * whether or not it is registered yet (`has_shortcode()` sees only registered ones).
     */
    public static function placesForm(string $content): bool
    {
        if (has_block(self::BLOCK, $content)) {
            return true;
        }
        foreach (self::texts($content) as $text) {
            if (self::placesShortcode($text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The IDs of the forms the content places, in order: the `kalaka/form` blocks (nested ones too) and the
     * `[kalaka_form id="…"]` shortcodes (not an escaped `[[kalaka_form …]]`), each once.
     *
     * A builder such as Divi 5 keeps a module's text inside the block comment's attribute JSON, where its
     * quotes are stored as `\u0022`: over the raw content that shortcode's ID parses to 0, so the same
     * matching also runs over every string value in the parsed blocks' attributes.
     *
     * @return list<int>
     */
    public static function formIds(string $content): array
    {
        $ids = [];
        $walk = static function (array $blocks) use (&$walk, &$ids): void {
            foreach ($blocks as $block) {
                if (!is_array($block)) {
                    continue;
                }
                $id = $block['attrs']['formId'] ?? null;
                if (($block['blockName'] ?? null) === self::BLOCK && is_int($id) && $id > 0) {
                    $ids[] = $id;
                }
                foreach (self::attrStrings($block['attrs'] ?? null) as $text) {
                    foreach (self::shortcodeIds($text) as $placed) {
                        $ids[] = $placed;
                    }
                }
                $walk(is_array($block['innerBlocks'] ?? null) ? $block['innerBlocks'] : []);
            }
        };
        $walk(parse_blocks($content));
        foreach (self::shortcodeIds($content) as $placed) {
            $ids[] = $placed;
        }

        return array_values(array_unique($ids));
    }

    /**
     * The texts a shortcode may stand in: the raw content and every string value in the parsed blocks'
     * attributes (recursively, inner blocks included), where a builder's JSON escaping is already undone.
     *
     * @return list<string>
     */
    private static function texts(string $content): array
    {
        $texts = [$content];
        $walk = static function (array $blocks) use (&$walk, &$texts): void {
            foreach ($blocks as $block) {
                if (!is_array($block)) {
                    continue;
                }
                foreach (self::attrStrings($block['attrs'] ?? null) as $text) {
                    $texts[] = $text;
                }
                $walk(is_array($block['innerBlocks'] ?? null) ? $block['innerBlocks'] : []);
            }
        };
        $walk(parse_blocks($content));

        return $texts;
    }

    /** Whether a text holds the shortcode (not an escaped `[[kalaka_form …]]`). */
    private static function placesShortcode(string $text): bool
    {
        if (!str_contains($text, '[' . self::SHORTCODE)) {
            return false;
        }
        $pattern = '/' . get_shortcode_regex([self::SHORTCODE]) . '/';
        if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $m) {
                if (!($m[1] === '[' && $m[6] === ']')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The IDs of the shortcode in a text, in order: not an escaped `[[kalaka_form …]]`, as
     * `do_shortcode_tag()` leaves it literal.
     *
     * @return list<int>
     */
    private static function shortcodeIds(string $text): array
    {
        $ids = [];
        $pattern = '/' . get_shortcode_regex([self::SHORTCODE]) . '/';
        if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $m) {
                if ($m[1] === '[' && $m[6] === ']') {
                    continue;
                }
                $id = absint(shortcode_parse_atts($m[3])['id'] ?? 0);
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }

        return $ids;
    }

    /**
     * Every string value in a block's attributes, recursively.
     *
     * @return list<string>
     */
    private static function attrStrings(mixed $value): array
    {
        if (is_string($value)) {
            return [$value];
        }
        if (!is_array($value)) {
            return [];
        }
        $texts = [];
        foreach ($value as $item) {
            foreach (self::attrStrings($item) as $text) {
                $texts[] = $text;
            }
        }

        return $texts;
    }
}
