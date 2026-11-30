<?php

declare(strict_types=1);

namespace Kalaka\Portal\Api;

use Kalaka\Admin\Api\Access;
use Kalaka\Events\Api\Events;
use Kalaka\Forms\Api\SignUp;
use Kalaka\Foundation\Api\Entry\Boundary;
use Kalaka\Foundation\Api\LoadState;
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
 * Only WordPress's own login screen is covered, through core's `login_redirect`: WooCommerce's checkout, order
 * and My Account logins carry their return elsewhere and keep WooCommerce's landing. Nothing here sets the
 * active-registration cookie: the link handler does, exactly as after a link followed from a mail.
 */
final class LoginLanding
{
    /**
     * `login_redirect` at priority 20, after `Account\SignUpPage`'s return marker (priority 10): the form's return
     * first, then an explicit request `redirect_to`, then a participant's registration, then WordPress's own answer.
     *
     * @internal
     * @param mixed $redirect WordPress's landing
     * @param mixed $requested the request's `redirect_to`, as wp-login.php passes it (its default included)
     * @param mixed $user the account that just logged in
     */
    public function loginRedirect(mixed $redirect, mixed $requested = '', mixed $user = null): mixed
    {
        if (self::explicit($requested) || self::formReturn()) {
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
            if (self::staff($user)) {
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
     * Whether the account is staff, keeping WordPress's landing: full access, a grant on any event, or a
     * WordPress capability whose own landing is the admin side (wp-login.php sends such an account to the
     * dashboard or its profile).
     */
    private static function staff(\WP_User $user): bool
    {
        return Access::mayReachAdmin($user->ID)
            || user_can($user, 'edit_posts')
            || user_can($user, 'manage_options')
            || user_can($user, 'manage_woocommerce');
    }

    /**
     * The redirect target page of the one event that is open for registration and has a target; null when no
     * event has one, when several do, when the site is closed, or when the target is no longer a published page.
     */
    private function eventLanding(): ?string
    {
        if (!LoadState::current()->isOpen()) {
            return null;
        }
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
     * Whether the request asks for a destination of its own. wp-login.php always posts a hidden `redirect_to`,
     * defaulting to `admin_url()`, and treats `''`, `wp-admin/` and `admin_url()` as its default (its own check):
     * those are not explicit. `$requested` is what wp-login.php passes as the filter's second argument; when it
     * carries nothing, the raw request is read.
     */
    private static function explicit(mixed $requested): bool
    {
        $value = is_string($requested) && $requested !== '' ? $requested : null;
        if ($value === null) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- deciding a landing, not acting on a form
            $raw = $_REQUEST['redirect_to'] ?? null;
            $value = is_string($raw) ? wp_unslash($raw) : null;
        }

        return $value !== null && !self::wpLoginsDefault($value);
    }

    /**
     * Whether wp-login.php treats the value as no request: `''`, `wp-admin/` or `admin_url()`. wp-login.php
     * compares exactly; tolerating a missing or extra trailing slash is ours.
     */
    private static function wpLoginsDefault(string $value): bool
    {
        $value = untrailingslashit($value);

        return $value === '' || $value === 'wp-admin' || $value === untrailingslashit(admin_url());
    }

    /** Whether the login came from a registration form, whose own return (OP1) wins. */
    private static function formReturn(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- deciding a landing, not acting on a form
        $marker = $_REQUEST[SignUp::MARKER] ?? null;

        return is_string($marker) && $marker !== '';
    }
}
