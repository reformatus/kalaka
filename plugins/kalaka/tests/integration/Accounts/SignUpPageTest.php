<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Accounts;

use Kalaka\Forms\Api\SignUp;
use Kalaka\Portal\Api\LoginLanding;
use Kalaka\Registrations\Account\LoginName;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\SecretLinks;
use Kalaka\Registrations\Account\SettingsWarning;
use Kalaka\Registrations\Account\SignUpPage;

/**
 * S15: WordPress's own registration page as the sign-up (owner ruling 2026-11-14), the checks the native
 * sign-up research asks for, where PHP reaches them: the hidden login name, the account logged in at once,
 * the opaque nicename and author 404s, the flag off for social sign-ups, WordPress's mails suppressed,
 * `kalaka_unverified` and its clearing, the 7-day reset link, the marker-gated login URL, the return page
 * and the settings warning.
 */
final class SignUpPageTest extends AccountsTestCase
{
    /**
     * A POST to `wp-login.php?action=register` as core handles it: the hook, then `register_new_user()` with
     * the posted login and e-mail.
     *
     * @param array<string, string> $more
     */
    private function signUp(string $email, array $more = []): int|\WP_Error
    {
        // phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- a test
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $more
            + ['user_login' => 'amit-a-latogato-irt', 'user_email' => $email, 'redirect_to' => home_url('/')];
        $_REQUEST = $_POST;
        do_action('login_form_register');

        return register_new_user((string) $_POST['user_login'], (string) $_POST['user_email']);
        // phpcs:enable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
    }

    private function captured(callable $print): string
    {
        ob_start();
        $print();

        return (string) ob_get_clean();
    }

    public function testTheLoginNameIsAsciiFreeValidAndNeverEmpty(): void
    {
        self::factory()->user->create(['user_login' => 'teszt.anna', 'user_email' => 'other@example.org']);
        add_filter('illegal_user_logins', $illegal = static fn (): array => ['tilos']);

        self::assertSame('teszt.anna2', LoginName::from('Teszt.Anna@example.org'));
        self::assertSame('tilos2', LoginName::from('tilos@example.org'));
        self::assertSame('annatabor', LoginName::from('anna+tabor@example.org'));
        self::assertSame('rpd', LoginName::from('Árpád@example.org'));
        self::assertSame(LoginName::FALLBACK, LoginName::from(''));
        self::assertSame(LoginName::FALLBACK, LoginName::from('ő@example.org'));
        $long = LoginName::from(str_repeat('a', 80) . '@example.org');
        self::assertSame(50, strlen($long));
        foreach (['Teszt.Anna@example.org', 'tilos@example.org', '', str_repeat('a', 80) . '@x.org'] as $email) {
            $login = LoginName::from($email);
            self::assertTrue(validate_username($login), $login);
            self::assertLessThanOrEqual(60, strlen($login));
            self::assertMatchesRegularExpression('/\A[a-z0-9._-]+\z/', $login);
        }
        remove_filter('illegal_user_logins', $illegal);
    }

    public function testASignUpGetsTheHiddenLoginIsLoggedInAndUnverifiedWithAnOpaqueNicename(): void
    {
        $id = $this->signUp('teszt.anna@example.org');

        self::assertIsInt($id);
        $user = get_userdata($id);
        self::assertInstanceOf(\WP_User::class, $user);
        self::assertSame('teszt.anna', $user->user_login);
        self::assertSame(['subscriber'], array_values($user->roles));
        self::assertMatchesRegularExpression('/\Au[0-9a-f]{12}\z/', $user->user_nicename);
        self::assertSame($id, get_current_user_id());
        self::assertTrue(SignUpPage::isUnverified($id));
    }

    /**
     * Only a sign-up that carries a valid form marker is Kaláka's for the admin mail (the owner's ruling
     * 2026-11-18, #191 review C2-1, option (b)): a marked one gets WordPress's own new-user mail to the new
     * user (owner ruling 2026-12-14, R622) and none to the site admin, a direct `wp-login.php?action=register`
     * one gets both as on any site.
     */
    public function testWordPressesAdminMailIsSuppressedForAMarkedSignUpButTheUsersGoesOut(): void
    {
        $form = $this->openForm('optional');

        self::assertIsInt($this->signUp('teszt.anna@example.org', [SignUp::MARKER => (string) $form]));
        self::assertCount(1, $this->mails);
        self::assertContains('teszt.anna@example.org', array_column($this->mails, 'to'));

        SignUpPage::reset();
        $this->mails = [];
        self::assertIsInt($this->signUp('teszt.bence@example.org'));
        // To the user and to the admin, WordPress's own.
        self::assertCount(2, $this->mails);
        self::assertContains('teszt.bence@example.org', array_column($this->mails, 'to'));

        // A marker that names nothing valid (an event without accounts, a form that is not one) is no marker.
        foreach ([(string) $this->openForm('off'), '99999999', 'x'] as $marker) {
            SignUpPage::reset();
            $this->mails = [];
            self::assertIsInt($this->signUp('teszt.' . strtolower(wp_generate_password(6, false)) . '@example.org', [
                SignUp::MARKER => $marker,
            ]));
            self::assertCount(2, $this->mails, $marker);
        }
    }

    public function testASocialSignUpIsNotFlagged(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification -- a test sets the request
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['user_email' => 'teszt.bence@example.org'];
        $_REQUEST = $_POST + ['loginSocial' => 'google'];

        do_action('login_form_register');

        self::assertFalse(SignUpPage::flagged());
        self::assertArrayNotHasKey('user_login', $_POST);
        // phpcs:enable WordPress.Security.NonceVerification
        $id = self::factory()->user->create(['user_email' => 'teszt.bence@example.org']);
        self::assertFalse(SignUpPage::isUnverified($id));
    }

