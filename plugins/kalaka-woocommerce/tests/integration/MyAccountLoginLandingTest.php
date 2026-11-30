<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\WooCommerce;

use Kalaka\Forms\Api\SignUp;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\RegistrationStatus;
use Kalaka\Registrations\Api\SecretLinks;
use Kalaka\Tests\Integration\Portal\PortalTestCase;

/**
 * registrations-and-identity.md, "Access": a login through My Account's own form lands like one at WordPress's
 * own screen. Its default landing, the My Account page, is not an explicit return, so a participant lands on the
 * secret link of their newest owned `registered` or `waitlisted` registration; staff and any other return keep
 * their landing. A login at checkout keeps WooCommerce's landing, as the order pages do.
 */
final class MyAccountLoginLandingTest extends PortalTestCase
{
    private int $account;

    private int $checkout;

    private ?string $statusPage = null;

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case names this hook in snake case
    public function set_up(): void
    {
        parent::set_up();

        $this->account = self::factory()->post->create(
            ['post_type' => 'page', 'post_status' => 'publish', 'post_content' => '[woocommerce_my_account]']
        );
        $this->checkout = self::factory()->post->create(
            ['post_type' => 'page', 'post_status' => 'publish', 'post_content' => '[woocommerce_checkout]']
        );
        update_option('woocommerce_myaccount_page_id', $this->account);
        update_option('woocommerce_checkout_page_id', $this->checkout);
        wp_set_current_user(0);
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case names this hook in snake case
    public function tear_down(): void
    {
        $_REQUEST = [];
        wp_set_current_user(0);

        parent::tear_down();
    }

    public function testAMyAccountLoginLandsOnTheNewestOwnedRegistration(): void
    {
        $user = $this->user();
        $older = $this->owned($user, '12A3', RegistrationStatus::Registered, '2026-11-30 08:00:00');
        $newer = $this->owned($user, '00A0', RegistrationStatus::Waitlisted, '2026-11-30 09:00:00');
        $page = $this->statusPage();

        self::assertSame(
            (new SecretLinks())->url($newer, $page),
            $this->login($this->accountPage(), $user)
        );
        self::assertNotSame((new SecretLinks())->url($older, $page), $this->login($this->accountPage(), $user));
    }

    public function testAStaffMyAccountLoginKeepsMyAccount(): void
    {
        $staff = $this->fullAccessUser();
        $this->owned($staff, '12A3', RegistrationStatus::Registered, '2026-11-30 08:00:00');
        $this->statusPage();
        $account = $this->accountPage();

        self::assertSame($account, $this->login($account, $staff));
    }

    public function testACheckoutLoginKeepsWooCommercesLanding(): void
    {
        $user = $this->user();
        $this->owned($user, '12A3', RegistrationStatus::Registered, '2026-11-30 08:00:00');
        $this->statusPage();
        $checkout = (string) wc_get_page_permalink('checkout');

        self::assertSame($checkout, $this->login($checkout, $user));
    }

    public function testAMyAccountLoginWithItsOwnReturnKeepsThatReturn(): void
    {
        $user = $this->user();
        $this->owned($user, '12A3', RegistrationStatus::Registered, '2026-11-30 08:00:00');
        $this->statusPage();
        $target = home_url('/koszonjuk/');

        self::assertSame($target, $this->login($target, $user));
    }

    public function testARegistrationFormsReturnMarkerKeepsMyAccount(): void
    {
        $user = $this->user();
        $this->owned($user, '12A3', RegistrationStatus::Registered, '2026-11-30 08:00:00');
        $this->statusPage();
        $account = $this->accountPage();

        $_REQUEST = [SignUp::MARKER => '1'];

        self::assertSame($account, $this->login($account, $user));
    }

    /** What WooCommerce does at the end of a login on My Account's own form. */
    private function login(string $redirect, int $user): mixed
    {
        return apply_filters('woocommerce_login_redirect', $redirect, get_userdata($user));
    }

    /** WooCommerce's own landing for a form that carried no return. */
    private function accountPage(): string
    {
        return (string) wc_get_page_permalink('myaccount');
    }

    private function user(): int
    {
        return self::factory()->user->create(['role' => 'subscriber']);
    }

    private function owned(int $user, string $code, RegistrationStatus $status, string $createdAt): RegistrationKey
    {
        $registration = $this->newRegistration(self::EVENT, $code, $status, $createdAt);
        $registration->ownerUserId = $user;
        $this->insertRegistration($registration);

        return $registration->key;
    }

    private function statusPage(): string
    {
        if ($this->statusPage === null) {
            $page = self::factory()->post->create([
                'post_type' => 'page',
                'post_status' => 'publish',
                'post_content' => '<!-- wp:kalaka/status /-->',
            ]);
            $this->statusPage = (string) get_permalink($page);
        }

        return $this->statusPage;
    }
}
