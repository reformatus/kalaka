<?php

/**
 * Server render of the consent field: events-and-forms.md, "Forms implementation" and "Fields". The markup is
 * `Kalaka\Forms\Engine\FieldMarkup`'s, with the theme adapter's classes and wrapper: the `label` wraps the
 * checkbox and its title, and the field's description follows it.
 *
 * @var array<string, mixed> $attributes
 */

declare(strict_types=1);

use Kalaka\Forms\Api\ElementRole;
use Kalaka\Forms\Engine\FieldMarkup;

defined('ABSPATH') || exit;

// A consent is always a `div`, never a `p` (some themes hide `p input[type=checkbox]`).
$kalakaKey = FieldMarkup::text($attributes, 'key');
$kalakaRequired = FieldMarkup::flag($attributes, 'required');
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- FieldMarkup escapes what it builds
?>
<div <?php echo FieldMarkup::wrapperAttributes($kalakaKey, true); ?>>
    <label<?php echo FieldMarkup::classAttribute(ElementRole::Label); ?>>
        <input type="checkbox" name="<?php echo esc_attr($kalakaKey); ?>" value="1"<?php
            echo FieldMarkup::describedBy($kalakaKey, $attributes),
                FieldMarkup::classAttribute(ElementRole::ChoiceControl), $kalakaRequired ? ' required' : '',
                FieldMarkup::prefilled($kalakaKey) === true ? ' checked' : ''; ?>>
        <?php
        echo FieldMarkup::title(FieldMarkup::text($attributes, 'label')), FieldMarkup::requiredMarker($kalakaRequired);
        ?>
    </label>
    <?php echo FieldMarkup::description($kalakaKey, $attributes); ?>
    <?php echo FieldMarkup::errorElement($kalakaKey); ?>
</div>
<?php
// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
