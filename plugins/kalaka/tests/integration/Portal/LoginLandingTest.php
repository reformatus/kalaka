<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Portal;

use Kalaka\Admin\Api\Access;
use Kalaka\Forms\Api\SignUp;
use Kalaka\Foundation\Api\LoadFailure;
use Kalaka\Foundation\Api\LoadState;
use Kalaka\Portal\Api\LoginLanding;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\RegistrationStatus;
use Kalaka\Registrations\Api\SecretLinks;

/**
 * registrations-and-identity.md, "Access": a login at WordPress's own screen lands on the newest owned
 * `registered` or `waitlisted` registration's secret link on the status page; an account with none goes to the
 * redirect target page of the one open event that has one; staff, an explicit return and a form's return keep
 * their landing, and with no target or several the landing stays WordPress's. WordPress's default
 * `redirect_to` (`admin_url()`, `wp-admin/`) is not an explicit return, nor is the reset screens' "Log in"
 * link, whose form's page is only the fallback (owner's 2026-11-30 login-landing ruling).
 */
final class LoginLandingTest extends PortalTestCase
{
    private ?string $statusPage = null;

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case names this hook in snake case
    public function tear_down(): void
    {
        $_REQUEST = [];
        $_COOKIE = [];
        SignUp::resetReturnClaim();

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

    public function testWordPressesDefaultRedirectToIsNotExplicit(): void
    {
        $user = $this->user();
        $registration = $this->owned($user, '12A3', RegistrationStatus::Registered, '2026-11-30 08:00:00');
        $page = $this->statusPage();
        $expected = (new SecretLinks())->url($registration, $page);
        $admin = admin_url();

        // wp-login.php always posts a hidden redirect_to, defaulting to admin_url(), and treats these as its own.
        $defaults = [$admin, rtrim($admin, '/'), 'wp-admin/', 'wp-admin', ''];
        foreach ($defaults as $default) {
            $_REQUEST = ['redirect_to' => $default];
            self::assertSame(
                $expected,
                apply_filters('login_redirect', $admin, $default, get_userdata($user)),
                $default
            );
        }

        unset($_REQUEST['redirect_to']);
        self::assertSame($expected, apply_filters('login_redirect', $admin, '', get_userdata($user)));
    }

    public function testARealRedirectToKeepsItsLanding(): void
    {
        $user = $this->user();
        $this->owned($user, '12A3', RegistrationStatus::Registered, '2026-11-30 08:00:00');
        $this->statusPage();
        $explicit = home_url('/explicit/');

        $_REQUEST = ['redirect_to' => $explicit];

        self::assertSame($explicit, apply_filters('login_redirect', $explicit, $explicit, get_userdata($user)));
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

    public function testWordPressAdministratorsAndEditorsWithoutKalakaAccessKeepWordPressesLanding(): void
    {
        $administrator = self::factory()->user->create(['role' => 'administrator']);
        $editor = self::factory()->user->create(['role' => 'editor']);
        self::assertFalse(Access::mayReachAdmin($administrator));
        self::assertFalse(Access::mayReachAdmin($editor));
        $this->owned($administrator, '12A3', RegistrationStatus::Registered, '2026-11-30 08:00:00');
        $this->owned($editor, '00A0', RegistrationStatus::Registered, '2026-11-30 09:00:00');
        $this->statusPage();
        $admin = admin_url();

        // A secret link would end in wp-login.php's admin-email confirmation screen, not on the registration.
        self::assertSame($admin, $this->login($administrator));
        self::assertSame($admin, $this->login($editor));
    }

    public function testAWpErrorUserKeepsTheLanding(): void
    {
        $this->owned($this->user(), '12A3', RegistrationStatus::Registered, '2026-11-30 08:00:00');
        $this->statusPage();
        $admin = admin_url();

        self::assertSame($admin, apply_filters('login_redirect', $admin, '', new \WP_Error()));
        self::assertSame($admin, apply_filters('login_redirect', $admin, ''));
    }

    public function testAnAccountWithoutARegisteredOrWaitlistedRegistrationKeepsTheLanding(): void
    {
        $user = $this->user();
        $this->owned($user, '12A3', RegistrationStatus::Withdrawn, '2026-11-30 08:00:00');
        $this->statusPage();
        $admin = admin_url();

        self::assertSame($admin, $this->login($user));
    }

    public function testAnAccountWithoutARegistrationGoesToTheOneOpenEventsPublishedTarget(): void
    {
        $user = $this->user();
        $this->owned($user, '12A3', RegistrationStatus::Withdrawn, '2026-11-30 08:00:00');
        $page = $this->publishedPage();
        $this->openEvent($page);

        self::assertSame(get_permalink($page), $this->login($user));
    }

    /** @return iterable<string, array{string}> */
    public static function unpublishedPageStatuses(): iterable
    {
        yield 'draft' => ['draft'];
        yield 'trash' => ['trash'];
    }

    /** @dataProvider unpublishedPageStatuses */
    public function testATargetOnAPageThatIsNoLongerPublishedKeepsTheLanding(string $status): void
    {
        $user = $this->user();
        $page = $this->publishedPage();
        $this->openEvent($page);
        wp_update_post(['ID' => $page, 'post_status' => $status]);

        self::assertSame(admin_url(), $this->login($user));
    }

    public function testTwoOpenEventsWithTargetsKeepTheLanding(): void
    {
        $user = $this->user();
        $this->openEvent($this->publishedPage('Egy'));
        $this->openEvent($this->publishedPage('Kettő'));

        self::assertSame(admin_url(), $this->login($user));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function closedEvents(): iterable
    {
        yield 'closed window' => [['registration_closes_at' => '2026-11-30 07:00:00.000000']];
        yield 'archived' => [['state' => 'archived']];
    }

    /** @dataProvider closedEvents */
    public function testATargetOnlyOnAClosedOrArchivedEventKeepsTheLanding(array $columns): void
    {
        $user = $this->user();
        $this->openEvent($this->publishedPage(), $columns);

        self::assertSame(admin_url(), $this->login($user));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function unopenedEvents(): iterable
    {
        yield 'not yet open' => [['registration_opens_at' => '2026-12-31 00:00:00.000000']];
        yield 'draft' => [['state' => 'draft']];
    }

    /** @dataProvider unopenedEvents */
    public function testATargetOnAnEventNotOpenForRegistrationIsNotUsed(array $columns): void
    {
        $user = $this->user();
        $this->openEvent($this->publishedPage(), $columns);

        self::assertSame(admin_url(), $this->login($user));
    }

    public function testWhileTheSiteIsClosedTheTargetIsNotUsed(): void
    {
        $user = $this->user();
        $this->openEvent($this->publishedPage());

        try {
            LoadState::record([new LoadFailure('x', 'y')]);
            self::assertSame(admin_url(), $this->login($user));
        } finally {
            LoadState::record([]);
        }
    }

    public function testARegistrationWinsOverAnOpenEventsTarget(): void
    {
        $user = $this->user();
        $registration = $this->owned($user, '12A3', RegistrationStatus::Registered, '2026-11-30 08:00:00');
        $page = $this->statusPage();
        $this->openEvent($this->publishedPage());

        self::assertSame((new SecretLinks())->url($registration, $page), $this->login($user));
    }

    public function testTheEventTargetNeverBeatsAnExplicitReturnOrStaff(): void
    {
        $this->openEvent($this->publishedPage());
        $explicit = home_url('/explicit/');
        $_REQUEST = ['redirect_to' => $explicit];
        self::assertSame($explicit, apply_filters('login_redirect', $explicit, '', get_userdata($this->user())));

        unset($_REQUEST['redirect_to']);
        self::assertSame(admin_url(), $this->login($this->fullAccessUser()));
    }

    public function testWithoutAStatusPageTheLandingIsUnchanged(): void
    {
        $user = $this->user();
        $this->owned($user, '12A3', RegistrationStatus::Registered, '2026-11-30 08:00:00');
        $admin = admin_url();

        self::assertSame($admin, $this->login($user));
    }

    public function testAnAccountLoginWithItsOwnDefaultLandingLandsOnTheRegistration(): void
    {
        $user = $this->user();
        $registration = $this->owned($user, '12A3', RegistrationStatus::Registered, '2026-11-30 08:00:00');
        $page = $this->statusPage();
        $account = home_url('/fiokom/');

        // My Account's own landing is that form's "no return", so a participant lands as at WordPress's screen.
        self::assertSame(
            (new SecretLinks())->url($registration, $page),
            (new LoginLanding())->participantLanding($account, get_userdata($user), $account)
        );
        self::assertSame(
            (new SecretLinks())->url($registration, $page),
            (new LoginLanding())->participantLanding(untrailingslashit($account) . '/', get_userdata($user), $account)
        );
    }

    public function testAnAccountLoginWithAnotherLandingAFormReturnOrStaffKeepsItsLanding(): void
    {
        $user = $this->user();
        $this->owned($user, '12A3', RegistrationStatus::Registered, '2026-11-30 08:00:00');
        $this->statusPage();
        $account = home_url('/fiokom/');
        $elsewhere = home_url('/koszonjuk/');
        $landing = new LoginLanding();

        // Anything but that screen's own default is an explicit return.
        self::assertSame($elsewhere, $landing->participantLanding($elsewhere, get_userdata($user), $account));

        // A registration form's return marker wins, as at WordPress's own screen.
        $_REQUEST = [SignUp::MARKER => '1'];
        self::assertSame($account, $landing->participantLanding($account, get_userdata($user), $account));
        $_REQUEST = [];

        // Staff keep that screen's landing too.
        $staff = $this->fullAccessUser();
        $this->owned($staff, '00A0', RegistrationStatus::Registered, '2026-11-30 09:00:00');
        self::assertSame($account, $landing->participantLanding($account, get_userdata($staff), $account));

        // A user that is no account at all is unchanged.
        self::assertSame($account, $landing->participantLanding($account, new \WP_Error(), $account));
    }

    /**
     * [UNAPPROVED N2200] A form's return address carried only as the requested destination — a social
     * provider's stale session entry from an abandoned popup attempt — is no explicit return: a plain
     * login lands on the participant's registration as any other, staff keep theirs, and a real explicit
     * destination still wins beside a live flow cookie. A return address nobody claimed — as the landing
     * itself (`$redirect` = `$requested`), no marker and no live flow cookie — is no kept landing either:
     * only a claim `SignUpPage` recorded for this login keeps it (see `SignUpPageTest`).
     */
    public function testAStaleReturnAddressDoesNotCountAsExplicitAndAClaimedReturnIsKept(): void
    {
        $user = $this->user();
        $registration = $this->owned($user, '12A3', RegistrationStatus::Registered, '2026-11-30 08:00:00');
        $page = $this->statusPage();
        $expected = (new SecretLinks())->url($registration, $page);
        $stale = SignUp::returnUrl(999, home_url('/jelentkezes/'), true);
        $admin = admin_url();

        $_REQUEST = [];
        $_COOKIE = [];
        self::assertSame($expected, apply_filters('login_redirect', $admin, $stale, get_userdata($user)));
        self::assertSame($expected, apply_filters('login_redirect', '', $stale, get_userdata($user)));

        $staff = $this->fullAccessUser();
        self::assertSame($admin, apply_filters('login_redirect', $admin, $stale, get_userdata($staff)));

        $explicit = home_url('/explicit/');
        $_COOKIE = [SignUp::FLOW_COOKIE => SignUp::flowToken(999, true, time())];
        self::assertSame($explicit, apply_filters('login_redirect', $explicit, $explicit, get_userdata($user)));

        $_COOKIE = [];
        // The return address as the landing itself, unclaimed (no marker, no live flow): the participant
        // landing runs, through the whole filter chain and at `LoginLanding` alone.
        self::assertSame($expected, apply_filters('login_redirect', $stale, $stale, get_userdata($user)));
        self::assertSame(
            $expected,
            (new LoginLanding())->loginRedirect($stale, $stale, get_userdata($user))
        );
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

    private function publishedPage(string $title = 'Nyitó oldal'): int
    {
        return self::factory()->post->create([
            'post_type' => 'page',
            'post_status' => 'publish',
            'post_title' => $title,
        ]);
    }

    /**
     * A published event open for registration at the test clock (2026-11-30 08:00 UTC) with a login target;
     * `$columns` override the defaults, such as the state or the closing point.
     *
     * @param array<string, mixed> $columns
     */
    private function openEvent(int $pageId, array $columns = []): int
    {
        global $wpdb;
        $inserted = $wpdb->insert($wpdb->prefix . 'kalaka_events', $columns + [
            'version' => 1,
            'name' => 'Nyílt tábor',
            'state' => 'published',
            'currency' => 'HUF',
            'capacity' => 100,
            'points' => '[]',
            'registration_opens_at' => '2026-11-01 00:00:00.000000',
            'registration_closes_at' => '2026-12-31 00:00:00.000000',
            'login_redirect_page_id' => $pageId,
        ]);
        self::assertNotFalse($inserted);

        return (int) $wpdb->insert_id;
    }
}
