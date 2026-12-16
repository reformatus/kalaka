<?php

declare(strict_types=1);

namespace Kalaka\Forms;

use Kalaka\Forms\Api\AfterSubmit;
use Kalaka\Forms\Api\StatusLinkButton;
use Kalaka\Forms\Api\ThemeStyle;
use Kalaka\Forms\Engine\Value\RenderStack;

/**
 * What the status-link button block (`kalaka/status-link-button`) renders: a link with the form's
 * button classes (`ThemeStyle::buttonClass()`, as the form's own buttons) to the registration's
 * status page with the secret link of the render in progress (`Api\AfterSubmit::LINK`, the same
 * link value a mail carries as `registration.link`). Outside a `Values::render()` of the
 * after-submit section, and when its link is none (no registration's link was given), it renders
 * nothing.
 */
final class StatusLinkMarkup
{
    public static function render(): string
    {
        $context = RenderStack::current();
        if ($context === null || !$context->has(AfterSubmit::LINK)) {
            return '';
        }
        $link = $context->get(AfterSubmit::LINK)->text;
        if ($link === '') {
            return '';
        }

        return '<a href="' . esc_url($link) . '" class="' . esc_attr(ThemeStyle::buttonClass()) . '">'
            . esc_html(StatusLinkButton::TEXT) . '</a>';
    }
}
