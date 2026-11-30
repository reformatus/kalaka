<?php

/**
 * Server render of the choice grid: a layout only, each row an ordinary single-choice participant field
 * (`Kalaka\Forms\Engine\ChoiceGrid`). The markup is `Kalaka\Forms\Engine\FieldMarkup`'s, with the theme
 * adapter's classes; the front-end script finds, validates and branches each row by its
 * `data-kalaka-field`, exactly as for a choice field.
 *
 * A grid has no key of its own, so the ids of its description and of its options' descriptions hang on its
 * first row that has a key (a form's field keys are unique). Each row's radios name the grid's description,
 * that option's description in the column header and the row's error element. Each option's description shows
 * once in its column header; the phone-only cell keeps a copy of the label and the description, with no id.
 *
 * @var array<string, mixed> $attributes
 */

declare(strict_types=1);

use Kalaka\Forms\Api\ElementRole;
use Kalaka\Forms\Engine\ChoiceGrid;
use Kalaka\Forms\Engine\FieldMarkup;

defined('ABSPATH') || exit;

$kalakaRequired = FieldMarkup::flag($attributes, 'required');
/** @var list<array<string, mixed>> $kalakaOptions */
$kalakaOptions = is_array($attributes['options'] ?? null)
    ? array_values(array_filter($attributes['options'], 'is_array'))
    : [];
/** @var list<array<string, mixed>> $kalakaRows */
$kalakaRows = is_array($attributes['rows'] ?? null)
    ? array_values(array_filter($attributes['rows'], 'is_array'))
    : [];
// The key the grid's own ids hang on: the first row that has one, so an empty row the editor left behind does
// not switch the descriptions off. A grid with no keyed row holds no field, and so renders no description.
$kalakaBase = '';
foreach (ChoiceGrid::rows(['attrs' => $attributes]) as $kalakaRow) {
    if ($kalakaRow['key'] !== '') {
        $kalakaBase = $kalakaRow['key'];
        break;
    }
}
// The plain text of an option and row label, for the radio's accessible name.
$kalakaPlain = static fn (string $html): string => trim((string) preg_replace(
    '/\s+/',
    ' ',
    wp_strip_all_tags(html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'))
));
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- FieldMarkup escapes what it builds
?>
<div <?php echo FieldMarkup::gridAttributes(); ?>>
    <fieldset<?php echo FieldMarkup::classAttribute(ElementRole::ChoiceGroup); ?>>
        <legend<?php echo FieldMarkup::classAttribute(ElementRole::Label); ?>><?php
            echo FieldMarkup::title(FieldMarkup::text($attributes, 'label')),
                FieldMarkup::requiredMarker($kalakaRequired);
        ?></legend>
        <?php echo $kalakaBase === '' ? '' : FieldMarkup::description($kalakaBase, $attributes); ?>
        <table>
            <thead>
                <tr>
                    <td></td>
<?php foreach ($kalakaOptions as $kalakaOption) : ?>
    <?php
    $kalakaOptionLabel = FieldMarkup::text($kalakaOption, 'label');
    $kalakaHasOptionDescription = $kalakaBase !== ''
        && trim(FieldMarkup::text($kalakaOption, 'description')) !== '';
    ?>
                    <th scope="col"><?php
                        echo $kalakaHasOptionDescription
                            ? FieldMarkup::optionLabel($kalakaOptionLabel)
                                . FieldMarkup::optionDescription($kalakaBase, $kalakaOption)
                            : FieldMarkup::title($kalakaOptionLabel);
                    ?></th>
<?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
<?php foreach ($kalakaRows as $kalakaRow) : ?>
    <?php
    $kalakaRowKey = FieldMarkup::text($kalakaRow, 'key');
    $kalakaRowLabel = FieldMarkup::text($kalakaRow, 'label');
    $kalakaLabelId = 'kalaka-grid-row-' . $kalakaRowKey;
    ?>
                <tr <?php echo FieldMarkup::rowAttributes($kalakaRowKey); ?> role="radiogroup"
                    aria-labelledby="<?php echo esc_attr($kalakaLabelId); ?>">
                    <th scope="row">
                        <span id="<?php echo esc_attr($kalakaLabelId); ?>"><?php
                            echo FieldMarkup::title($kalakaRowLabel);
                        ?></span>
                        <?php echo FieldMarkup::errorElement($kalakaRowKey); ?>
                    </th>
    <?php foreach ($kalakaOptions as $kalakaOption) : ?>
        <?php
        $kalakaValue = FieldMarkup::text($kalakaOption, 'value');
        $kalakaOptionHasDescription = $kalakaBase !== ''
            && trim(FieldMarkup::text($kalakaOption, 'description')) !== '';
        $kalakaDescribed = $kalakaBase === ''
            ? ''
            : FieldMarkup::describedBy(
                $kalakaBase,
                $attributes,
                $kalakaOptionHasDescription
                    ? [FieldMarkup::optionDescriptionId($kalakaBase, $kalakaValue)]
                    : [],
                $kalakaRowKey
            );
        ?>
                    <td>
                        <label<?php echo FieldMarkup::classAttribute(ElementRole::Option); ?>>
                            <input type="radio" name="<?php echo esc_attr($kalakaRowKey); ?>"
                                value="<?php echo esc_attr($kalakaValue); ?>"<?php
                                echo $kalakaDescribed, FieldMarkup::classAttribute(ElementRole::ChoiceControl),
                                    $kalakaRequired ? ' required' : '',
                                    FieldMarkup::prefilledHas($kalakaRowKey, $kalakaValue) ? ' checked' : '';
                                $kalakaName = $kalakaPlain($kalakaRowLabel) . ': '
                                    . $kalakaPlain(FieldMarkup::text($kalakaOption, 'label'));
                                ?> aria-label="<?php echo esc_attr($kalakaName); ?>">
                            <span class="kalaka-visually-hidden kalaka-choice-grid__option">
                                <span class="kalaka-field__option-text"><?php
                                    echo FieldMarkup::optionLabel(FieldMarkup::text($kalakaOption, 'label')),
                                        $kalakaBase === ''
                                            ? ''
                                            : FieldMarkup::optionDescriptionCopy($kalakaOption);
                                ?></span>
                            </span>
                        </label>
                    </td>
    <?php endforeach; ?>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
    </fieldset>
</div>
<?php
// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
