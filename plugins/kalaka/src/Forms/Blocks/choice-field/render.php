<?php

/**
 * Server render of the choice field: events-and-forms.md, "Forms implementation" and "Fields". The markup is
 * `Kalaka\Forms\Engine\FieldMarkup`'s, with the theme adapter's classes and wrapper: the title as the
 * `legend`, the field's description under it, then one `label` per option, holding the control, the option's
 * label text and its description (when the form gives one).
 *
 * A choice field none of whose options is offered (each option's condition is on an unanswered field, say)
 * renders nothing, but keeps its wrapper, hidden and marked `data-kalaka-no-options`: the page's script counts
 * it as shown, shows it with its message when that is the form's only error, and a re-fetch brings its
 * options back into the same wrapper (events-and-forms.md, "Conditions").
 *
 * @var array<string, mixed> $attributes
 */

declare(strict_types=1);

use Kalaka\Forms\Api\ElementRole;
use Kalaka\Forms\Engine\FieldMarkup;

defined('ABSPATH') || exit;

$kalakaKey = FieldMarkup::text($attributes, 'key');
$kalakaRequired = FieldMarkup::flag($attributes, 'required');
$kalakaMultiple = FieldMarkup::flag($attributes, 'multiple');
$kalakaOptions = is_array($attributes['options'] ?? null) ? $attributes['options'] : [];
$kalakaNoOptions = $kalakaOptions === [];
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- FieldMarkup escapes what it builds
?>
<div <?php
    echo FieldMarkup::wrapperAttributes($kalakaKey, true),
        $kalakaNoOptions ? ' hidden data-kalaka-no-options' : '';
?>>
    <fieldset<?php echo FieldMarkup::classAttribute(ElementRole::ChoiceGroup); ?>>
        <legend<?php echo FieldMarkup::classAttribute(ElementRole::Label); ?>><?php
            echo FieldMarkup::title(FieldMarkup::text($attributes, 'label')),
                FieldMarkup::requiredMarker($kalakaRequired);
        ?></legend>
        <?php echo FieldMarkup::description($kalakaKey, $attributes); ?>
<?php foreach ($kalakaOptions as $kalakaOption) : ?>
    <?php
    $kalakaOption = is_array($kalakaOption) ? $kalakaOption : [];
    /** @var array<string, mixed> $kalakaOption */
    $kalakaValue = FieldMarkup::text($kalakaOption, 'value');
    $kalakaOptionDescription = FieldMarkup::optionDescription($kalakaKey, $kalakaOption);
    $kalakaDescribed = FieldMarkup::describedBy(
        $kalakaKey,
        $attributes,
        $kalakaOptionDescription === '' ? [] : [FieldMarkup::optionDescriptionId($kalakaKey, $kalakaValue)]
    );
    // With a description inside the label, the control names the label text alone as its accessible name.
    $kalakaLabelled = $kalakaOptionDescription === ''
        ? ''
        : FieldMarkup::optionLabelledBy($kalakaKey, $kalakaValue);
    $kalakaLabelId = $kalakaOptionDescription === ''
        ? ''
        : FieldMarkup::optionLabelId($kalakaKey, $kalakaValue);
    ?>
        <label<?php echo FieldMarkup::classAttribute(ElementRole::Option); ?>>
    <?php if ($kalakaMultiple) : ?>
            <input type="checkbox" name="<?php echo esc_attr($kalakaKey); ?>[]"
                value="<?php echo esc_attr($kalakaValue); ?>"<?php
                echo $kalakaLabelled, $kalakaDescribed, FieldMarkup::classAttribute(ElementRole::ChoiceControl),
                    FieldMarkup::prefilledHas($kalakaKey, $kalakaValue) ? ' checked' : ''; ?>>
    <?php else : ?>
            <input type="radio" name="<?php echo esc_attr($kalakaKey); ?>"
                value="<?php echo esc_attr($kalakaValue); ?>"<?php
                echo $kalakaLabelled, $kalakaDescribed, FieldMarkup::classAttribute(ElementRole::ChoiceControl),
                    $kalakaRequired ? ' required' : '',
                    FieldMarkup::prefilledHas($kalakaKey, $kalakaValue) ? ' checked' : ''; ?>>
    <?php endif; ?>
            <span class="kalaka-field__option-text"><?php
                echo FieldMarkup::optionLabel(FieldMarkup::text($kalakaOption, 'label'), $kalakaLabelId),
                    $kalakaOptionDescription;
            ?></span>
        </label>
<?php endforeach; ?>
    </fieldset>
    <?php echo FieldMarkup::errorElement($kalakaKey); ?>
</div>
<?php
// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
