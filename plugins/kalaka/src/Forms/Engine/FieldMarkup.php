<?php

declare(strict_types=1);

namespace Kalaka\Forms\Engine;

use Kalaka\Forms\Api\ElementRole;
use Kalaka\Forms\Api\FieldWrapper;

/**
 * The shared pieces of the field blocks' `render.php`: the wrapper, the classes of each element role
 * (core's own classes, then the theme adapter's), the required marker, the description and the error element.
 * Every string it returns is already escaped. Markup is semantic and uses no class of ours beyond
 * `kalaka-field`, `kalaka-field__required`, `kalaka-field__error`, `kalaka-field__description`,
 * `kalaka-field__option-label` and `kalaka-field__option-description`; the CSS that targets them is structural
 * (engineering.md, "WordPress surfaces").
 */
final class FieldMarkup
{
    /**
     * The HTML autofill tokens a date field may carry (`kalaka/date-field`'s `autocomplete` attribute).
     * The autofill hints: name `name`, email `email`, phone `tel`, a date's own.
     */
    public const DATE_AUTOCOMPLETE = ['bday'];

    /** @var list<array<string, mixed>> the answers the forms being rendered open with, innermost last */
    private static array $prefill = [];

    /**
     * Renders with the answers a form opens with (`FormPage`): each field block reads its own through
     * `prefilled()`.
     *
     * @template T
     * @param array<string, mixed> $answers field key → the answer, as `FieldType::prefill()` gives it
     * @param \Closure(): T $render
     * @return T
     */
    public static function withPrefill(array $answers, \Closure $render): mixed
    {
        self::$prefill[] = $answers;
        try {
            return $render();
        } finally {
            array_pop(self::$prefill);
        }
    }

    /** The answer the field opens with in the form being rendered, or null: empty. */
    public static function prefilled(string $key): mixed
    {
        return self::$prefill === [] ? null : (self::$prefill[array_key_last(self::$prefill)][$key] ?? null);
    }

    /**
     * Whether an option value is the prefilled answer, or one of them.
     */
    public static function prefilledHas(string $key, string $value): bool
    {
        $answer = self::prefilled($key);

        return $answer === $value || (is_array($answer) && in_array($value, $answer, true));
    }

    /** The id of a field's control, which its `label` names. */
    public static function controlId(string $key): string
    {
        return 'kalaka-field-' . $key;
    }

    /** The id of the element that holds a field's error message. */
    public static function errorId(string $key): string
    {
        return self::controlId($key) . '-error';
    }

    /**
     * The id of a field's description element (`description`), which its controls name in `aria-describedby`. A
     * choice grid passes one of its rows' keys: a grid has no key of its own.
     */
    public static function descriptionId(string $key): string
    {
        return self::controlId($key) . '-description';
    }

    /** The id of one choice option's label text, by its field's key and its value. */
    public static function optionLabelId(string $key, string $value): string
    {
        return self::controlId($key) . '-option-' . $value . '-label';
    }

    /** The id of one choice option's description element, by its field's key and its value. */
    public static function optionDescriptionId(string $key, string $value): string
    {
        return self::controlId($key) . '-option-' . $value . '-description';
    }

    /**
     * The inline HTML a description may hold: links and emphasis, a line break, and nothing that would close
     * the theme's wrapper around the field (`p`, `div`) and push its control out of `[data-kalaka-field]`.
     */
    private const DESCRIPTION_HTML = [
        'a' => ['href' => true, 'target' => true, 'rel' => true],
        'strong' => [],
        'em' => [],
        'br' => [],
    ];

    /**
     * A description as authored: inline HTML only, with a newline becoming a line break (the settings panel's
     * textarea writes one with Enter).
     */
    private static function descriptionHtml(string $html): string
    {
        return wp_kses(nl2br($html, false), self::DESCRIPTION_HTML);
    }

    /**
     * Whether a field block carries a description: its `description` attribute with text in it. A hidden field's
     * render skips it (events-and-forms.md, "Fields").
     *
     * @param array<string, mixed> $attributes
     */
    public static function hasDescription(array $attributes): bool
    {
        return trim(self::text($attributes, 'description')) !== '';
    }

    /**
     * A field's description, directly under its title and before its control, in an element of its own with the
     * id its controls name. An inline element, so it also fits a `p` wrapper; nothing when the field has none.
     *
     * @param array<string, mixed> $attributes
     */
    public static function description(string $key, array $attributes): string
    {
        if (!self::hasDescription($attributes)) {
            return '';
        }

        return '<span id="' . esc_attr(self::descriptionId($key)) . '"'
            . self::classAttribute(ElementRole::FieldDescription, 'kalaka-field__description') . '>'
            . self::descriptionHtml(self::text($attributes, 'description')) . '</span>';
    }

