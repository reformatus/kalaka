<?php

declare(strict_types=1);

namespace Kalaka\Forms\Engine;

use Kalaka\Forms\Api\KeyDerivation;
use Kalaka\Forms\Engine\FieldType\ChoiceFieldType;

/**
 * The choice grid (`kalaka/choice-grid`): a layout only, each row an ordinary single-choice participant
 * field. The grid is not a field type, so every walk of the blocks expands it through this one helper into
 * the virtual `kalaka/choice-field` blocks of its rows: the row's key and label, the grid's shared options
 * and `required`, and `multiple` false. A row's stored type is therefore always `kalaka/choice-field`.
 */
final class ChoiceGrid
{
    public const BLOCK_NAME = 'kalaka/choice-grid';

    /** The block the virtual rows are, and the type each row's participant field has. */
    public const ROW_BLOCK = ChoiceFieldType::BLOCK_NAME;

    /**
     * The virtual choice fields of a parsed grid block, one per row, in document order.
     *
     * @param array<string, mixed> $block the parsed `kalaka/choice-grid` block
     * @return list<array{blockName: string, attrs: array<string, mixed>, innerBlocks: array<never>,
     *     innerHTML: string, innerContent: array<never>}>
     */
    public static function expand(array $block): array
    {
        $attributes = is_array($block['attrs'] ?? null) ? $block['attrs'] : [];
        // A grid's option conditions are never rendered (the table shows every option of every row): drop
        // them, so the server never enforces a condition the page does not show.
        $options = array_values(array_map(
            static fn (mixed $option): mixed => is_array($option)
                ? array_diff_key($option, ['condition' => true])
                : $option,
            is_array($attributes['options'] ?? null) ? $attributes['options'] : []
        ));
        $required = ($attributes['required'] ?? false) === true;
        $rows = [];
        foreach (self::rowPairs($block) as $row) {
            $rows[] = [
                'blockName' => self::ROW_BLOCK,
                'attrs' => [
                    'key' => $row['key'],
                    'label' => $row['label'],
                    'required' => $required,
                    'options' => $options,
                    'multiple' => false,
                ],
                'innerBlocks' => [],
                'innerHTML' => '',
                'innerContent' => [],
            ];
        }

        return $rows;
    }

    /**
     * The grid's rows as `{key, label}` pairs, in document order; malformed entries left out, and a row with
     * neither a label nor a usable key too (an empty row the editor left behind never becomes a field).
     *
     * @param array<string, mixed> $block
     * @return list<array{key: string, label: string}>
     */
    public static function rows(array $block): array
    {
        return self::rowPairs($block);
    }

    /**
     * @param array<string, mixed> $block
     * @return list<array{key: string, label: string}>
     */
    private static function rowPairs(array $block): array
    {
        $attributes = is_array($block['attrs'] ?? null) ? $block['attrs'] : [];
        $rows = [];
        foreach (is_array($attributes['rows'] ?? null) ? $attributes['rows'] : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = is_string($row['key'] ?? null) ? $row['key'] : '';
            $label = is_string($row['label'] ?? null) ? $row['label'] : '';
            if (trim($label) === '' && preg_match(KeyDerivation::KEY_PATTERN, $key) !== 1) {
                continue;
            }
            $rows[] = ['key' => $key, 'label' => $label];
        }

        return $rows;
    }

    /**
     * A row's participant-field title: the grid's title and the row's label, or the row's label alone when the
     * grid has no title. The form itself shows the row's label.
     */
    public static function participantTitle(string $gridTitle, string $rowLabel): string
    {
        return trim($gridTitle) === '' ? $rowLabel : $gridTitle . ' – ' . $rowLabel;
    }
}
