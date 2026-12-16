<?php

/**
 * The status-link button block (#416): the link to the registration's status page, with the secret
 * link of the after-submit render in progress (`Forms\StatusLinkMarkup`); nothing outside it.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the markup StatusLinkMarkup escapes
echo \Kalaka\Forms\StatusLinkMarkup::render();
