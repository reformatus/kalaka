<?php

/**
 * The price preview block (S75, events-and-forms.md "Forms implementation"): the markup `FormPage::view()`
 * computed for the form's current answers; nothing outside a form page, on an additional form, or for a form
 * without the block.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the markup PricePreviewMarkup escapes
echo \Kalaka\Forms\Engine\FormPage::pricePreviewBlock();
