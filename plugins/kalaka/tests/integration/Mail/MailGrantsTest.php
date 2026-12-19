<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Mail;

use Kalaka\Admin\Api\Access;
use Kalaka\Admin\Grant\SaveGrant;
use Kalaka\Admin\Mail\EventPage;
use Kalaka\Admin\Mail\MailPages;
use Kalaka\Admin\Mail\Texts;
use Kalaka\Admin\View\SaveView;
use Kalaka\Events\Api\Events;
use Kalaka\Events\UnpublishEvent;
use Kalaka\Foundation\Api\Actor\UserActor;
use Kalaka\Foundation\Api\Error\PermissionDenied;
use Kalaka\Foundation\Api\Module\ActionCatalogue;
use Kalaka\Mail\Api\MailAccess;
use Kalaka\Mail\Api\MailTemplates;
use Kalaka\Mail\Body\MailPosts;
use Kalaka\Mail\Module;

/**
 * The mail grant actions (spec #435, D1–D15): a grantee sees and edits one event's mail area by the
 * actions on their grant, another event's and the full-only parts stay refused, and full access is as
 * before. AC1–AC11.
 */
final class MailGrantsTest extends MailAdminTestCase
{
    /** @var array<string, mixed> */
    private array $get;

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case names this hook in snake case
    public function set_up(): void
    {
        parent::set_up();

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- saves the request's own state
        $this->get = $_GET;
        ActionCatalogue::record(new ActionCatalogue([
            self::ACTION,
            MailAccess::VIEW_OVERVIEW,
            MailAccess::VIEW_TEMPLATES,
            MailAccess::EDIT_TEMPLATES,
            MailAccess::VIEW_ACTION_MAILS,
            MailAccess::EDIT_ACTION_MAILS,
        ]));
        Access::forget();
        // The harness unregisters all meta keys after each test, so register them again the way `init` does.
        (new Module())->registerMeta();
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case and WP-CLI name this hook in snake case
    public function tear_down(): void
    {
        $_GET = $this->get;
        parent::tear_down();
    }

    /** A minimal-role user holding `$actions` on a registered-only view of the event. */
    private function grantee(int $event, string ...$actions): int
    {
        $user = self::factory()->user->create(['role' => 'kalaka_grantee']);
        $view = $this->exec(new SaveView(), [
            'event_id' => $event,
            'name' => 'Nézet',
            'filter' => [['column' => 'status', 'in' => ['registered']]],
            'columns' => [['column' => 'code', 'write' => false]],
        ]);
        self::assertIsInt($view);
        $this->exec(new SaveGrant(), [
            'event_id' => $event,
            'user_id' => $user,
            'view_id' => $view,
            'bound_value' => null,
            'actions' => $actions,
        ]);

        return $user;
    }

    /** @param array<string, mixed> $params */
    private function wpRest(string $method, string $route, array $params = []): \WP_REST_Response
    {
        $request = new \WP_REST_Request($method, $route);
        $request->set_body_params($params);
        $response = rest_do_request($request);
        self::assertInstanceOf(\WP_REST_Response::class, $response);

        return $response;
    }

    private function event(int $id): \Kalaka\Events\Api\Event
    {
        $event = (new Events())->find($id);
        self::assertNotNull($event);

        return $event;
    }

    public function testTheModuleDeclaresTheMailActionsAndAGrantCarriesEach(): void
    {
        self::assertSame(
            [
                'kalaka_manual_mail',
                'kalaka_view_mail_overview',
                'kalaka_view_mail_templates',
                'kalaka_edit_mail_templates',
                'kalaka_view_action_mails',
                'kalaka_edit_action_mails',
            ],
            (new Module())->capabilities()
        );
        $event = $this->published();
        foreach (MailAccess::PAGE_ACTIONS as $action) {
            self::assertIsInt($this->grantee($event, $action), $action);
        }
    }

    public function testTheOverviewNeedsItsOwnActionOnThePageAndInRest(): void
    {
        [$event] = $this->ready();
        $this->queue($event, '00A0');

        $viewer = $this->grantee($event, MailAccess::VIEW_OVERVIEW);
        $this->as($viewer);
        $page = EventPage::render($this->event($event));
        self::assertStringContainsString(Texts::OVERVIEW_TITLE, $page);
        self::assertStringContainsString(Texts::QUEUED, $page);
        self::assertSame(200, $this->rest('GET', '/events/' . $event . '/mail/troubled')->get_status());
        self::assertSame(200, $this->rest('GET', '/events/' . $event . '/mail/batches')->get_status());

        $templates = $this->grantee($event, MailAccess::VIEW_TEMPLATES);
        $this->as($templates);
        $page = EventPage::render($this->event($event));
        self::assertStringNotContainsString(Texts::OVERVIEW_TITLE, $page);
        self::assertSame(403, $this->rest('GET', '/events/' . $event . '/mail/troubled')->get_status());
        self::assertSame(403, $this->rest('GET', '/events/' . $event . '/mail/batches')->get_status());
    }

    public function testAViewerSeesTheTemplatesWithoutContentOrAnEditorLink(): void
    {
        [$event, $used] = $this->ready();
        $free = $this->document($event, $this->paragraph('Szabad'), 'Szabad sablon');
        $this->switchOn($event, 'registered', $used);

        $viewer = $this->grantee($event, MailAccess::VIEW_TEMPLATES);
        $this->as($viewer);
        $page = EventPage::render($this->event($event));
        self::assertStringContainsString('Szabad sablon', $page);
        self::assertStringContainsString('Sikeres jelentkezés', $page);
        self::assertStringContainsString(Texts::PUBLISHED, $page);
        self::assertStringNotContainsString('action=edit', $page);

        $read = $this->wpRest('GET', '/wp/v2/kalaka_mail/' . $free);
        self::assertSame(200, $read->get_status());
        self::assertSame('Szabad sablon', $read->get_data()['title']['rendered']);
        self::assertSame(true, $read->get_data()['meta'][MailPosts::META_USES_FRAME]);
        self::assertArrayNotHasKey('content', $read->get_data());

        // Full access reads the content as before.
        $this->as($this->admin->userId);
        $read = $this->wpRest('GET', '/wp/v2/kalaka_mail/' . $free);
        self::assertSame(200, $read->get_status());
        self::assertArrayHasKey('content', $read->get_data());
    }

    public function testAnEditorCreatesEditsPublishesAndTrashesAnUnusedTemplate(): void
    {
        [$event] = $this->ready();
        $editor = $this->grantee($event, MailAccess::EDIT_TEMPLATES);
        $this->as($editor);

        $made = $this->rest('POST', '/events/' . $event . '/mail/templates');
        self::assertSame(201, $made->get_status());
        $id = (int) $made->get_data()['id'];
        self::assertSame((string) $event, get_post_meta($id, MailPosts::META_EVENT_ID, true));
        self::assertSame('draft', get_post_status($id));
        // The block editor opens for the minimal role: the post capabilities pass per post.
        self::assertTrue(current_user_can('edit_post', $id));
        self::assertTrue(current_user_can('read_post', $id));

        $saved = $this->wpRest('POST', '/wp/v2/kalaka_mail/' . $id, [
            'title' => 'Új levél',
            'content' => $this->paragraph('Szia újra'),
            'status' => 'publish',
            'meta' => [MailPosts::META_USES_FRAME => false],
        ]);
        self::assertSame(200, $saved->get_status());
        self::assertSame('publish', get_post_status($id));
        self::assertStringContainsString('Szia újra', (string) get_post_field('post_content', $id));
        self::assertFalse((new MailPosts())->usesFrame($id));

        $draft = (new MailTemplates())->createDraft($event, new UserActor($editor));
        $trashed = $this->wpRest('DELETE', '/wp/v2/kalaka_mail/' . $draft['id']);
        self::assertSame(200, $trashed->get_status());
        self::assertSame('trash', get_post_status($draft['id']));
    }

    public function testATemplateEditorCannotTouchAUsedTemplateButAnActionEditorCanEditIt(): void
    {
        [$event, $on] = $this->ready();
        $this->switchOn($event, 'registered', $on);
        $off = $this->document($event, $this->paragraph('Kikapcsolt'), 'Kikapcsolt sablon');
        $this->updateMail(['event_id' => $event, 'mail' => 'confirmed', 'body_id' => $off]);
        $otherEvent = $this->published();
        $free = $this->document($event, $this->paragraph('Szabad'), 'Szabad');

        $editor = $this->grantee($event, MailAccess::EDIT_TEMPLATES);
        $this->as($editor);
        foreach ([$on, $off] as $used) {
            $save = $this->wpRest('POST', '/wp/v2/kalaka_mail/' . $used, [
                'content' => $this->paragraph('Átírva'),
            ]);
            self::assertSame(403, $save->get_status(), 'edit ' . $used);
            self::assertSame(403, $this->wpRest('POST', '/wp/v2/kalaka_mail/' . $used, [
                'status' => 'draft',
            ])->get_status(), 'unpublish ' . $used);
            $trash = $this->wpRest('DELETE', '/wp/v2/kalaka_mail/' . $used);
            self::assertSame(403, $trash->get_status(), 'trash ' . $used);
            self::assertContains(
                $this->wpRest('POST', '/wp/v2/kalaka_mail/' . $used, [
                    'meta' => [MailPosts::META_EVENT_ID => $otherEvent],
                ])->get_status(),
                [403, 409],
                'reassign ' . $used
            );
        }
        // Assigning the free template to a point is the action-mail edit, not theirs.
        $assign = $this->runAbility(
            'kalaka/update-action-mail',
            (string) wp_json_encode(['event_id' => $event, 'mail' => 'waitlisted', 'body_id' => $free])
        );
        self::assertSame(403, $assign->get_status());
        self::assertSame(
            403,
            $this->rest('POST', '/events/' . $event . '/mail/points/waitlisted/template')->get_status()
        );
        // A template is made through the mail routes, where its event is known, never through core's create.
        self::assertSame(403, $this->wpRest('POST', '/wp/v2/kalaka_mail', [
            'title' => 'Közvetlen',
            'status' => 'draft',
            'meta' => [MailPosts::META_EVENT_ID => $event],
        ])->get_status());

        $actionEditor = $this->grantee($event, MailAccess::EDIT_ACTION_MAILS);
        $this->as($actionEditor);
        $edit = $this->wpRest('POST', '/wp/v2/kalaka_mail/' . $on, [
            'content' => $this->paragraph('Átírva rendesen'),
            'status' => 'publish',
        ]);
        self::assertSame(200, $edit->get_status());
        self::assertStringContainsString('Átírva rendesen', (string) get_post_field('post_content', $on));
        self::assertSame('publish', get_post_status($on));
        // A switched-off point's template edits the same way, and a point's new template is D6's route.
        self::assertSame(200, $this->wpRest('POST', '/wp/v2/kalaka_mail/' . $off, [
            'content' => $this->paragraph('Kikapcsolt újra'),
        ])->get_status());
        self::assertSame(
            201,
            $this->rest('POST', '/events/' . $event . '/mail/points/waitlisted/template')->get_status()
        );
    }

    public function testEveryMailActionIsRefusedOnAnotherEvent(): void
    {
        [$event, $bodyA] = $this->ready();
        $eventB = $this->published();
        $bodyB = $this->document($eventB, $this->paragraph('Másik'), 'Másik sablon');

        $holders = [
            $this->grantee($event, MailAccess::VIEW_OVERVIEW),
            $this->grantee($event, MailAccess::VIEW_TEMPLATES),
            $this->grantee($event, MailAccess::EDIT_TEMPLATES),
            $this->grantee($event, MailAccess::VIEW_ACTION_MAILS),
            $this->grantee($event, MailAccess::EDIT_ACTION_MAILS),
        ];
        foreach ($holders as $user) {
            $this->as($user);
            self::assertContains($this->wpRest('GET', '/wp/v2/kalaka_mail/' . $bodyB)->get_status(), [401, 403]);
            self::assertSame(403, $this->wpRest('POST', '/wp/v2/kalaka_mail/' . $bodyB, [
                'content' => $this->paragraph('X'),
            ])->get_status());
            self::assertSame(403, $this->rest('GET', '/events/' . $eventB . '/mail')->get_status());
            self::assertSame(403, $this->rest('GET', '/events/' . $eventB . '/mail/troubled')->get_status());
            try {
                EventPage::render($this->event($eventB));
                self::fail('The other event\'s page rendered for user ' . $user);
            } catch (PermissionDenied) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame('Másik', trim(str_replace(
            ['<!-- wp:paragraph -->', '<p>', '</p>', '<!-- /wp:paragraph -->'],
            '',
            (string) get_post_field('post_content', $bodyB)
        )));
    }

    public function testActionViewSeesAndActionEditChangesThePointsAndTheMoments(): void
    {
        [$event, $body] = $this->ready();
        $this->switchOn($event, 'registered', $body);

        $viewer = $this->grantee($event, MailAccess::VIEW_ACTION_MAILS);
        $this->as($viewer);
        $read = $this->rest('GET', '/events/' . $event . '/mail');
        self::assertSame(200, $read->get_status());
        $data = $read->get_data();
        self::assertTrue($data['mails'][0]['enabled']);
        self::assertSame('Sikeres jelentkezés', $data['mails'][0]['template']['subject']);
        self::assertNull($data['mails'][0]['template']['edit_url']);
        self::assertFalse($data['mails'][1]['can']['enable']);
        self::assertSame([['days_before' => 3, 'time' => '08:00']], $data['reminder']['moments']);
        self::assertStringContainsString('data-kalaka-reminder-settings', EventPage::render($this->event($event)));
        self::assertSame(403, $this->runAbility('kalaka/update-action-mail', (string) wp_json_encode([
            'event_id' => $event, 'mail' => 'registered', 'enabled' => false,
        ]))->get_status());
        self::assertSame(403, $this->runAbility('kalaka/set-reminder-moments', (string) wp_json_encode([
            'event_id' => $event, 'moments' => [['days_before' => 1, 'time' => '09:00']],
        ]))->get_status());

        $editor = $this->grantee($event, MailAccess::EDIT_ACTION_MAILS);
        $this->as($editor);
        self::assertSame(200, $this->runAbility('kalaka/set-reminder-moments', (string) wp_json_encode([
            'event_id' => $event, 'moments' => [['days_before' => 1, 'time' => '09:00']],
        ]))->get_status());
        $this->as($viewer);
        $read = $this->rest('GET', '/events/' . $event . '/mail');
        self::assertSame([['days_before' => 1, 'time' => '09:00']], $read->get_data()['reminder']['moments']);

        $this->as($editor);
        self::assertSame(200, $this->runAbility('kalaka/update-action-mail', (string) wp_json_encode([
            'event_id' => $event, 'mail' => 'registered', 'enabled' => false,
        ]))->get_status());
        $this->as($viewer);
        self::assertFalse($this->rest('GET', '/events/' . $event . '/mail')->get_data()['mails'][0]['enabled']);
    }

    public function testAManualMailHolderAloneGetsNoMailPageButStillSendsFromTheGrid(): void
    {
        [$event] = $this->ready();
        $holder = $this->holder($event);
        $this->as($holder);

        $GLOBALS['menu'] = [];
        $GLOBALS['submenu'] = [];
        MailPages::menu();
        $eventItems = array_map(
            static fn (array $item): string => (string) $item[2],
            $GLOBALS['submenu']['kalaka-event-' . $event . '-registrations'] ?? []
        );
        self::assertNotContains('kalaka-event-' . $event . '-mail', $eventItems);
        try {
            EventPage::render($this->event($event));
            self::fail('The manual-mail holder reached the mail page.');
        } catch (PermissionDenied) {
            self::assertSame(403, $this->rest('GET', '/events/' . $event . '/mail')->get_status());
        }

        $preview = $this->rest('POST', '/events/' . $event . '/mail/manual/preview', [
            'selection' => ['codes' => ['00A0']],
        ]);
        self::assertSame(200, $preview->get_status());
    }

    public function testTheLayoutPausingAndClearingStayFullAccessForEveryGrantee(): void
    {
        [$event] = $this->ready();
        $this->queue($event, '00A0');
        $this->transition(new UnpublishEvent(), $event);
        $holder = $this->grantee(
            $event,
            MailAccess::VIEW_OVERVIEW,
            MailAccess::VIEW_TEMPLATES,
            MailAccess::EDIT_TEMPLATES,
            MailAccess::VIEW_ACTION_MAILS,
            MailAccess::EDIT_ACTION_MAILS
        );
        $this->as($holder);

        $read = $this->rest('GET', '/events/' . $event . '/mail');
        self::assertSame(200, $read->get_status());
        self::assertNull($read->get_data()['layout_html']);
        self::assertFalse($read->get_data()['can']['clear_event']);
        self::assertStringNotContainsString('view=layout', EventPage::render($this->event($event)));
        $_GET['view'] = 'layout';
        try {
            EventPage::render($this->event($event));
            self::fail('The levélkeret rendered for a grantee.');
        } catch (PermissionDenied) {
            self::assertSame(403, $this->runAbility('kalaka/pause-mail')->get_status());
        } finally {
            unset($_GET['view']);
        }
        self::assertSame(403, $this->runAbility('kalaka/resume-mail')->get_status());
        self::assertSame(403, $this->runAbility('kalaka/clear-event-mail', (string) wp_json_encode([
            'event_id' => $event,
        ]))->get_status());
        self::assertSame(403, $this->runAbility('kalaka/set-event-mail-layout', (string) wp_json_encode([
            'event_id' => $event, 'html' => '{{content}}',
        ]))->get_status());
        try {
            $this->exec(
                new \Kalaka\Events\UnpublishEvent(),
                ['id' => $event, 'version' => $this->versionOf($event)],
                new UserActor($holder)
            );
            self::fail('A grantee unpublished the event.');
        } catch (PermissionDenied) {
            self::addToAssertionCount(1);
        }
        self::assertNotEmpty($this->deliveries());
        self::assertSame(403, $this->rest('GET', '/mail')->get_status());

        // The same acts pass for full access, as before.
        $this->as($this->admin->userId);
        self::assertSame(200, $this->rest('GET', '/mail')->get_status());
        self::assertTrue($this->runAbility('kalaka/pause-mail')->get_data());
    }

    public function testAGranteesSaveIsKsesFilteredButKeepsKalakaBlocks(): void
    {
        [$event] = $this->ready();
        $editor = $this->grantee($event, MailAccess::EDIT_TEMPLATES);
        $this->as($editor);
        $made = $this->rest('POST', '/events/' . $event . '/mail/templates');
        $id = (int) $made->get_data()['id'];

        $condition = $this->branch('if', $this->paragraph('Feltételes'), [
            'match' => 'all',
            'items' => [['key' => 'registration.status', 'operator' => 'equals', 'value' => 'waitlisted']],
        ]);
        $saved = $this->wpRest('POST', '/wp/v2/kalaka_mail/' . $id, [
            'status' => 'draft',
            'content' => $this->paragraph('Szia') . "\n" . $condition . "\n"
                . '<!-- wp:html --><script>alert(1)</script><p>HTML</p><!-- /wp:html -->',
        ]);
        self::assertSame(200, $saved->get_status());
        $stored = (string) get_post_field('post_content', $id);
        self::assertStringNotContainsString('<script', $stored);
        self::assertStringContainsString('HTML', $stored);
        self::assertStringContainsString('wp:kalaka/if', $stored);
        self::assertStringContainsString('"registration.status"', $stored);
        self::assertStringContainsString('Feltételes', $stored);
    }
}
