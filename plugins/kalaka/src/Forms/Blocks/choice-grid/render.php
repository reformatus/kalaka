<?php

/**
 * Server render of the choice grid: a layout only, each row an ordinary single-choice participant field
 * (`Kalaka\Forms\Engine\ChoiceGrid`). The markup is `Kalaka\Forms\Engine\FieldMarkup`'s, with the theme
 * adapter's classes; the front-end script finds, validates and branches each row by its
 * `data-kalaka-field`, exactly as for a choice field.
 *
 * @var array<string, mixed> $attributes
 */

declare(strict_types=1);

use Kalaka\Forms\Api\ElementRole;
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
// The plain text of an option and row label, for the radio's accessible name.
$kalakaPlain = static fn (string $html): string => trim((string) preg_replace(
    '/\s+/',
    ' ',
    wp_strip_all_tags(html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'))
));
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- FieldMarkup escapes what it builds
?>
<div<?php echo FieldMarkup::classAttribute(ElementRole::ChoiceField, 'kalaka-field kalaka-choice-grid'); ?>>
    <fieldset<?php echo FieldMarkup::classAttribute(ElementRole::ChoiceGroup); ?>>
        <legend<?php echo FieldMarkup::classAttribute(ElementRole::Label); ?>><?php
            echo FieldMarkup::title(FieldMarkup::text($attributes, 'label')),
                FieldMarkup::requiredMarker($kalakaRequired);
        ?></legend>
        <table>
            <thead>
                <tr>
                    <th></th>
<?php foreach ($kalakaOptions as $kalakaOption) : ?>
                    <th scope="col"><?php
                        echo FieldMarkup::title(FieldMarkup::text($kalakaOption, 'label'));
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
                <tr <?php echo FieldMarkup::wrapperAttributes($kalakaRowKey, true); ?> role="radiogroup"
                    aria-labelledby="<?php echo esc_attr($kalakaLabelId); ?>">
                    <th scope="row" id="<?php echo esc_attr($kalakaLabelId); ?>">
                        <?php echo FieldMarkup::title($kalakaRowLabel); ?>
                        <?php echo FieldMarkup::errorElement($kalakaRowKey); ?>
                    </th>
    <?php foreach ($kalakaOptions as $kalakaOption) : ?>
        <?php $kalakaValue = FieldMarkup::text($kalakaOption, 'value'); ?>
                    <td>
                        <label<?php echo FieldMarkup::classAttribute(ElementRole::Option); ?>>
                            <input type="radio" name="<?php echo esc_attr($kalakaRowKey); ?>"
                                value="<?php echo esc_attr($kalakaValue); ?>"<?php
                                echo FieldMarkup::classAttribute(ElementRole::ChoiceControl),
                                    $kalakaRequired ? ' required' : '',
                                    FieldMarkup::prefilledHas($kalakaRowKey, $kalakaValue) ? ' checked' : '';
                                $kalakaName = $kalakaPlain($kalakaRowLabel) . ': '
                                    . $kalakaPlain(FieldMarkup::text($kalakaOption, 'label'));
                                ?> aria-label="<?php echo esc_attr($kalakaName); ?>">
                            <span class="kalaka-visually-hidden kalaka-choice-grid__option"><?php
                                echo FieldMarkup::title(FieldMarkup::text($kalakaOption, 'label'));
                            ?></span>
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
