<?php

declare(strict_types=1);

namespace Kalaka\Registrations\Api;

use Kalaka\Forms\Api\SignUp;
use Kalaka\Registrations\Account\SignUpPage;

/**
 * What another module may know of an owner account (S15): whether it is one Kaláka created whose password
 * was never set (`kalaka_unverified`), and its set-password link. The mail's context reads them
 * (`account.unverified`, `account.password_link`).
 */
final class Accounts
{
    /** Whether the account is one Kaláka created whose password was never set through a reset link. */
    public function isUnverified(int $userId): bool
    {
        return SignUpPage::isUnverified($userId);
    }

    /**
     * A fresh link to WordPress's own "set new password" screen for the account
     * (`action=rp&key=…&login=…` on `wp_lostpassword_url()`), from
     * `get_password_reset_key()`. WordPress keeps one key per user, so making one replaces the
     * last: the newest link wins. It writes WordPress's user row, so it runs outside any use case (the sender
     * renders a mail outside one). Null when there is no such user or WordPress refuses a key.
     *
     * With `$formId` (the registration's slot form), the link carries the form's marker (`SignUp::MARKER`):
     * WordPress keeps it through its reset screens, and the login after the password is set lands on the
     * account's newest registration's secret link, as any other login does (registrations-and-identity.md,
     * "Access"); the form's page, resolved on the server (`SignUp::page()`), is only the fallback of that
     * login link (OP1, owner 2026-11-17 and the 2026-11-30 login-landing ruling). On a WooCommerce site the
     * marker holds once https://github.com/reformatus/kalaka/pull/260 (N825) removes WooCommerce's
     * `lostpassword_url` override (code comment, not UI).
     */
    public function passwordLink(int $userId, ?int $formId = null): ?string
    {
        $user = get_userdata($userId);
        if (!$user instanceof \WP_User) {
            return null;
        }
        $key = get_password_reset_key($user);
        if ($key instanceof \WP_Error) {
            return null;
        }

        // WordPress's own lost-password address (it passes `lostpassword_url`, so a login-page plugin's
        // screen is used) with the reset screen's arguments, never a fixed `wp-login.php` address.
        // `add_query_arg()` does not encode values: key and login are encoded here, as `retrieve_password()` does.
        $link = add_query_arg(
            ['action' => 'rp', 'key' => rawurlencode($key), 'login' => rawurlencode($user->user_login)],
            wp_lostpassword_url()
        );

        return $formId === null ? $link : $link . '&' . SignUp::MARKER . '=' . $formId;
    }
}
