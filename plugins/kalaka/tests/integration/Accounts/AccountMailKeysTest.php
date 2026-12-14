<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Accounts;

use Kalaka\Admin\Api\AdminAccess;
use Kalaka\Forms\BrokenForms;
use Kalaka\Forms\Engine\FormPage;
use Kalaka\Forms\EventFormHost;
use Kalaka\Foundation\Api\Error\SystemFailure;
use Kalaka\Foundation\ObjectCache;
use Kalaka\Mail\Body\MailRenderer;
use Kalaka\Mail\Body\MailValues;
use Kalaka\Mail\BodyUnusable;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Tests\Integration\Mail\MailAdminTestCase;

/**
 * Owner ruling 2026-12-14 (R620, R626): Kaláka's set-password link left the mail, with the keys
 * `account.password_link` and `account.unverified`. A template stored before that change still holds
 * them: it loads everywhere, saving it with the block removed works, and only rendering it fails,
 * as for any unknown key. Kaláka creates no password reset key any more.
 */
final class AccountMailKeysTest extends MailAdminTestCase
{
    private function event(string $mode): int
    {
        $event = $this->published();
        $this->setMode($event, $mode);

        return $event;
    }

    /** Changes an event's account mode as a write around the use cases does (there is no act yet). */
    private function setMode(int $event, string $mode): void
    {
        global $wpdb;
        $wpdb->update($wpdb->prefix . 'kalaka_events', ['account_mode' => $mode], ['id' => $event]);
        ObjectCache::clear();
    }

    /** The stale body a live site holds: the link inside a branch on `account.unverified` equal to yes. */
    private function staleBody(int $event): int
    {
        $stale = $this->paragraph('Köszönjük!') . "\n" . $this->branch(
            'if',
            $this->paragraph('Jelszó: <span data-kalaka-value="account.password_link">link</span>'),
            ['match' => 'all', 'items' => [['key' => 'account.unverified', 'operator' => 'equals', 'value' => 'yes']]]
        );

        return $this->brokenDocument($event, $stale);
    }

    private function render(int $event, RegistrationKey $key): string
    {
        return (new MailRenderer())->render($event, 'registered', $key, self::now())->html;
    }

    public function testAStaleTemplateWithTheRemovedAccountKeysBreaksNothingButItsOwnRendering(): void
    {
        $event = $this->event('mandatory');
        $key = $this->registration($event);
        $body = $this->staleBody($event);
        $this->switchOn($event, 'registered', $body);

        // The event's Levelek page loads.
        $this->as($this->admin->userId);
        $response = $this->rest('GET', '/events/' . $event . '/mail');
        self::assertSame(200, $response->get_status());
        self::assertContains($body, array_column($response->get_data()['bodies'], 'id'));

        // The editor loads the template (its REST read).
        $full = self::factory()->user->create();
        get_userdata($full)?->add_cap(AdminAccess::FULL_ACCESS);
        wp_set_current_user($full);
        $request = new \WP_REST_Request('GET', '/wp/v2/kalaka_mail/' . $body);
        $read = rest_do_request($request);
        self::assertInstanceOf(\WP_REST_Response::class, $read);
        self::assertSame(200, $read->get_status());
        self::assertStringContainsString('account.password_link', (string) get_post($body)?->post_content);

        // Only rendering it fails, as for any unknown key.
        try {
            $this->render($event, $key);
            self::fail('Rendering a stale template must fail.');
        } catch (BodyUnusable $unusable) {
            self::assertStringContainsString('account.', $unusable->problem);
        }

        // Saving the template with the block removed works, and rendering it works again.
        wp_set_current_user($this->admin->userId);
        wp_update_post(['ID' => $body, 'post_content' => $this->paragraph('Köszönjük!')]);
        self::assertStringContainsString('Köszönjük!', (string) get_post($body)?->post_content);
        self::assertStringContainsString('Köszönjük!', $this->render($event, $key));
    }

    public function testRenderingAMailCreatesNoPasswordResetKey(): void
    {
        $event = $this->event('mandatory');
        $key = $this->registration($event);
        $user = self::factory()->user->create(['user_email' => 'teszt@example.test', 'role' => 'subscriber']);
        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'kalaka_registrations',
            ['owner_user_id' => $user],
            ['event_id' => $event, 'code' => $key->code]
        );
        ObjectCache::clear();
        $this->switchOn($event, 'registered', $this->document($event, $this->paragraph('Köszönjük!')));

        $this->render($event, $key);

        self::assertSame('', get_userdata($user)?->user_activation_key);
    }

    /**
     * C1-1 (#191 review 3): an event switched to accounts closes the live form that lacks the account block,
     * and the form is named in the site warning. A registration submitted on that current version still reads
     * its recipient and its context, and its mail still renders: a stored submission is never read as a form
     * being served.
     */
    public function testAModeChangeClosesTheFormWithoutCostingARegistrationItsMail(): void
    {
        $event = $this->event('off');
        $form = $this->slotForm($event, false);
        $key = $this->registration(
            $event,
            '12A3',
            ['name' => 'Teszt Elek', 'email' => 'teszt@example.test'],
            'registered',
            $form
        );
        $this->switchOn($event, 'registered', $this->document($event, $this->paragraph('Köszönjük!')));

        $this->setMode($event, 'mandatory');

        // The form being served is closed and named, like any broken form.
        self::assertSame(
            ['#' . $form . ' Jelentkezés: account_block_missing kalaka/account'],
            BrokenForms::compute()
        );
        $this->expectSystemFailure(static fn () => (new FormPage(new EventFormHost()))->open($form));

        // The registration on the current version keeps its recipient and context, and its mail renders.
        $values = new MailValues();
        self::assertSame('teszt@example.test', $values->recipient($key));
        $context = $values->context($key, self::now());
        self::assertSame('teszt@example.test', $context->get(MailValues::RECIPIENT_EMAIL)->text);
        self::assertSame('Teszt Elek', $context->get(MailValues::RECIPIENT_NAME)->text);
        self::assertStringContainsString('Köszönjük!', $this->render($event, $key));
    }

    /** A serving read that must fail: the page's own read of the broken form. */
    private function expectSystemFailure(callable $read): void
    {
        try {
            $read();
        } catch (SystemFailure) {
            return;
        }

        self::fail('The form being served must stay closed.');
    }
}