    public function testAGetIsNotFlagged(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';

        do_action('login_form_register');

        self::assertFalse(SignUpPage::flagged());
    }

    public function testTheFormsPageIsFoundAfterMoreThanOneBatchOfOtherPosts(): void
    {
        $form = $this->openForm('mandatory');
        // Older posts that mention Kaláka but place no form fill the first batch of 100 and then some.
        self::factory()->post->create_many(101, ['post_status' => 'publish', 'post_content' => 'Teszt kalaka']);
        $late = $this->placed($form);

        self::assertSame($late, SignUp::page($form));
    }

    public function testAnExistingEmailGetsWordPresssErrorWithALoginLinkBackToTheForm(): void
    {
        $form = $this->openForm('mandatory');
        $this->verifiedUser('teszt.csilla@example.org');

        $back = $this->placed($form);

        $result = $this->signUp('teszt.csilla@example.org', [SignUp::MARKER => (string) $form, 'redirect_to' => $back]);

        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertContains('email_exists', $result->get_error_codes());
        $message = $result->get_error_message('email_exists');
        // Back to the form through the return page (owner ruling 2026-11-18).
        self::assertStringContainsString('redirect_to=' . rawurlencode(SignUp::returnUrl($form, $back)), $message);
    }

    public function testTheLoginUrlReturnsToTheFormsOwnPageOnlyWithAValidMarker(): void
    {
        $form = $this->openForm('mandatory');
        $off = $this->openForm('off');
        $unplaced = $this->openForm('mandatory');
        $back = SignUp::returnUrl($form, $this->placed($form));
        $this->placed($off);

        self::assertStringNotContainsString('redirect_to', wp_login_url());

        $_REQUEST = [SignUp::MARKER => (string) $form];
        $url = wp_login_url();
        self::assertStringContainsString('redirect_to=' . rawurlencode($back), $url);
        self::assertStringContainsString(SignUp::MARKER . '=' . $form, $url);
        // A redirect the caller gives is kept.
        $given = home_url('/mas/');
        self::assertStringContainsString(rawurlencode($given), wp_login_url($given));

        // N25: a requested address that is not a page placing the form is ignored; the form's page wins.
        $_REQUEST = [SignUp::MARKER => (string) $form, 'redirect_to' => 'https://evil.example.com/'];
        self::assertStringContainsString('redirect_to=' . rawurlencode($back), wp_login_url());
        self::assertStringNotContainsString('evil.example.com', wp_login_url());
        $_REQUEST = [SignUp::MARKER => (string) $form, 'redirect_to' => home_url('/mas/')];
        self::assertStringContainsString('redirect_to=' . rawurlencode($back), wp_login_url());

        // A second page placing the form: the request picks it.
        $second = self::factory()->post->create([
            'post_type' => 'page',
            'post_content' => '[kalaka_form id="' . $form . '"]',
        ]);
        $_REQUEST = [SignUp::MARKER => (string) $form, 'redirect_to' => (string) get_permalink($second)];
        $picked = SignUp::returnUrl($form, (string) get_permalink($second));
        self::assertStringContainsString('redirect_to=' . rawurlencode($picked), wp_login_url());
        // A return page's own address picks by the page it carries.
        $_REQUEST = [SignUp::MARKER => (string) $form, 'redirect_to' => $picked];
        self::assertStringContainsString('redirect_to=' . rawurlencode($picked), wp_login_url());

        // No page places the form: WordPress's own login URL.
        $_REQUEST = [SignUp::MARKER => (string) $unplaced];
        self::assertStringNotContainsString('redirect_to', wp_login_url());

        $_REQUEST = [SignUp::MARKER => (string) $off];
        self::assertSame(wp_login_url(), site_url('wp-login.php', 'login'));
    }

    public function testTheMarkerKeepsItselfAsAHiddenField(): void
    {
        $page = new SignUpPage();
        $optional = $this->openForm('optional');
        $mandatory = $this->openForm('mandatory');
        $this->placed($optional);
        $this->placed($mandatory);

        foreach ([$optional, $mandatory] as $form) {
            $_REQUEST = [SignUp::MARKER => (string) $form];
            $html = $this->captured($page->markerField(...));
            self::assertSame('<input type="hidden" name="' . SignUp::MARKER . '" value="' . $form . '">', $html);
            self::assertStringNotContainsString('kalaka_draft_reminders', $html, 'The reminder plugin\'s.');
        }

        $_REQUEST = [];
        self::assertSame('', $this->captured($page->markerField(...)));
    }

    /** Owner ruling 2026-11-18: no skip block any more; the registration page alone gets Kaláka's CSS and script. */
    public function testOnlyTheRegistrationPageGetsItsStylesAndScript(): void
    {
        foreach (['login' => false, 'register' => true, 'rp' => false] as $action => $register) {
            wp_deregister_style('kalaka-sign-up');
            wp_deregister_script('kalaka-sign-up');
            $_REQUEST = ['action' => $action];
            (new SignUpPage())->styles();
            self::assertSame($register, wp_style_is('kalaka-sign-up', 'registered'), $action);
            if (!$register) {
                continue;
            }
            $css = implode('', (array) wp_styles()->get_data('kalaka-sign-up', 'after'));
            $js = implode('', (array) wp_scripts()->get_data('kalaka-sign-up', 'after'));
            self::assertStringContainsString('#user_login', $css);
            // Owner ruling 2026-12-14 (R623): WordPress's "confirmation will be emailed" line shows again.
            self::assertStringNotContainsString('#reg_passmail', $css);
            self::assertSame(SignUpPage::FOCUS_SCRIPT, $js);
        }
        // No `login_footer` callback of Kaláka's but the popup guard ([UNAPPROVED N2202]): the skip block is gone.
        global $wp_filter;
        foreach ($wp_filter['login_footer']->callbacks ?? [] as $callbacks) {
            foreach ($callbacks as $callback) {
                $function = $callback['function'];
                $owner = is_array($function) ? $function[0] : null;
                $method = is_array($function) ? (string) ($function[1] ?? '') : '';
                self::assertFalse(
                    is_object($owner) && str_starts_with($owner::class, 'Kalaka\\') && $method !== 'popupRedirectGuard'
                );
            }
        }
    }

