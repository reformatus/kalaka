<?php

declare(strict_types=1);

namespace Kalaka\Forms\Engine;

use Kalaka\Forms\Api\FormCaching;
use Kalaka\Foundation\Api\Module\Contributions;

/**
 * Which blocks each block editor may insert (`allowed_block_types_all`). The gated blocks are the
 * contributed field types' blocks and `FORM_ONLY_BLOCKS`. A `kalaka_form` editor gets an allow-list:
 * the gated blocks, `CONDITION_BLOCKS` and `FORM_CORE_BLOCKS`, nothing else (no form block: a form never
 * embeds a form). In any other editor a gated block is allowed only when a `BlockHost` that applies to it
 * names it; the condition blocks, the form block and every other block are left as they are. What another
 * filter allowed is kept: a list is only narrowed, except that a form's editor always gets its gated and
 * condition blocks back. Outside a form's editor an allow-all `true` stays `true`: the
 * gated blocks are hidden there on the client. The `hostOnly` blocks of a `BlockHost` (the blocks of another
 * module's own editor, e.g. the mail body's money blocks) are in no form's allow-list, and hidden in every
 * editor no host naming them applies to.
 */
final class BlockGate
{
    /**
     * Form-only blocks that are not field types: the after-submit section (`Api\AfterSubmit`, registered
     * here), the form's pages (`kalaka/form-page`, registered by `Forms\Module`) and the account block
     * (`Api\SignUp::BLOCK`; `Forms\AccountBlock` takes it out of a form without accounts). Another editor gets
     * them only through a `BlockHost`.
     */
    public const FORM_ONLY_BLOCKS = [
        'kalaka/form-page',
        'kalaka/after-submit',
        'kalaka/account',
        'kalaka/price-preview',
        'kalaka/status-link-button',
    ];

    /**
     * Field blocks that are no field type: the choice grid (`Engine\ChoiceGrid`), whose every row is a
     * `kalaka/choice-field` of its own. Gated with the field-type blocks, so a form's editor offers it and no
     * other editor does.
     */
    public const FIELD_LAYOUT_BLOCKS = [
        'kalaka/choice-grid',
    ];

    /**
     * The condition blocks: not gated, so every block editor offers them (#53 N4, owner 2026-11-13); a
     * form's editor gets them in its allow-list.
     */
    public const CONDITION_BLOCKS = [
        'kalaka/if',
        'kalaka/else-if',
        'kalaka/else',
    ];

    /** The core blocks a form may hold. */
    public const FORM_CORE_BLOCKS = [
        'core/paragraph',
        'core/heading',
        'core/list',
        'core/list-item',
        'core/separator',
        'core/image',
        'core/group',
        'core/columns',
        'core/column',
    ];

    /** The block that embeds a form in a page. */
    public const FORM_BLOCK = FormCaching::BLOCK;

    /**
     * The `allowed_block_types_all` filter.
     *
     * @param bool|array<string> $allowed
     * @return bool|list<string>
     */
    public static function filter(bool|array $allowed, \WP_Block_Editor_Context $context): bool|array
    {
        $postType = $context->post instanceof \WP_Post ? $context->post->post_type : null;

        return self::allowed($allowed, $postType, $context->name, Contributions::current());
    }

    /**
     * What an editor may insert. A form's editor: the allow-list (narrowed by another filter's list). Any
     * other editor: `true` and `false` stay as they are, because turning "everything" into the server's
     * list would hide blocks registered only in JavaScript, site-wide; a list loses the gated blocks no
     * host allows there. With `true`, the gated blocks are hidden on the client (`hiddenHere()`).
     *
     * @param bool|array<string> $allowed
     * @return bool|list<string>
     */
    public static function allowed(
        bool|array $allowed,
        ?string $postType,
        ?string $editor,
        Contributions $contributions
    ): bool|array {
        if ($allowed === false) {
            return false;
        }
        $gated = self::gated($contributions);
        if ($postType === FormPosts::POST_TYPE) {
            $core = $allowed === true
                ? self::FORM_CORE_BLOCKS
                : array_intersect(self::FORM_CORE_BLOCKS, array_filter($allowed, 'is_string'));

            return array_values(array_unique([...$gated, ...self::CONDITION_BLOCKS, ...$core]));
        }
        if ($allowed === true) {
            return true;
        }

        return array_values(array_diff(
            array_filter($allowed, 'is_string'),
            self::hidden($postType, $editor, $contributions)
        ));
    }

    /**
     * The gated blocks (and the hosts' own, `BlockHost::$hostOnly`) an editor other than a form's must not
     * offer: those no `BlockHost` names for it.
     *
     * @return list<string>
     */
    public static function hidden(?string $postType, ?string $editor, Contributions $contributions): array
    {
        if ($postType === FormPosts::POST_TYPE) {
            return [];
        }
        $hosted = [];
        $hostOnly = [];
        foreach ($contributions->blockHosts() as $host) {
            $hostOnly = [...$hostOnly, ...$host->hostOnly];
            if ($host->appliesTo($postType, $editor)) {
                $hosted = [...$hosted, ...$host->blocks, ...$host->hostOnly];
            }
        }

        return array_values(array_diff([...self::gated($contributions), ...$hostOnly], $hosted));
    }

    /**
     * The gated blocks to hide on the client in the current editor: in an editor other than a form's, where
     * the allowed blocks stay `true`. `Forms\Module::editorScriptData()` sends them to the Kaláka editor script
     * as `hidden` in `window.kalakaFormEditor`; that built script unregisters them once every editor script has
     * registered its blocks (`Blocks/form/hidden.js`), so the inserter does not offer them. The server list
     * stays untouched.
     *
     * @return list<string>
     */
    public static function hiddenHere(): array
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $postType = $screen instanceof \WP_Screen && $screen->post_type !== '' ? $screen->post_type : null;
        $editor = match ($screen instanceof \WP_Screen ? $screen->base : null) {
            'post' => 'core/edit-post',
            'site-editor' => 'core/edit-site',
            'widgets' => 'core/edit-widgets',
            'customize' => 'core/customize-widgets',
            default => null,
        };

        return self::hidden($postType, $editor, Contributions::current());
    }

    /** The handle of the Kaláka editor script, the one every Kaláka block's `block.json` names; null before registration. */
    public static function editorHandle(): ?string
    {
        $type = \WP_Block_Type_Registry::get_instance()->get_registered(self::FORM_BLOCK);
        $handle = $type === null ? null : ($type->editor_script_handles[0] ?? null);

        return is_string($handle) ? $handle : null;
    }

    /** @return list<string> */
    private static function gated(Contributions $contributions): array
    {
        return array_values(array_unique([
            ...array_keys($contributions->fieldTypes()),
            ...self::FIELD_LAYOUT_BLOCKS,
            ...self::FORM_ONLY_BLOCKS,
        ]));
    }
}
