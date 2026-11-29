<?php

declare(strict_types=1);

namespace Kalaka\Forms\ParticipantField;

use Kalaka\Forms\Api\FieldType;
use Kalaka\Forms\Api\FormField;
use Kalaka\Forms\Engine\ChoiceGrid;
use Kalaka\Forms\Engine\FieldMarkup;
use Kalaka\Forms\Engine\FieldType\ChoiceFieldType;
use Kalaka\Forms\Api\KeyDerivation;
use Kalaka\Forms\Api\RequestFieldType;
use Kalaka\Foundation\Api\Module\Contributions;

/**
 * The participant fields a form's content holds: every field block with a valid key, in document order,
 * whatever core blocks it sits in. Lenient where `DefinitionParser` is strict, because a draft can be half
 * built: a block without a valid key holds nothing yet, a repeated key counts once (the first), and an
 * option without a valid value is left out.
 */
final class FieldBlocks
{
    /**
     * @return array<string, array{
     *     type: string,
     *     title: string,
     *     options: ?list<array{value: string, label: string}>,
     *     settings: array<string, mixed>,
     *     grid: bool,
     * }> by field key
     */
    public static function of(string $content, Contributions $contributions): array
    {
        $fieldTypes = $contributions->fieldTypes();
        if ($fieldTypes === [] || !has_blocks($content)) {
            return [];
        }
        $fields = [];
        self::collect(parse_blocks($content), $fieldTypes, $fields);

        return $fields;
    }

    /**
     * The request fields of the content (`Api\RequestFieldType`) with a valid key, in document order: each
     * key with the set its block names; a block that names none (its own options) is no request field.
     *
     * @return list<array{key: string, set: int}>
     */
    public static function requests(string $content, Contributions $contributions): array
    {
        $fieldTypes = $contributions->fieldTypes();
        if ($fieldTypes === [] || !has_blocks($content)) {
            return [];
        }
        $requests = [];
        self::collectRequests(parse_blocks($content), $fieldTypes, $requests);

        return $requests;
    }

    /**
     * @param array<array<string, mixed>> $blocks
     * @param array<string, \Kalaka\Forms\Api\FieldType> $fieldTypes
     * @param list<array{key: string, set: int}> $requests
     */
    private static function collectRequests(array $blocks, array $fieldTypes, array &$requests): void
    {
        foreach ($blocks as $block) {
            $name = $block['blockName'] ?? null;
            $type = is_string($name) ? ($fieldTypes[$name] ?? null) : null;
            if ($type instanceof RequestFieldType) {
                /** @var array<string, mixed> $attributes */
                $attributes = is_array($block['attrs'] ?? null) ? $block['attrs'] : [];
                $key = $attributes['key'] ?? null;
                $set = $type->requestSet($attributes);
                if ($set !== null && is_string($key) && preg_match(KeyDerivation::KEY_PATTERN, $key) === 1) {
                    $requests[] = ['key' => $key, 'set' => $set];
                }
            }
            if (is_array($block['innerBlocks'] ?? null) && $block['innerBlocks'] !== []) {
                /** @var array<array<string, mixed>> $inner */
                $inner = $block['innerBlocks'];
                self::collectRequests($inner, $fieldTypes, $requests);
            }
        }
    }

    /** Whether the content holds any field block, with a key or without. */
    public static function any(string $content, Contributions $contributions): bool
    {
        $fieldTypes = $contributions->fieldTypes();

        return $fieldTypes !== [] && has_blocks($content)
            && self::hasField(parse_blocks($content), $fieldTypes);
    }

    /** The first valid key that two field blocks of the content hold, in document order, or null. */
    public static function repeatedKey(string $content, Contributions $contributions): ?string
    {
        $fieldTypes = $contributions->fieldTypes();
        if ($fieldTypes === [] || !has_blocks($content)) {
            return null;
        }
        $keys = [];
        self::keys(parse_blocks($content), $fieldTypes, $keys);
        $seen = [];
        foreach ($keys as $key) {
            if (isset($seen[$key])) {
                return $key;
            }
            $seen[$key] = true;
        }

        return null;
    }

    /**
     * The field keys of the blocks that are hidden (the `hidden` attribute): the registrant never sees such a
     * field, so its value comes only from a prefill or a form link (events-and-forms.md, "Fields").
     *
     * @return array<string, true>
     */
    public static function hiddenKeys(string $content, Contributions $contributions): array
    {
        $fieldTypes = $contributions->fieldTypes();
        if ($fieldTypes === [] || !has_blocks($content)) {
            return [];
        }
        $hidden = [];
        self::hiddenAmong(parse_blocks($content), $fieldTypes, $hidden);

        return $hidden;
    }

    /**
     * @param array<array<string, mixed>> $blocks
     * @param array<string, mixed> $fieldTypes
     * @param array<string, true> $hidden
     */
    private static function hiddenAmong(array $blocks, array $fieldTypes, array &$hidden): void
    {
        foreach ($blocks as $block) {
            $name = $block['blockName'] ?? null;
            $attributes = is_array($block['attrs'] ?? null) ? $block['attrs'] : [];
            $key = $attributes['key'] ?? null;
            if (
                is_string($name) && isset($fieldTypes[$name])
                && is_string($key) && preg_match(KeyDerivation::KEY_PATTERN, $key) === 1
                && $name === FormField::HIDDEN_CAPABLE_BLOCK
                && ($attributes['hidden'] ?? false) === true
            ) {
                $hidden[$key] = true;
            }
            if (is_array($block['innerBlocks'] ?? null) && $block['innerBlocks'] !== []) {
                /** @var array<array<string, mixed>> $inner */
                $inner = $block['innerBlocks'];
                self::hiddenAmong($inner, $fieldTypes, $hidden);
            }
        }
    }