    /** The return page: on `wp-login.php?action=kalaka_account`, through WordPress's own hook. */
    public function testTheReturnPageIsWordPresssLoginActionAndTellsOnlyItsOwnOrigin(): void
    {
        $form = $this->openForm('optional');
        $page = $this->placed($form);
        $url = SignUp::returnUrl($form, $page);
        parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $query);

        self::assertStringStartsWith(site_url('wp-login.php', 'login'), $url);
        self::assertSame(
            ['action' => SignUp::RETURN_ACTION, SignUp::MARKER => (string) $form, 'redirect_to' => $page],
            $query
        );
        self::assertSame($page, SignUp::requested($url));
        self::assertSame($page, SignUp::requested($page));
        self::assertNotFalse(has_action('login_form_' . SignUp::RETURN_ACTION));
        // The message goes to this site's origin only and carries nothing; the window then closes or goes on.
        $parts = [
            'postMessage(m,location.origin)',
            'new BroadcastChannel("kalaka-account-"+f)',
            'localStorage.setItem("kalaka-account-"+f',
            'o.location.origin===location.origin',
            'window.close()',
            'location.replace(p)',
        ];
        foreach ($parts as $part) {
            self::assertStringContainsString($part, SignUpPage::RETURN_SCRIPT);
        }
    }

    /** The popup marker `popup=1`: the URL builders, every path to the return page, and exactly the string `1`. */
    public function testThePopupMarkerIsCarriedThroughEveryPathToTheReturnPage(): void
    {
        $form = $this->openForm('mandatory');
        $back = $this->placed($form);
        $user = get_userdata($this->verifiedUser());
        $page = new SignUpPage();
        $inner = SignUp::returnUrl($form, $back, true);

        // The builders: without it, as before; with it, on the return page and on the login or registration page.
        self::assertStringNotContainsString('popup', SignUp::returnUrl($form, $back));
        self::assertStringNotContainsString('popup', SignUp::url($form, $back));
        self::assertStringNotContainsString('popup', SignUp::registerUrl($form, $back));
        parse_str((string) wp_parse_url($inner, PHP_URL_QUERY), $query);
        self::assertSame('1', $query['popup']);
        self::assertSame($back, SignUp::requested($inner));
        foreach ([SignUp::url($form, $back, true), SignUp::registerUrl($form, $back, true)] as $url) {
            parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $query);
            self::assertSame('1', $query['popup']);
            self::assertSame((string) $form, $query[SignUp::MARKER]);
            self::assertSame($inner, $query['redirect_to'] ?? null);
        }

        // The filters and the hidden field, with the marker.
        $_REQUEST = [SignUp::MARKER => (string) $form, 'popup' => '1'];
        self::assertSame($inner, apply_filters('login_redirect', admin_url(), '', $user));
        self::assertSame($inner, apply_filters('registration_redirect', admin_url(), new \WP_Error()));
        $login = wp_login_url();
        self::assertStringContainsString('redirect_to=' . rawurlencode($inner), $login);
        self::assertStringContainsString('popup=1', $login);
        self::assertStringContainsString('redirect_to=' . rawurlencode($inner), wp_registration_url());
        self::assertStringContainsString('popup=1', wp_registration_url());
        self::assertSame(
            '<input type="hidden" name="' . SignUp::MARKER . '" value="' . $form . '">'
                . '<input type="hidden" name="popup" value="1">',
            $this->captured($page->markerField(...))
        );
        self::assertStringContainsString('popup=1', $page->message(''));
        $_REQUEST['action'] = 'register';
        self::assertStringContainsString('popup=1', $page->message(''));

        // The "Log in" link after a password reset: to the return page, with the marker.
        foreach (['rp', 'resetpass'] as $action) {
            $_REQUEST = ['action' => $action, SignUp::MARKER => (string) $form, 'popup' => '1'];
            $url = wp_login_url();
            self::assertStringContainsString('redirect_to=' . rawurlencode($inner), $url, $action);
            self::assertStringContainsString('popup=1', $url, $action);
        }

        // Anything but the string 1 counts as absent.
        foreach (['0', 'yes', 'true', '', ' 1', '11', ['1']] as $value) {
            $_REQUEST = [SignUp::MARKER => (string) $form, 'popup' => $value];
            self::assertSame(
                SignUp::returnUrl($form, $back),
                apply_filters('login_redirect', admin_url(), '', $user)
            );
            self::assertStringNotContainsString('popup', wp_login_url());
            self::assertStringNotContainsString('popup', $this->captured($page->markerField(...)));
        }
    }

    /** The return page with `popup=1` never redirects; without it, it is as before. */
    public function testThePopupReturnPageNeverRedirectsAndTheOtherOneIsUnchanged(): void
    {
        $form = $this->openForm('optional');
        $this->placed($form);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_REQUEST = [SignUp::MARKER => (string) $form];
        $plain = $this->returnPageOutput();
        self::assertStringContainsString('location.replace(p)', $plain);
        self::assertStringNotContainsString('data-kalaka-return', $plain);
        self::assertFalse(has_filter('login_site_html_link'));
        self::assertFalse(has_filter('the_privacy_policy_link'));
        self::assertFalse(has_filter('login_display_language_dropdown'));

        $_REQUEST = [SignUp::MARKER => (string) $form, 'popup' => '1'];
        $popup = $this->returnPageOutput();
        self::assertStringNotContainsString('location.replace', $popup);
        self::assertStringNotContainsString('http-equiv="refresh"', $popup);
        self::assertStringContainsString('data-kalaka-return-line hidden', $popup);
        self::assertStringContainsString('data-kalaka-return-close hidden', $popup);
        self::assertStringContainsString(SignUpPage::RETURN_CLOSE_LINE, $popup);
        self::assertStringContainsString(SignUpPage::RETURN_CLOSE_BUTTON, $popup);
        self::assertStringContainsString('<noscript>', $popup);
        // `hidden` must beat the login CSS's `display` on `.button` and `.message`, and no script, no button.
        self::assertStringContainsString('<style>' . SignUpPage::POPUP_HIDDEN_STYLE . '</style>', $popup);
        self::assertSame(1, preg_match('#<noscript>(.*?)</noscript>#s', $popup, $noscript));
        self::assertStringNotContainsString('<button', $noscript[1]);
        self::assertStringContainsString(SignUpPage::RETURN_CLOSE_LINE, $noscript[1]);
        self::assertStringContainsString('window.close()', $popup);
        self::assertStringContainsString('postMessage(m,location.origin)', $popup);
        self::assertStringContainsString('new BroadcastChannel("kalaka-account-"+f)', $popup);
        // The window cannot navigate away: core's footer links and language form are suppressed, and only here.
        self::assertStringNotContainsString('Go to site', $popup);
        self::assertStringNotContainsString('privacy', $popup);
        self::assertStringNotContainsString('language-switcher', $popup);
        self::assertFalse(has_filter('login_site_html_link'));
        self::assertFalse(has_filter('login_display_language_dropdown'));
        self::assertStringContainsString('Go to site', (string) apply_filters('login_site_html_link', 'Go to site'));

        $_REQUEST = [SignUp::MARKER => (string) $form, 'popup' => 'yes'];
        self::assertStringContainsString('location.replace(p)', $this->returnPageOutput());
    }

    /** What the return page prints (WordPress's login frame is `wp-login.php`'s, stubbed in `LoginFrame.php`). */
    private function returnPageOutput(): string
    {
        require_once __DIR__ . '/LoginFrame.php';

        return $this->captured((new SignUpPage())->renderReturnPage(...));
    }

    public function testTheLoginAndRegistrationPagesNameTheEventAndLinkToEachOther(): void
    {
        $page = new SignUpPage();
        $form = $this->openForm('mandatory');
        $back = $this->placed($form);

        $_REQUEST = ['action' => 'login', SignUp::MARKER => (string) $form];
        $login = $page->message('');
        self::assertStringContainsString(
            'Jelentkezz be, hogy jelentkezhess erre az eseményre: Nyári tábor. Ha még nincs fiókod, <a href="'
            . esc_url(SignUp::registerUrl($form, $back)) . '">készíts egyet</a>.',
            $login
        );
        self::assertStringContainsString(SignUp::MARKER . '=' . $form, SignUp::registerUrl($form, $back));

        $_REQUEST = ['action' => 'register', SignUp::MARKER => (string) $form];
        $register = $page->message('');
        self::assertStringContainsString(
            'Fiókot készítesz, hogy jelentkezhess erre az eseményre: Nyári tábor. Ha már van fiókod, <a href="'
            . esc_url(SignUp::url($form, $back)) . '">jelentkezz be</a>.',
            $register
        );
        self::assertStringContainsString(SignUp::MARKER . '=' . $form, SignUp::url($form, $back));

        // The event's name is escaped.
        global $wpdb;
        $event = $this->forms->form($form)?->eventId;
        $wpdb->update($wpdb->prefix . 'kalaka_events', ['name' => 'Tábor <b>&</b>'], ['id' => $event]);
        \Kalaka\Foundation\ObjectCache::clear();
        self::assertStringContainsString('eseményre: Tábor &lt;b&gt;&amp;&lt;/b&gt;. Ha már', $page->message(''));

        // Other screens, and no marker: WordPress's own message.
        $_REQUEST = ['action' => 'lostpassword', SignUp::MARKER => (string) $form];
        self::assertSame('x', $page->message('x'));
        $_REQUEST = ['action' => 'login'];
        self::assertSame('x', $page->message('x'));
    }

    public function testALoginWithAValidMarkerReturnsToTheFormThroughTheReturnPage(): void
    {
        $form = $this->openForm('mandatory');
        $back = $this->placed($form);
        $off = $this->openForm('off');
        $this->placed($off);
        $additional = $this->openForm('mandatory', 'additional');
        $this->placed($additional);
        // A form of an event that is not published (a draft).
        $draftEvent = $this->create('Téli tábor');
        global $wpdb;
        $wpdb->update($wpdb->prefix . 'kalaka_events', ['account_mode' => 'mandatory'], ['id' => $draftEvent]);
        \Kalaka\Foundation\ObjectCache::clear();
        $draft = $this->insertForm(
            $this->slotFields(),
            ['kalaka_event_id' => $draftEvent, 'kalaka_placement' => 'registration']
        );
        $this->placed($draft);
        $user = get_userdata($this->verifiedUser());
        $admin = admin_url();

        // OP5 (owner ruling 2026-11-18): with the marker, back to the form through the return page, whatever the
        // request asked for.
        $back = SignUp::returnUrl($form, $back);
        $_REQUEST = [SignUp::MARKER => (string) $form];
        self::assertSame($back, apply_filters('login_redirect', $admin, '', $user));
        $_REQUEST = [SignUp::MARKER => (string) $form, 'redirect_to' => 'https://evil.example.com/'];
        $evil = 'https://evil.example.com/';
        self::assertSame($back, apply_filters('login_redirect', $evil, $evil, $user));
        // The registration's own redirect too.
        self::assertSame($back, apply_filters('registration_redirect', $admin, new \WP_Error()));

        // Without a valid marker, or a failed login, the login lands as WordPress sends it.
        $requests = [
            [],
            [SignUp::MARKER => 'abc'],
            [SignUp::MARKER => '999999'],
            [SignUp::MARKER => (string) $off],
            [SignUp::MARKER => (string) $additional],
            [SignUp::MARKER => (string) $draft],
        ];
        foreach ($requests as $request) {
            $_REQUEST = $request;
            self::assertSame($admin, apply_filters('login_redirect', $admin, '', $user));
        }
        $_REQUEST = [SignUp::MARKER => (string) $form];
        self::assertSame($admin, apply_filters('login_redirect', $admin, '', new \WP_Error()));
    }

    public function testALoginWithAValidMarkerWinsOverTheRegistrationLanding(): void
    {
        $form = $this->openForm('mandatory');
        $back = $this->placed($form);
        $user = $this->verifiedUser();
        $event = (int) get_post_meta($form, 'kalaka_event_id', true);
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_registrations', [
            'event_id' => $event,
            'code' => '12A3',
            'version' => 1,
            'status' => 'registered',
            'secret' => str_repeat('a', 22),
            'created_at' => '2026-11-30 08:00:00.000000',
            'registered_at' => '2026-11-30 08:00:00.000000',
            'owner_user_id' => $user,
        ]);
        self::factory()->post->create([
            'post_type' => 'page',
            'post_status' => 'publish',
            'post_content' => '<!-- wp:kalaka/status /-->',
        ]);

        $_REQUEST = [SignUp::MARKER => (string) $form];
        $landing = apply_filters('login_redirect', admin_url(), '', get_userdata($user));

        self::assertSame(SignUp::returnUrl($form, $back), $landing);
        self::assertStringNotContainsString('kalaka_link', $landing);
    }

    /** Owner ruling 2026-12-14 (R627): after a password is set, the login lands as any other login does. */
    public function testAfterTheResetTheLoginLinkStaysWordPressesOwnWithoutTheEventLine(): void
    {
        $form = $this->openForm('mandatory');
        $this->placed($form);
        $page = new SignUpPage();

        foreach (['rp', 'resetpass'] as $action) {
            $_REQUEST = ['action' => $action, SignUp::MARKER => (string) $form];
            $url = wp_login_url();
            self::assertStringNotContainsString('redirect_to', $url, $action);
            self::assertStringNotContainsString(SignUp::MARKER, $url, $action);
            self::assertStringContainsString(
                'name="' . SignUp::MARKER . '" value="' . $form . '"',
                $this->captured($page->markerField(...))
            );
            self::assertSame('', $page->message(''));
        }
    }

    public function testThePasswordResetClearsTheMarkWordPressAndWooCommerceAlike(): void
    {
        $first = $this->unverifiedUser('teszt.anna@example.org');
        $second = $this->unverifiedUser('teszt.bela@example.org');

        reset_password(get_userdata($first), 'Teszt-jelszo-2026!');
        // WooCommerce's My Account reset fires the same two actions.
        do_action('password_reset', get_userdata($second), 'Teszt-jelszo-2026!');

        self::assertFalse(SignUpPage::isUnverified($first));
        self::assertFalse(SignUpPage::isUnverified($second));
    }

    public function testTheFirstPasswordOfASignUpSendsTheAdminNoMailALaterResetDoes(): void
    {
        update_option('admin_email', 'teszt.admin@example.org');
        $user = get_userdata($this->unverifiedUser('teszt.anna@example.org'));
        $admin = static fn (array $mail): bool => $mail['to'] === 'teszt.admin@example.org';

        reset_password($user, 'Teszt-jelszo-2026!');

        self::assertSame([], array_values(array_filter($this->mails, $admin)));
        self::assertFalse(SignUpPage::isUnverified($user->ID));
        // Core's notification is back on its hook for the next reset.
        self::assertNotFalse(has_action('after_password_reset', 'wp_password_change_notification'));

        reset_password(get_userdata($user->ID), 'Masik-jelszo-2026!');

        self::assertCount(1, array_values(array_filter($this->mails, $admin)));
    }

    public function testWooCommercesResetSendsTheAdminNoMailOnTheFirstPasswordALaterOneDoes(): void
    {
        update_option('admin_email', 'teszt.admin@example.org');
        $user = get_userdata($this->unverifiedUser('teszt.anna@example.org'));
        $admin = static fn (array $mail): bool => $mail['to'] === 'teszt.admin@example.org';

        self::wooCommerceReset($user, 'Teszt-jelszo-2026!');

        self::assertSame([], array_values(array_filter($this->mails, $admin)));
        self::assertFalse(SignUpPage::isUnverified($user->ID));
        self::assertNotFalse(has_action('after_password_reset', 'wp_password_change_notification'));

        self::wooCommerceReset(get_userdata($user->ID), 'Masik-jelszo-2026!');

        self::assertCount(1, array_values(array_filter($this->mails, $admin)));
    }

    /**
     * WooCommerce's `WC_Shortcode_My_Account::reset_password()` (11.3), step by step: WooCommerce is not
     * loaded in these tests.
     */
    private static function wooCommerceReset(\WP_User $user, string $password): void
    {
        do_action('password_reset', $user, $password);
        wp_set_password($password, $user->ID);
        $priority = has_action('after_password_reset', 'wp_password_change_notification');
        if ($priority !== false) {
            remove_action('after_password_reset', 'wp_password_change_notification', $priority);
        }
        try {
            do_action('after_password_reset', $user, $password);
        } finally {
            if ($priority !== false) {
                add_action('after_password_reset', 'wp_password_change_notification', $priority);
            }
        }
        if (!apply_filters('woocommerce_disable_password_change_notification', false)) {
            wp_password_change_notification($user);
        }
    }

    public function testTheRegistrationPageTiesWordPresssErrorToTheEmailField(): void
    {
        $_REQUEST = ['action' => 'register'];

        (new SignUpPage())->styles();

        $after = implode('', (array) wp_scripts()->get_data('kalaka-sign-up', 'after'));
        self::assertStringContainsString(SignUpPage::FOCUS_SCRIPT, $after);
        foreach (['login_error', 'aria-invalid', 'aria-describedby', 'focus()'] as $part) {
            self::assertStringContainsString($part, SignUpPage::FOCUS_SCRIPT);
        }
    }

    public function testTheResetLinkLastsSevenDaysOnlyForAnUnverifiedAccount(): void
    {
        $unverified = get_userdata($this->unverifiedUser('teszt.anna@example.org'));
        $verified = get_userdata($this->verifiedUser('teszt.csilla@example.org'));

        $_GET = ['login' => $unverified->user_login];
        self::assertSame(SignUpPage::EXPIRATION, apply_filters('password_reset_expiration', DAY_IN_SECONDS));
        $_GET = ['login' => $verified->user_login];
        self::assertSame(DAY_IN_SECONDS, apply_filters('password_reset_expiration', DAY_IN_SECONDS));
        $_GET = [];
        self::assertSame(DAY_IN_SECONDS, apply_filters('password_reset_expiration', DAY_IN_SECONDS));

        // A key made 3 days ago still opens WordPress's "set new password" screen for the unverified account.
        $key = get_password_reset_key($unverified);
        self::assertIsString($key);
        global $wpdb;
        $stored = (string) $wpdb->get_var($wpdb->prepare(
            "SELECT user_activation_key FROM {$wpdb->users} WHERE ID = %d",
            $unverified->ID
        ));
        [, $hash] = explode(':', $stored, 2);
        $threeDaysAgo = (time() - 3 * DAY_IN_SECONDS) . ':' . $hash;
        $wpdb->update($wpdb->users, ['user_activation_key' => $threeDaysAgo], ['ID' => $unverified->ID]);
        clean_user_cache($unverified->ID);
        $_GET = ['login' => $unverified->user_login];
        self::assertInstanceOf(\WP_User::class, check_password_reset_key($key, $unverified->user_login));
    }

    public function testAuthorArchivesOfUsersWithoutPostsAre404s(): void
    {
        $user = $this->unverifiedUser();
        $writer = self::factory()->user->create(['role' => 'author']);
        self::factory()->post->create(['post_author' => $writer, 'post_status' => 'publish']);

        $this->go_to('/?author=' . $user);
        self::assertTrue(is_404());

        $this->go_to('/?author=' . $writer);
        self::assertFalse(is_404());
    }

    public function testTheSettingsWarningNamesWrongSettingsOnlyWhileAnEventHasAccounts(): void
    {
        update_option('users_can_register', '1');
        update_option('default_role', 'subscriber');
        $this->openForm('mandatory');
        self::assertNull((new SettingsWarning())->check());

        update_option('users_can_register', '0');
        update_option('default_role', 'author');
        $shown = (new SettingsWarning())->check();
        self::assertNotNull($shown);
        self::assertSame("users_can_register is off\ndefault_role is not subscriber", $shown->details);

        global $wpdb;
        $wpdb->query("UPDATE {$wpdb->prefix}kalaka_events SET account_mode = 'off'");
        \Kalaka\Foundation\ObjectCache::clear();
        self::assertNull((new SettingsWarning())->check());
    }

    /** [UNAPPROVED N2200] The login-flow cookie's token: verified, expiring, tamper-evident. */
    public function testTheLoginFlowTokenVerifiesExpiresAndRefusesTampering(): void
    {
        $now = time();
        $token = SignUp::flowToken(7, true, $now);

        self::assertSame(['form' => 7, 'popup' => true], SignUp::flowForm($token, $now));
        self::assertSame(['form' => 7, 'popup' => true], SignUp::flowForm($token, $now + SignUp::FLOW_LIFETIME - 1));
        self::assertNull(SignUp::flowForm($token, $now + SignUp::FLOW_LIFETIME));
        self::assertNull(SignUp::flowForm($token, $now - 1));
        $last = $token[strlen($token) - 1];
        self::assertNull(SignUp::flowForm(substr($token, 0, -1) . ($last === 'A' ? 'B' : 'A'), $now));
        self::assertNull(SignUp::flowForm('v1.7.1.' . $now . '.x', $now));
        self::assertNull(SignUp::flowForm(null, $now));
        self::assertSame(['form' => 7, 'popup' => false], SignUp::flowForm(SignUp::flowToken(7, false, $now), $now));
    }

    /**
     * [UNAPPROVED N2200] The flow cookie's set/clear decisions on `wp-login.php` renders: a marked render
     * sets it, a plain one clears it, a social callback, a POST and the check-your-email screen keep it,
     * and the return page consumes it.
     */
    public function testTheLoginFlowCookieIsSetClearedAndKeptWhereTheFlowNeedsIt(): void
    {
        $form = $this->openForm('mandatory');
        $this->placed($form);
        $page = new SignUpPage();
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $_REQUEST = [SignUp::MARKER => (string) $form, 'popup' => '1'];
        self::assertSame('set', $page->flowDecision());

        $_REQUEST = [];
        self::assertSame('clear', $page->flowDecision());

        $_REQUEST = [SignUp::MARKER => (string) $form, 'action' => SignUp::RETURN_ACTION];
        self::assertSame('clear', $page->flowDecision());

        $_REQUEST = ['loginSocial' => 'google'];
        self::assertSame('keep', $page->flowDecision());

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_REQUEST = [SignUp::MARKER => (string) $form];
        self::assertSame('keep', $page->flowDecision());

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_REQUEST = ['action' => 'rp'];
        $_COOKIE = [SignUp::FLOW_COOKIE => SignUp::flowToken($form, true, time())];
        self::assertSame('keep', $page->flowDecision());
        $_COOKIE = [];
        self::assertSame('clear', $page->flowDecision());

        $_GET = ['checkemail' => 'confirm'];
        $_COOKIE = [SignUp::FLOW_COOKIE => SignUp::flowToken($form, true, time())];
        self::assertSame('keep', $page->flowDecision());
    }

    /**
     * [UNAPPROVED N2200] A provider callback's requested return address is honoured only behind a live
     * flow cookie naming the same form: valid (popup and same-tab) returns to the form; none, expired,
     * foreign or tampered leaves the landing `LoginLanding` and WordPress had.
     */
    public function testASocialCallbackReturnIsHonouredOnlyBehindALiveFlowForTheSameForm(): void
    {
        $form = $this->openForm('mandatory');
        $back = $this->placed($form);
        $other = $this->openForm('mandatory');
        $this->placed($other);
        $user = get_userdata($this->verifiedUser());
        $popupReturn = SignUp::returnUrl($form, $back, true);
        $plainReturn = SignUp::returnUrl($form, $back);
        $_REQUEST = ['loginSocial' => 'google'];

        $_COOKIE = [SignUp::FLOW_COOKIE => SignUp::flowToken($form, true, time())];
        self::assertSame($popupReturn, apply_filters('login_redirect', '', $popupReturn, $user));

        $_COOKIE = [SignUp::FLOW_COOKIE => SignUp::flowToken($form, false, time())];
        self::assertSame($plainReturn, apply_filters('login_redirect', '', $plainReturn, $user));
        // The cookie's window kind wins over a return address that lost its popup flag.
        $_COOKIE = [SignUp::FLOW_COOKIE => SignUp::flowToken($form, true, time())];
        self::assertSame($popupReturn, apply_filters('login_redirect', '', $plainReturn, $user));

        $_COOKIE = [];
        self::assertSame('', apply_filters('login_redirect', '', $popupReturn, $user));

        $_COOKIE = [SignUp::FLOW_COOKIE => SignUp::flowToken($form, true, time() - SignUp::FLOW_LIFETIME)];
        self::assertSame('', apply_filters('login_redirect', '', $popupReturn, $user));

        $_COOKIE = [SignUp::FLOW_COOKIE => SignUp::flowToken($other, true, time())];
        self::assertSame('', apply_filters('login_redirect', '', $popupReturn, $user));

        $tampered = SignUp::flowToken($form, true, time());
        $_COOKIE = [SignUp::FLOW_COOKIE => substr($tampered, 0, -1) . 'x'];
        self::assertSame('', apply_filters('login_redirect', '', $popupReturn, $user));

        // A rebuilt popup return is a provider callback's alone: a plain tab's login (no `loginSocial`)
        // carrying a stale popup return address beside another tab's live popup flow is not rebuilt
        // into the popup's dead-end return page; a same-tab (non-popup) flow return still is honoured.
        $_REQUEST = [];
        $_COOKIE = [SignUp::FLOW_COOKIE => SignUp::flowToken($form, true, time())];
        self::assertSame('', apply_filters('login_redirect', '', $popupReturn, $user));
        self::assertFalse(SignUp::returnClaimed());

        $_COOKIE = [SignUp::FLOW_COOKIE => SignUp::flowToken($form, false, time())];
        self::assertSame($plainReturn, apply_filters('login_redirect', '', $plainReturn, $user));
        self::assertTrue(SignUp::returnClaimed());
    }

    /**
     * [UNAPPROVED N2200] `LoginLanding` keeps a form's return page only when `SignUpPage` claimed it for
     * this login — by the marker, or by the login-flow cookie on a provider callback — never for a
     * return-address shape alone: an unclaimed popup return address, marker and cookie gone, lands the
     * participant on their registration as any plain login does.
     */
    public function testOnlyAClaimedFormReturnIsKeptByTheParticipantLanding(): void
    {
        $form = $this->openForm('mandatory');
        $back = $this->placed($form);
        $user = $this->verifiedUser();
        $event = (int) get_post_meta($form, 'kalaka_event_id', true);
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_registrations', [
            'event_id' => $event,
            'code' => '12A3',
            'version' => 1,
            'status' => 'registered',
            'secret' => str_repeat('a', 22),
            'created_at' => '2026-11-30 08:00:00.000000',
            'registered_at' => '2026-11-30 08:00:00.000000',
            'owner_user_id' => $user,
        ]);
        $statusPage = self::factory()->post->create([
            'post_type' => 'page',
            'post_status' => 'publish',
            'post_content' => '<!-- wp:kalaka/status /-->',
        ]);
        $expected = (new SecretLinks())->url(
            new RegistrationKey($event, '12A3'),
            (string) get_permalink($statusPage)
        );
        $page = new SignUpPage();
        $account = get_userdata($user);
        $landing = new LoginLanding();

        // The marker path claims it; with the marker gone the claim alone keeps the return page.
        $_REQUEST = [SignUp::MARKER => (string) $form, 'popup' => '1'];
        $_COOKIE = [];
        $claimed = $page->loginRedirect(admin_url(), '', $account);
        self::assertSame(SignUp::returnUrl($form, $back, true), $claimed);
        self::assertTrue(SignUp::returnClaimed());
        $_REQUEST = [];
        self::assertSame($claimed, $landing->loginRedirect($claimed, $claimed, $account));

        // The flow-cookie path claims it on a provider callback; with the request gone the claim alone
        // keeps the return page.
        $_REQUEST = ['loginSocial' => 'google'];
        $_COOKIE = [SignUp::FLOW_COOKIE => SignUp::flowToken($form, true, time())];
        $claimed = $page->loginRedirect('', $claimed, $account);
        self::assertTrue(SignUp::returnClaimed());
        $_REQUEST = [];
        $_COOKIE = [];
        self::assertSame($claimed, $landing->loginRedirect($claimed, $claimed, $account));

        // Nobody claimed it: the same address, no marker and no cookie, is no form return at all here.
        $unclaimed = $page->loginRedirect($claimed, $claimed, $account);
        self::assertSame($claimed, $unclaimed);
        self::assertFalse(SignUp::returnClaimed());
        self::assertSame($expected, $landing->loginRedirect($unclaimed, $unclaimed, $account));
    }

    /**
     * The lost-password screens keep the form's flow: the link to them carries the marker and the popup
     * flag toward the check-your-email screen, the form keeps both as hidden fields, and the screens'
     * own "Log in" link returns through the return page — by the request's marker, and (the reset
     * screens a mailed link opens) by a live login flow. Without a marker or a flow, nothing changes.
     */
    public function testTheLostPasswordScreensKeepTheFormsWindowFlow(): void
    {
        $form = $this->openForm('mandatory');
        $back = $this->placed($form);
        $page = new SignUpPage();
        $inner = SignUp::returnUrl($form, $back, true);

        $_REQUEST = [SignUp::MARKER => (string) $form, 'popup' => '1'];
        $lost = wp_lostpassword_url();
        self::assertStringContainsString(SignUp::MARKER . '=' . $form, $lost);
        self::assertStringContainsString('popup=1', $lost);
        self::assertStringContainsString('checkemail=confirm', urldecode($lost));
        self::assertStringContainsString(SignUp::MARKER . '=' . $form, urldecode($lost));

        // The lost-password form keeps the marker and the popup flag across its POST.
        $_REQUEST = ['action' => 'lostpassword', SignUp::MARKER => (string) $form, 'popup' => '1'];
        self::assertSame(
            '<input type="hidden" name="' . SignUp::MARKER . '" value="' . $form . '">'
                . '<input type="hidden" name="popup" value="1">',
            $this->captured($page->markerField(...))
        );
        // Its "Log in" link returns to the form through the return page.
        $login = wp_login_url();
        self::assertStringContainsString('redirect_to=' . rawurlencode($inner), $login);
        self::assertStringContainsString('popup=1', $login);
        self::assertStringContainsString(SignUp::MARKER . '=' . $form, $login);

        // The check-your-email screen's login link, behind a live flow carrying no marker.
        $_REQUEST = [];
        $_GET = ['checkemail' => 'confirm'];
        $_COOKIE = [SignUp::FLOW_COOKIE => SignUp::flowToken($form, true, time())];
        $login = wp_login_url();
        self::assertStringContainsString('redirect_to=' . rawurlencode($inner), $login);
        self::assertStringContainsString('popup=1', $login);

        // The reset screen a mailed link opens: hidden fields and its "Log in" link from the live flow.
        $_GET = [];
        $_REQUEST = ['action' => 'rp'];
        self::assertStringContainsString(
            'name="' . SignUp::MARKER . '" value="' . $form . '"',
            $this->captured($page->markerField(...))
        );
        $login = wp_login_url();
        self::assertStringContainsString('redirect_to=' . rawurlencode($inner), $login);
        self::assertStringContainsString('popup=1', $login);
        // The popup reset flow returns to the form like any popup login: the marker rides along, so its
        // login comes back through the marker path (and the flow cookie survives that screen's render).
        self::assertStringContainsString(SignUp::MARKER . '=' . $form, $login);
        $_COOKIE = [];
        self::assertStringNotContainsString('redirect_to', wp_login_url());

        // The popup guard stands only in the form's popup window, with a valid marker.
        $_REQUEST = [SignUp::MARKER => (string) $form, 'popup' => '1'];
        self::assertStringContainsString(
            'window.nslRedirect=function(u)',
            $this->captured($page->popupRedirectGuard(...))
        );
        self::assertStringContainsString(
            'window.NSLPopup=function(){return null;};',
            $this->captured($page->popupRedirectGuard(...))
        );
        $_REQUEST = [SignUp::MARKER => (string) $form];
        self::assertSame('', $this->captured($page->popupRedirectGuard(...)));
        $_REQUEST = [];
        self::assertSame('', $this->captured($page->popupRedirectGuard(...)));
    }
}
