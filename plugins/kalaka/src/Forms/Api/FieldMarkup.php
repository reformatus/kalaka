<?php

declare(strict_types=1);

namespace Kalaka\Forms\Api;

use Kalaka\Forms\Engine\FieldMarkup as EngineFieldMarkup;

/**
 * The shared pieces of a field block's markup, for an extension's field type (its block's `render.php`):
 * the wrapper, the classes of each element role (core's own classes, then the theme adapter's), the
 * required marker and the error element, the same as core's own field blocks render them, and the answer
 * the field opens with. Every string it returns is already escaped. An extension's field type uses these,
 * so the theme adapter reaches its markup too and core never changes markup an extension produced
 * (modules-and-extensions.md, "Contracts").
 */
final class FieldMarkup
{
    /** The id of a field's control, which its `label` names. */
    public static function controlId(string $key): string
    {
        return EngineFieldMarkup::controlId($key);
    }

    /** The id of the element that holds a field's error message. */
    public static function errorId(string $key): string
    {
        return EngineFieldMarkup::errorId($key);
    }

    /**
     * The id of a field's description element (`description`), which its controls name in `aria-describedby`.
     */
    public static function descriptionId(string $key): string
    {
        return EngineFieldMarkup::descriptionId($key);
    }

    /** The id of one choice option's label text, by its field's key and its value. */
    public static function optionLabelId(string $key, string $value): string
    {
        return EngineFieldMarkup::optionLabelId($key, $value);
    }

    /** The id of one choice option's description element, by its field's key and its value. */
    public static function optionDescriptionId(string $key, string $value): string
    {
        return EngineFieldMarkup::optionDescriptionId($key, $value);
    }

    /**
     * Whether a field block carries a description: its `description` attribute with text in it.
     *
     * @param array<string, mixed> $attributes
     */
    public static function hasDescription(array $attributes): bool
    {
        return EngineFieldMarkup::hasDescription($attributes);
    }

    /**
     * A field's description, directly under its title and before its control, in an element of its own with the
     * id its controls name; nothing when the field has none.
     *
     * @param array<string, mixed> $attributes
     */
    public static function description(string $key, array $attributes): string
    {
        return EngineFieldMarkup::description($key, $attributes);
    }

    /**
     * ` aria-describedby="…"` for one control of a field: its description, the given option descriptions and the
     * field's error element; nothing when the field gives no description.
     *
     * @param array<string, mixed> $attributes
     * @param list<string> $options the ids of the option descriptions that hold
     */
    public static function describedBy(
        string $key,
        array $attributes,
        array $options = [],
        ?string $errorKey = null
    ): string {
        return EngineFieldMarkup::describedBy($key, $attributes, $options, $errorKey);
    }

    /**
     * An option's label text, in an element of its own inside the option's `label`. `$id` names it when the
     * option has a description, so the control names the label alone as its accessible name.
     */
    public static function optionLabel(string $html, string $id = ''): string
    {
        return EngineFieldMarkup::optionLabel($html, $id);
    }

    /**
     * ` aria-labelledby="…"` for an option's control: its label text, so its accessible name stays the label.
     */
    public static function optionLabelledBy(string $key, string $value): string
    {
        return EngineFieldMarkup::optionLabelledBy($key, $value);
    }

    /**
     * An option's description, under its label text, in an element of its own; nothing when the option has none.
     *
     * @param array<string, mixed> $option
     */
    public static function optionDescription(string $key, array $option): string
    {
        return EngineFieldMarkup::optionDescription($key, $option);
    }

    /**
     * A copy of an option's description for a place that shows it again: no id and hidden from screen readers.
     *
     * @param array<string, mixed> $option
     */
    public static function optionDescriptionCopy(array $option): string
    {
        return EngineFieldMarkup::optionDescriptionCopy($option);
    }

    /** The wrapper element: `p` when the adapter chooses it, but only for a single text control. */
    public static function wrapperTag(bool $singleControl): string
    {
        return EngineFieldMarkup::wrapperTag($singleControl);
    }

    /**
     * The wrapper's attributes: the block's own (`wp-block-kalaka-…`, and what the block supports add),
     * `kalaka-field`, the adapter's field classes and `data-kalaka-field`. A field whose controls are the
     * browser's own radio buttons or checkboxes passes `$choice`, for the adapter's `choice_field` classes.
     */
    public static function wrapperAttributes(string $key, bool $choice = false): string
    {
        return EngineFieldMarkup::wrapperAttributes($key, $choice);
    }

    /** ` class="…"` for an element of the role, with our own class first, or nothing when it has none. */
    public static function classAttribute(ElementRole $role, string $own = ''): string
    {
        return EngineFieldMarkup::classAttribute($role, $own);
    }

    /** The bold asterisk after a required field's title; hidden from screen readers, which hear `required`. */
    public static function requiredMarker(bool $required): string
    {
        return EngineFieldMarkup::requiredMarker($required);
    }

    /** The empty, hidden element the form front end puts the field's error message in. */
    public static function errorElement(string $key): string
    {
        return EngineFieldMarkup::errorElement($key);
    }

    /**
     * The answer the field opens with in the form being rendered, as its type's `FieldType::prefill()` gave
     * it (not escaped), or null: empty.
     */
    public static function prefilled(string $key): mixed
    {
        return EngineFieldMarkup::prefilled($key);
    }

    /** A title or label as authored (HTML, filtered). */
    public static function title(string $html): string
    {
        return EngineFieldMarkup::title($html);
    }

    /**
     * A string attribute of the block, or `''`.
     *
     * @param array<string, mixed> $attributes
     */
    public static function text(array $attributes, string $name): string
    {
        return EngineFieldMarkup::text($attributes, $name);
    }

    /**
     * Whether a boolean attribute of the block is set.
     *
     * @param array<string, mixed> $attributes
     */
    public static function flag(array $attributes, string $name): bool
    {
        return EngineFieldMarkup::flag($attributes, $name);
    }
}