    /**
     * ` aria-describedby="…"` for one control of a field: its description (when the block has one), the given
     * option descriptions and the field's error element, in that order. Nothing when the field gives no
     * description: the front end's script adds the error element's id itself while a message shows
     * (`Blocks/form/view.js`).
     *
     * @param array<string, mixed> $attributes
     * @param list<string> $options the ids of the option descriptions that hold
     * @param string|null $errorKey the key of the error element that describes this control (a grid row's)
     */
    public static function describedBy(
        string $key,
        array $attributes,
        array $options = [],
        ?string $errorKey = null
    ): string {
        $options = array_values(array_filter($options, static fn (string $id): bool => $id !== ''));
        $described = self::hasDescription($attributes);
        if (!$described && $options === []) {
            return '';
        }
        $ids = [
            ...($described ? [self::descriptionId($key)] : []),
            ...$options,
            self::errorId($errorKey ?? $key),
        ];

        return ' aria-describedby="' . esc_attr(implode(' ', $ids)) . '"';
    }

    /**
     * An option's label text, in an element of its own inside the option's `label`, so a theme can set the label
     * and the description under it apart. `$id` names it when the option has a description, so the control
     * names the label alone as its accessible name.
     */
    public static function optionLabel(string $html, string $id = ''): string
    {
        return '<span' . ($id === '' ? '' : ' id="' . esc_attr($id) . '"')
            . self::classAttribute(ElementRole::OptionLabelText, 'kalaka-field__option-label') . '>'
            . self::title($html) . '</span>';
    }

    /**
     * ` aria-labelledby="…"` for an option's control: its label text, so its accessible name stays the label
     * when its description sits inside the same `label` element.
     */
    public static function optionLabelledBy(string $key, string $value): string
    {
        return ' aria-labelledby="' . esc_attr(self::optionLabelId($key, $value)) . '"';
    }

    /**
     * An option's description, under its label text, in an element of its own with the id that the option's
     * control names; nothing when the option has none.
     *
     * @param array<string, mixed> $option
     */
    public static function optionDescription(string $key, array $option): string
    {
        $description = trim(self::text($option, 'description'));
        if ($description === '') {
            return '';
        }

        return '<span id="' . esc_attr(self::optionDescriptionId($key, self::text($option, 'value'))) . '"'
            . self::classAttribute(ElementRole::OptionDescription, 'kalaka-field__option-description') . '>'
            . self::descriptionHtml($description) . '</span>';
    }

    /**
     * A copy of an option's description for a place that shows it again (a choice grid's phone-only cell): no
     * id, so the ids stay unique, and hidden from screen readers, which already hear the one in the header.
     *
     * @param array<string, mixed> $option
     */
    public static function optionDescriptionCopy(array $option): string
    {
        $description = trim(self::text($option, 'description'));
        if ($description === '') {
            return '';
        }

        return '<span' . self::classAttribute(ElementRole::OptionDescription, 'kalaka-field__option-description')
            . ' aria-hidden="true">' . self::descriptionHtml($description) . '</span>';
    }

    /**
     * The wrapper element: `p` when the adapter chooses it, but only for a single text control. A
     * choice's `fieldset` cannot sit in a `p`, and a consent stays a `div` too (themes such as Divi
     * hide `p input[type=checkbox]`).
     */
    public static function wrapperTag(bool $singleControl): string
    {
        return $singleControl && ThemeAdapters::current()->wrapper === FieldWrapper::P ? 'p' : 'div';
    }

    /**
     * The wrapper's attributes: the block's own (`wp-block-kalaka-…`, and what the block supports add),
     * `kalaka-field`, the adapter's field classes and `data-kalaka-field`. A field whose controls are the
     * browser's own radio buttons or checkboxes passes `$choice`: it gets the adapter's `choice_field` classes
     * when the adapter names that role, else its `field` classes.
     */
    public static function wrapperAttributes(string $key, bool $choice = false): string
    {
        $adaptation = ThemeAdapters::current();
        $role = $choice && $adaptation->names(ElementRole::ChoiceField) ? ElementRole::ChoiceField : ElementRole::Field;

        return get_block_wrapper_attributes([
            'class' => implode(' ', ['kalaka-field', ...$adaptation->classes($role)]),
            'data-kalaka-field' => $key,
        ]);
    }

    /**
     * The attributes of a choice grid's wrapper: a choice field's wrapper classes and the block's own, without
     * a field key, since each row is a field of its own (`rowAttributes()`).
     */
    public static function gridAttributes(): string
    {
        $adaptation = ThemeAdapters::current();
        $role = $adaptation->names(ElementRole::ChoiceField) ? ElementRole::ChoiceField : ElementRole::Field;

        return get_block_wrapper_attributes([
            'class' => implode(' ', ['kalaka-field', 'kalaka-choice-grid', ...$adaptation->classes($role)]),
        ]);
    }

