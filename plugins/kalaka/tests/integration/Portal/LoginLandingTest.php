<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Portal;

use Kalaka\Forms\Api\SignUp;
use Kalaka\Portal\Api\LoginLanding;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\RegistrationStatus;
use Kalaka\Registrations\Api\SecretLinks;

/**
 * registrations-and-identity.md, "Access": a login lands on the newest owned `registered` or `waitlisted`
 * registration's secret link on the status page; staff, an explicit return and a form's return keep their
 * landing, and an account with no such registration keeps WordPress's.
 */
final class LoginLandingTest extends PortalTestCase
{
    private ?string $statusPage = null;

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case names this hook in snake case
    public function tear_down(): void
    {
        $_REQUEST = [];

        parent::tear_down();
    }

    public function testTheNewestRegisteredOrWaitlistedRegistrationIsChosenAndWithdrawnAndRemovedAreIgnored(): void
    {
        $user = $this->user();
        $older = $this->owned($user, '12A3', RegistrationStatus::Registered, '2026-11-30 08:00:00');
        $newer = $this->owned($user, '00A0', RegistrationStatus::Waitlisted, '2026-11-30 09:00:00');
        $this->owned($user, '00A5', RegistrationStatus::Withdrawn, '2026-11-30 10:00:00');
        $this->owned($user, '00A8', RegistrationStatus::Removed, '2026-11-30 11:00:00');
        $page = $this->statusPage();

        self::assertSame(
            (new SecretLinks())->url($newer, $page),
            $this->login($user)
        );
        self::assertNotSame((new SecretLinks())->url($older, $page), $this->login($user));
    }

    public function testAnExplicitRedirectToWins(): void
    {
        $user = $this->user();
        $this->owned($user, '12A3', RegistrationStatus::Registered, '2026-11-30 08:00:00');
        $page = $this->statusPage();
        $explicit = home_url('/explicit/');
        $admin = admin_url();

        // WordPress's defaulted value is not the request's: the raw requested one wins.
        $_REQUEST = ['redirect_to' => $explicit];
        self::assertSame($explicit, apply_filters('login_redirect', $explicit, '', get_userdata($user)));

        unset($_REQUEST['redirect_to']);
        self::assertSame(
            (new SecretLinks())->url(new RegistrationKey(self::EVENT, '12A3'), $page),
            apply_filters('login_redirect', $admin, '', get_userdata($user))
        );
    }

    public function testAFormReturnMarkerWins(): void
    {
        $user = $this->user();
        $this->owned($user, '12A3', RegistrationStatus::Registered, '2026-11-30 08:00:00');
        $this->statusPage();
        $admin = admin_url();

        $_REQUEST = [SignUp::MARKER => '1'];

        self::assertSame($admin, apply_filters('login_redirect', $admin, '', get_userdata($user)));
    }

    public function testStaffKeepWordPressesLanding(): void
    {
        $full = $this->fullAccessUser();
        $this->owned($full, '12A3', RegistrationStatus::Registered, '2026-11-30 08:00:00');
        $granted = $this->user();
        $this->owned($granted, '00A0', RegistrationStatus::Registered, '2026-11-30 09:00:00');
        $this->grant($granted);
        $this->statusPage();
        $admin = admin_url();

        self::assertSame($admin, $this->login($full));
        self::assertSame($admin, $this->login($granted));
    }

    public function testAnAccountWithoutARegisteredOrWaitlistedRegistrationKeepsTheLanding(): void
    {
        $user = $this->user();
        $this->owned($user, '12A3', RegistrationStatus::Withdrawn, '2026-11-30 08:00:00');
        $this->statusPage();
        $admin = admin_url();

        self::assertSame($admin, $this->login($user));
    }

    public function testWithoutAStatusPageTheLandingIsUnchanged(): void
    {
        $user = $this->user();
        $this->owned($user, '12A3', RegistrationStatus::Registered, '2026-11-30 08:00:00');
        $admin = admin_url();

        self::assertSame($admin, $this->login($user));
    }

    private function login(int $user): mixed
    {
        return apply_filters('login_redirect', admin_url(), '', get_userdata($user));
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

    private function grant(int $user): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_grants', [
            'event_id' => self::EVENT,
            'version' => 1,
            'user_id' => $user,
            'actions' => '[]',
        ]);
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
