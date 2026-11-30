<?php

declare(strict_types=1);

namespace Kalaka\Portal\Api;

use Kalaka\Admin\Api\Access;
use Kalaka\Events\Api\Events;
use Kalaka\Forms\Api\SignUp;
use Kalaka\Foundation\Api\Entry\Boundary;
use Kalaka\Foundation\Api\UseCase\Runner;
use Kalaka\Portal\ParticipantBlocks;
use Kalaka\Registrations\Api\Registrations;
use Kalaka\Registrations\Api\SecretLinks;

/**
 * Where a successful login lands (registrations-and-identity.md, "Access"): a participant's newest
 * `registered` or `waitlisted` registration's secret link on the status page, so the link handler makes it the
 * active registration. An account with none goes to the redirect target page of the one event open for
 * registration that has one. Staff keep WordPress's landing, as does an explicit `redirect_to` or a form's
 * return marker (OP1); with no target, or several, the landing it had stays.
 *
 * The login screen is WordPress's own, so core's `login_redirect` carries the answer there; WooCommerce's My
 * Account login form is a second screen and its own `woocommerce_login_redirect` carries it (the WooCommerce
 * extension hooks that one). Nothing here sets the active-registration cookie: the link handler does, exactly
 * as after a link followed from a mail.
 */
final class LoginLanding
{
    /**
     * `login_redirect`, after `Account\SignUpPage`'s return marker (priority 20): the form's return first, then
     * an explicit request `redirect_to`, then a participant's registration, then WordPress's own answer.
     *
     * @internal
     * @param mixed $redirect WordPress's landing
     * @param mixed $requested the request's raw `redirect_to` (WordPress's defaulted value is not it)
     * @param mixed $user the account that just logged in
     */
    public function loginRedirect(mixed $redirect, mixed $requested = '', mixed $user = null): mixed
    {
        if (self::explicit($requested) || self::formReturn()) {
            return $redirect;
        }

        return $this->landing($redirect, $user);
    }

    /**
     * `woocommerce_login_redirect` (My Account's login form), after WooCommerce's own filter (priority 20):
     * the form's return marker and an explicit request `redirect_to` still win.
     *
     * @internal
     * @param mixed $redirect WooCommerce's landing
     * @param mixed $user the account that just logged in
     */
    public function wooCommerceRedirect(mixed $redirect, mixed $user = null): mixed
    {
        if (self::explicit(null) || self::formReturn()) {
            return $redirect;
        }

        return $this->landing($redirect, $user);
    }

    /** The participant's landing: their registration's secret link, else an event's target, else unchanged. */
    private function landing(mixed $redirect, mixed $user): mixed
    {
        if (!$user instanceof \WP_User || $user->ID < 1) {
            return $redirect;
        }

        try {
            if (Access::mayReachAdmin($user->ID)) {
                return $redirect;
            }
            $key = (new Registrations())->newestOwned($user->ID);
            if ($key === null) {
                return $this->eventLanding() ?? $redirect;
            }
            $page = ParticipantBlocks::statusPage();
            $link = $page === null ? null : (new SecretLinks())->url($key, $page);

            return $link ?? $redirect;
        } catch (\Throwable $error) {
            // A login must land even when the read does not: keep the landing it had.
            Boundary::report('landing a participant after login', $error);

            return $redirect;
        }
    }

    /**
     * The redirect target page of the one event that is open for registration and has a target; null when no
     * event has one, when several do, or when the target is no longer a published page.
     */
    private function eventLanding(): ?string
    {
        $now = Runner::current()->clock()->now();
        $pageId = null;
        foreach ((new Events())->published() as $event) {
            if ($event->loginRedirectPageId === null || !$event->registrationWindowContains($now)) {
                continue;
            }
            if ($pageId !== null) {
                return null;
            }
            $pageId = $event->loginRedirectPageId;
        }
        if ($pageId === null) {
            return null;
        }
        $post = get_post($pageId);
        if (!$post instanceof \WP_Post || $post->post_type !== 'page' || $post->post_status !== 'publish') {
            return null;
        }
        $link = get_permalink($post);

        return $link !== '' ? $link : null;
    }

    /**
     * Whether the request carries an explicit destination. WordPress's `$requested` is the login screen's own raw
     * `redirect_to`; otherwise the raw request is read (the value WordPress defaults to `admin_url()` is not in it).
     */
    private static function explicit(mixed $requested): bool
    {
        if (is_string($requested) && $requested !== '') {
            return true;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- deciding a landing, not acting on a form
        $value = $_REQUEST['redirect_to'] ?? null;

        return is_string($value) && wp_unslash($value) !== '';
    }

    /** Whether the login came from a registration form, whose own return (OP1) wins. */
    private static function formReturn(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- deciding a landing, not acting on a form
        $marker = $_REQUEST[SignUp::MARKER] ?? null;

        return is_string($marker) && $marker !== '';
    }
}