    /** The attributes of one choice grid row, a field of its own for the front-end script: its key, no classes. */
    public static function rowAttributes(string $key): string
    {
        return 'data-kalaka-field="' . esc_attr($key) . '"';
    }

    /** ` class="…"` for an element of the role, with our own class first, or nothing when it has none. */
    public static function classAttribute(ElementRole $role, string $own = ''): string
    {
        $classes = ThemeAdapters::current()->classes($role);
        if ($own !== '') {
            array_unshift($classes, $own);
        }

        return $classes === [] ? '' : ' class="' . esc_attr(implode(' ', $classes)) . '"';
    }

    /** The bold asterisk after a required field's title; hidden from screen readers, which hear `required`. */
    public static function requiredMarker(bool $required): string
    {
        return $required
            ? '<span' . self::classAttribute(ElementRole::RequiredMarker, 'kalaka-field__required')
                . ' aria-hidden="true">*</span>'
            : '';
    }

    /** The empty, hidden element the form front end puts the field's error message in. */
    public static function errorElement(string $key): string
    {
        return '<span id="' . esc_attr(self::errorId($key)) . '"'
            . self::classAttribute(ElementRole::ErrorMessage, 'kalaka-field__error') . ' hidden></span>';
    }

    /** The field's title as authored (HTML, filtered). */
    public static function title(string $html): string
    {
        return wp_kses_post($html);
    }

    /**
     * A string attribute of the block, or `''`.
     *
     * @param array<string, mixed> $attributes
     */
    public static function text(array $attributes, string $name): string
    {
        return is_string($attributes[$name] ?? null) ? $attributes[$name] : '';
    }

    /**
     * Whether a boolean attribute of the block is set.
     *
     * @param array<string, mixed> $attributes
     */
    public static function flag(array $attributes, string $name): bool
    {
        return ($attributes[$name] ?? false) === true;
    }

    /**
     * A field with one text-like control: a `label` (the title, then the required marker), the `input` of
     * the given type or a `textarea`, then the error element. `$autocomplete` is the control's autofill
     * hint (an HTML autofill token), or null for none.
     *
     * A hidden field (events-and-forms.md, "Fields") renders only the control that carries its value, with
     * no label, title or error element, and nothing at all when it has no value: the registrant never sees
     * it, and only a prefill or a form link gives it a value.
     *
     * @param array<string, mixed> $attributes
     */
    public static function textLike(
        array $attributes,
        string $inputType,
        bool $required,
        bool $multiline = false,
        ?string $autocomplete = null,
        bool $hidden = false
    ): string {
        $key = self::text($attributes, 'key');
        $id = esc_attr(self::controlId($key));
        $prefilled = self::prefilled($key);
        $prefilled = is_string($prefilled) ? $prefilled : null;
        if ($hidden) {
            return self::hiddenInput($key, $prefilled);
        }
        $controlAttributes = ' id="' . $id . '" name="' . esc_attr($key) . '"'
            . ($autocomplete === null ? '' : ' autocomplete="' . esc_attr($autocomplete) . '"')
            . self::describedBy($key, $attributes)
            . self::classAttribute(ElementRole::TextControl) . ($required ? ' required' : '');
        $control = $multiline
            ? '<textarea' . $controlAttributes . '>' . esc_textarea($prefilled ?? '') . '</textarea>'
            : '<input type="' . esc_attr($inputType) . '"' . $controlAttributes
                . ($prefilled === null ? '' : ' value="' . esc_attr($prefilled) . '"') . '>';
        $tag = self::wrapperTag(true);

        return '<' . $tag . ' ' . self::wrapperAttributes($key) . '>'
            . '<label for="' . $id . '"' . self::classAttribute(ElementRole::Label) . '>'
            . self::title(self::text($attributes, 'label')) . self::requiredMarker($required) . '</label>'
            . self::description($key, $attributes)
            . $control
            . self::errorElement($key)
            . '</' . $tag . '>';
    }

    /**
     * A hidden field's markup: its wrapper, so the script reads its answer and disables it with the others,
     * around the one control that carries the value; nothing when it has none.
     */
    private static function hiddenInput(string $key, ?string $value): string
    {
        if ($value === null) {
            return '';
        }

        return '<div class="kalaka-field" data-kalaka-field="' . esc_attr($key) . '">'
            . '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr($value) . '">'
            . '</div>';
    }

    /**
     * The date field's autofill hint: its `autocomplete` attribute when it is one the block allows, else none.
     *
     * @param array<string, mixed> $attributes
     */
    public static function dateAutocomplete(array $attributes): ?string
    {
        $token = $attributes['autocomplete'] ?? null;

        return in_array($token, self::DATE_AUTOCOMPLETE, true) ? $token : null;
    }
}