    /**
     * @param array<array<string, mixed>> $blocks
     * @param array<string, mixed> $fieldTypes
     * @param list<string> $keys
     */
    private static function keys(array $blocks, array $fieldTypes, array &$keys): void
    {
        foreach ($blocks as $block) {
            $name = $block['blockName'] ?? null;
            $attributes = is_array($block['attrs'] ?? null) ? $block['attrs'] : [];
            $key = $attributes['key'] ?? null;
            if (
                is_string($name) && isset($fieldTypes[$name])
                && is_string($key) && preg_match(KeyDerivation::KEY_PATTERN, $key) === 1
            ) {
                $keys[] = $key;
            }
            if ($name === ChoiceGrid::BLOCK_NAME) {
                foreach (ChoiceGrid::rows($block) as $row) {
                    if (preg_match(KeyDerivation::KEY_PATTERN, $row['key']) === 1) {
                        $keys[] = $row['key'];
                    }
                }
            }
            if (is_array($block['innerBlocks'] ?? null) && $block['innerBlocks'] !== []) {
                /** @var array<array<string, mixed>> $inner */
                $inner = $block['innerBlocks'];
                self::keys($inner, $fieldTypes, $keys);
            }
        }
    }

    /**
     * @param array<array<string, mixed>> $blocks
     * @param array<string, FieldType> $fieldTypes
     * @param array<string, array{
     *     type: string,
     *     title: string,
     *     options: ?list<array{value: string, label: string}>,
     *     settings: array<string, mixed>,
     *     grid: bool,
     * }> $fields
     */
    private static function collect(array $blocks, array $fieldTypes, array &$fields): void
    {
        foreach ($blocks as $block) {
            $name = $block['blockName'] ?? null;
            if (is_string($name) && isset($fieldTypes[$name])) {
                /** @var array<string, mixed> $attributes */
                $attributes = is_array($block['attrs'] ?? null) ? $block['attrs'] : [];
                $key = $attributes['key'] ?? null;
                if (is_string($key) && preg_match(KeyDerivation::KEY_PATTERN, $key) === 1 && !isset($fields[$key])) {
                    $fields[$key] = [
                        'type' => $name,
                        'title' => FieldMarkup::text($attributes, 'label'),
                        'options' => $name === ChoiceFieldType::BLOCK_NAME ? self::options($attributes) : null,
                        'settings' => $fieldTypes[$name]->settings($attributes),
                        'grid' => false,
                    ];
                }
            } elseif ($name === ChoiceGrid::BLOCK_NAME) {
                // A grid's rows are ordinary choice fields: its own title and row label name each of them.
                /** @var array<string, mixed> $attributes */
                $attributes = is_array($block['attrs'] ?? null) ? $block['attrs'] : [];
                $title = FieldMarkup::text($attributes, 'label');
                $options = self::options($attributes);
                foreach (ChoiceGrid::rows($block) as $row) {
                    $key = $row['key'];
                    if (preg_match(KeyDerivation::KEY_PATTERN, $key) !== 1 || isset($fields[$key])) {
                        continue;
                    }
                    $fields[$key] = [
                        'type' => ChoiceGrid::ROW_BLOCK,
                        'title' => ChoiceGrid::participantTitle($title, $row['label']),
                        'options' => $options,
                        'settings' => [],
                        'grid' => true,
                    ];
                }
            }
            if (is_array($block['innerBlocks'] ?? null) && $block['innerBlocks'] !== []) {
                /** @var array<array<string, mixed>> $inner */
                $inner = $block['innerBlocks'];
                self::collect($inner, $fieldTypes, $fields);
            }
        }
    }

    /**
     * @param array<array<string, mixed>> $blocks
     * @param array<string, mixed> $fieldTypes
     */
    private static function hasField(array $blocks, array $fieldTypes): bool
    {
        foreach ($blocks as $block) {
            $name = $block['blockName'] ?? null;
            if (is_string($name) && (isset($fieldTypes[$name]) || $name === ChoiceGrid::BLOCK_NAME)) {
                return true;
            }
            if (is_array($block['innerBlocks'] ?? null) && $block['innerBlocks'] !== []) {
                /** @var array<array<string, mixed>> $inner */
                $inner = $block['innerBlocks'];
                if (self::hasField($inner, $fieldTypes)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $attributes
     * @return list<array{value: string, label: string}>
     */
    private static function options(array $attributes): array
    {
        $options = [];
        $seen = [];
        foreach (is_array($attributes['options'] ?? null) ? $attributes['options'] : [] as $option) {
            if (!is_array($option)) {
                continue;
            }
            $value = $option['value'] ?? null;
            if (is_string($value) && preg_match(KeyDerivation::VALUE_PATTERN, $value) === 1 && !isset($seen[$value])) {
                $seen[$value] = true;
                /** @var array<string, mixed> $option */
                $options[] = ['value' => $value, 'label' => FieldMarkup::text($option, 'label')];
            }
        }

        return $options;
    }
}
