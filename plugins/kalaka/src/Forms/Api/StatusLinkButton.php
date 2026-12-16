<?php

declare(strict_types=1);

namespace Kalaka\Forms\Api;

/**
 * The status-link button block (`kalaka/status-link-button`, #416): a placeable block with no
 * attributes that renders a link, styled as the form's button, to the registration's status page
 * with the secret link of the after-submit context (`Api\AfterSubmit::LINK`, the same link value
 * the mail carries as `registration.link`). It works only inside the after-submit section; the
 * definition parser refuses it in the form itself.
 */
final class StatusLinkButton
{
    public const BLOCK = 'kalaka/status-link-button';

    /** The link's text (owner, 2026-12-16). */
    public const TEXT = 'Tovább a jelentkezésemre';
}
