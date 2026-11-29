<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Forms;

use Kalaka\Events\PublishEvent;
use Kalaka\Forms\Api\AnswerSet;
use Kalaka\Forms\Api\FormTerminal;
use Kalaka\Forms\DraftHandoff;
use Kalaka\Forms\Engine\FormPage;
use Kalaka\Forms\Engine\FormPageView;
use Kalaka\Forms\Engine\Rest\FormRoutes;
use Kalaka\Forms\EventFormHost;
use Kalaka\Foundation\Api\Actor\AccountActor;
use Kalaka\Foundation\Api\Actor\Actor;
use Kalaka\Foundation\Api\Actor\GuestActor;
use Kalaka\Foundation\ObjectCache;
use Kalaka\Registrations\Api\DraftClaim;
use Kalaka\Registrations\Api\Drafts;
use Kalaka\Registrations\Api\Registrations;
use Kalaka\Registrations\Api\RegistrationSubmit;
use Kalaka\Registrations\Api\SubmitRequest;
use Kalaka\Registrations\Api\SubmitResult;
use Kalaka\Registrations\Api\SubmitToken;

/**
 * A hidden text field (events-and-forms.md, "Fields"): the registrant never sees it, its value comes only
 * from a prefill or a form link, and a request's value for it is dropped on every walk — the re-fetch's, the
 * autosave's and the submit's. A condition reads it like any other answer, which is IVK's gate.
 */
final class HiddenFieldTest extends FormsTestCase
{
    private int $event;

    private int $form;

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case names this hook in snake case
    public function set_up(): void
    {
        parent::set_up();
        $GLOBALS['wp_rest_server'] = null;

        $this->event = $this->create();
        $this->update($this->event, ['capacity' => 10]);
        $this->transition(new PublishEvent(), $this->event);
        $this->form = $this->insertForm(
            '<!-- wp:kalaka/account /-->' . $this->slotFields()
                . $this->field('text', 'gate', ['hidden' => true])
                . $this->field('text', 'note'),
            ['kalaka_event_id' => $this->event]
        );
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case names this hook in snake case
    public function tear_down(): void
    {
        $GLOBALS['wp_rest_server'] = null;
        unset($_COOKIE[DraftClaim::COOKIE], $_COOKIE[DraftClaim::HANDOFF_COOKIE]);
        DraftHandoff::forget();
        wp_set_current_user(0);
        parent::tear_down();
    }

    private function version(int $form = 0): int
    {
        return $this->readForm($form > 0 ? $form : $this->form)->version;
    }

    private function logIn(): int
    {
        $user = self::factory()->user->create();
        wp_set_current_user($user);

        return $user;
    }

    /** @param array<string, string> $answers */
    private function saveDraft(int $user, array $answers, int $form = 0): void
    {
        (new Drafts($this->runner))->save(
            $this->event,
            $form > 0 ? $form : $this->form,
            $this->version($form),
            new AnswerSet($answers),
            0,
            0,
            new AccountActor($user)
        );
    }

    /** @param array<string, mixed> $answers */
    private function submit(array $answers, ?Actor $actor = null, int $form = 0): SubmitResult
    {
        $form = $form > 0 ? $form : $this->form;

        return (new RegistrationSubmit($this->runner))->submit(
            new SubmitRequest($form, $this->version($form), $answers, SubmitToken::generate()),
            $actor ?? new GuestActor()
        );
    }

    /** @return array<string, string> the registration's stored field values */
    private function valuesOf(SubmitResult $result): array
    {
        return (new Registrations())->values($result->registration);
    }

    /** @return array<string, mixed> the answers the registration's submission holds */
    private function submittedOf(SubmitResult $result): array
    {
        global $wpdb;
        $answers = $wpdb->get_var(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test inspection; prefix only
                "SELECT answers FROM {$wpdb->prefix}kalaka_submissions WHERE event_id = %d AND code = %s",
                $result->registration->eventId,
                $result->registration->code
            )
        );
        self::assertIsString($answers);

        return AnswerSet::fromJson($answers)->answers;
    }

    /** The rendered form, opened with the host's stored values. */
    private function render(int $form = 0, array $stored = []): string
    {
        $host = new PrefillingHost(new EventFormHost(), $stored);

        return (new FormPage($host))->html($form > 0 ? $form : $this->form, static function (FormPageView $view): void {
            echo $view->content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the rendered form
        });
    }

    private function page(int $form = 0): \WP_Post
    {
        $id = self::factory()->post->create([
            'post_type' => 'page',
            'post_status' => 'publish',
            'post_content' => '<!-- wp:paragraph --><p>Jelentkezés</p><!-- /wp:paragraph -->'
                . '[kalaka_form id="' . ($form > 0 ? $form : $this->form) . '"]',
        ]);
        $post = get_post($id);
        self::assertInstanceOf(\WP_Post::class, $post);

        return $post;
    }

    /** The event's account mode, set directly: the mode's own use case is S72's. */
    private function accountMode(string $mode): void
    {
        global $wpdb;
        $wpdb->update($wpdb->prefix . 'kalaka_events', ['account_mode' => $mode], ['id' => $this->event]);
        ObjectCache::clear();
    }

    /** @return list<array<string, ?string>> */
    private function draftRows(int $form = 0): array
    {
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test inspection; prefix only
                "SELECT * FROM {$wpdb->prefix}kalaka_drafts WHERE event_id = %d AND form_id = %d ORDER BY id",
                $this->event,
                $form > 0 ? $form : $this->form
            ),
            ARRAY_A
        );
        self::assertIsArray($rows);

        return $rows;
    }

    /** @return array<string, mixed> the stored answers of the only draft */
    private function storedDraft(int $form = 0): array
    {
        $rows = $this->draftRows($form);
        self::assertCount(1, $rows);

        return AnswerSet::fromJson((string) $rows[0]['answers'])->answers;
    }

    /** @param array<array-key, mixed> $body */
    private function post(string $what, array $body, int $form = 0): \WP_REST_Response
    {
        $request = new \WP_REST_Request(
            'POST',
            '/' . FormRoutes::NAMESPACE . '/forms/' . ($form > 0 ? $form : $this->form) . '/' . $what
        );
        $request->set_header('Content-Type', 'application/json');
        $request->set_body((string) wp_json_encode($body));

        return rest_do_request($request);
    }

    public function testAHiddenFieldRendersOnlyTheControlThatCarriesItsValue(): void
    {
        $html = $this->render(0, ['gate' => 'a kvízből']);

        self::assertStringContainsString('<input type="hidden" name="gate" value="a kvízből">', $html);
        self::assertStringNotContainsString('<label for="kalaka-field-gate"', $html);
        self::assertStringNotContainsString('kalaka-field-gate-error', $html);
        self::assertStringNotContainsString('aria-invalid', $html);
        // The form's visible fields are as they were.
        self::assertStringContainsString('<label for="kalaka-field-note"', $html);
    }

    public function testWithoutAValueAHiddenFieldRendersNothing(): void
    {
        $html = $this->render();

        self::assertStringNotContainsString('name="gate"', $html);
        self::assertStringNotContainsString('data-kalaka-field="gate"', $html);
    }

    /**
     * A condition reads a hidden field like any other answer, at the page and at the re-fetch; what a request
     * sends for it is dropped on both.
     */
    public function testAConditionReadsTheHiddenFieldAtThePageAndTheReFetch(): void
    {
        // Unescaped: `wp_insert_post` unslashes the content, which would eat the backslash of `\u00ed`.
        $when = wp_json_encode(['condition' => ['match' => 'all', 'items' => [
            ['key' => 'gate', 'operator' => 'equals', 'value' => 'kvíz'],
        ]]], JSON_UNESCAPED_UNICODE);
        $form = $this->insertForm(
            '<!-- wp:kalaka/account /-->' . $this->slotFields()
                . $this->field('text', 'gate', ['hidden' => true])
                . '<!-- wp:kalaka/if ' . $when . ' -->' . $this->field('text', 'extra') . '<!-- /wp:kalaka/if -->',
            ['kalaka_event_id' => $this->event]
        );
        $user = $this->logIn();
        $this->saveDraft($user, ['gate' => 'kvíz'], $form);

        self::assertMatchesRegularExpression('#name="gate" value="kvíz"#', $this->render($form));

        // The re-fetch: the draft's value decides, not the request's.
        $shows = $this->post('availability', [
            'version' => $this->version($form),
            'answers' => ['gate' => 'más'],
        ], $form);
        self::assertSame(200, $shows->get_status());
        $data = $shows->get_data();
        self::assertIsArray($data);
        self::assertTrue($data['availability']['fields']['extra'], (string) wp_json_encode($data['availability']));

        // Someone with no draft of the form: the request's value for the hidden key is no value at all.
        $this->logIn();
        $hidden = $this->post('availability', [
            'version' => $this->version($form),
            'answers' => ['gate' => 'kvíz'],
        ], $form);
        self::assertSame(200, $hidden->get_status());
        $data = $hidden->get_data();
        self::assertIsArray($data);
        self::assertFalse($data['availability']['fields']['extra']);
    }

    public function testTheSubmitTakesAHiddenFieldsValueFromTheDraftAndDropsTheRequests(): void
    {
        $user = $this->logIn();
        $this->saveDraft($user, ['gate' => 'a kvízből']);

        // A value the request sends for the hidden key is ignored: the draft's is stored.
        $forged = $this->submit(
            ['name' => 'Teszt Anna', 'email' => 'teszt.anna@example.org', 'gate' => 'hamis', 'note' => 'x'],
            new AccountActor($user)
        );
        self::assertSame('a kvízből', $this->valuesOf($forged)['gate']);
        self::assertSame('a kvízből', $this->submittedOf($forged)['gate']);
        $entries = $this->entriesOf('kalaka-portal/submit-registration');
        self::assertContains('field:gate', $this->changedFields($entries[0]));

        // And with no value in the request either.
        $this->saveDraft($user, ['gate' => 'a kvízből']);
        $silent = $this->submit(
            ['name' => 'Teszt Elek', 'email' => 'teszt.elek@example.org', 'note' => 'y'],
            new AccountActor($user)
        );
        self::assertSame('a kvízből', $this->valuesOf($silent)['gate']);
    }

    public function testWithNoDraftAHiddenFieldsRequestValueIsDropped(): void
    {
        $result = $this->submit([
            'name' => 'Teszt Anna',
            'email' => 'teszt.anna@example.org',
            'note' => 'x',
            'gate' => 'hamis',
        ]);

        self::assertArrayNotHasKey('gate', $this->valuesOf($result));
        self::assertArrayNotHasKey('gate', $this->submittedOf($result));
    }

    /**
     * The IVK gate: a terminal page conditioned on the hidden field being empty refuses the submit without a
     * prefill, and lets it through with one.
     */
    public function testATerminalPageConditionedOnTheHiddenFieldBeingEmptyGatesTheSubmit(): void
    {
        $empty = wp_json_encode(['terminal' => true, 'condition' => ['match' => 'all', 'items' => [
            ['key' => 'gate', 'operator' => 'empty'],
        ]]]);
        $form = $this->insertForm(
            '<!-- wp:kalaka/form-page --><!-- wp:kalaka/account /-->' . $this->slotFields()
                . $this->field('text', 'gate', ['hidden' => true])
                . '<!-- /wp:kalaka/form-page -->'
                . '<!-- wp:kalaka/form-page ' . $empty . ' -->'
                . '<!-- wp:paragraph --><p>Csak a kvíz után.</p><!-- /wp:paragraph -->'
                . '<!-- /wp:kalaka/form-page -->',
            ['kalaka_event_id' => $this->event]
        );
        $answers = ['name' => 'Teszt Anna', 'email' => 'teszt.anna@example.org'];
        self::assertTrue($this->forms->definition($this->readForm($form))->pages[1]->terminal);

        $user = $this->logIn();
        try {
            $this->submit($answers + ['gate' => 'hamis'], new AccountActor($user), $form);
            self::fail('The submit went through without a prefill.');
        } catch (FormTerminal) {
            self::assertSame([], $this->draftRows($form));
        }

        $this->saveDraft($user, ['gate' => 'a kvízből'], $form);
        $result = $this->submit($answers, new AccountActor($user), $form);

        self::assertSame('a kvízből', $this->valuesOf($result)['gate']);
    }

    /**
     * The autosave is no way to set a hidden key either: what the browser sends for it is replaced by the
     * draft's own value, and nothing is set when the draft holds none.
     */
    public function testTheAutosaveCannotSetAHiddenKey(): void
    {
        $this->logIn();
        $saved = $this->post('draft', [
            'version' => $this->version(),
            'answers' => ['gate' => 'hamis', 'note' => 'félkész'],
            'page' => 0,
            'claims' => 0,
        ]);

        self::assertSame(200, $saved->get_status());
        self::assertSame(['note' => 'félkész'], $this->storedDraft());

        // A draft that holds one keeps it, whatever the browser sends.
        $this->saveDraft(get_current_user_id(), ['gate' => 'a kvízből']);
        $again = $this->post('draft', [
            'version' => $this->version(),
            'answers' => ['gate' => 'hamis', 'note' => 'másik'],
            'page' => 0,
            'claims' => 0,
        ]);

        self::assertSame(200, $again->get_status());
        self::assertSame(['note' => 'másik', 'gate' => 'a kvízből'], $this->storedDraft());
    }

    /**
     * IVK's whole path with `account_mode = mandatory`: the quiz POSTs as a guest, the 303 lands the handoff in
     * the draft cookie, the sign-up makes the page load a logged-in one, which claims the guest draft, and the
     * submit stores its hidden value.
     */
    public function testAGuestQuizDraftSurvivesTheAccountStepIntoTheSubmission(): void
    {
        $this->accountMode('mandatory');
        $page = $this->page();
        $handoff = new DraftHandoff();

        // The quiz's POST, answered with the 303.
        self::assertTrue($handoff->handle($page, ['gate' => 'a kvízből', 'note' => 'első'], new GuestActor()));
        // The page the 303 leads to: the handoff becomes the draft the draft cookie names.
        $handoff->handle($page, null, new GuestActor());
        self::assertNotNull(DraftClaim::current());
        self::assertNull($this->draftRows()[0]['user_id']);

        // The sign-up: the page load after it is logged in, and claims the guest draft.
        $user = $this->logIn();
        $handoff->handle($page, null, new AccountActor($user));
        self::assertNull(DraftClaim::current());
        self::assertSame((string) $user, $this->draftRows()[0]['user_id']);

        // The submit: no hidden answer in the body, the draft's value stored.
        $result = $this->submit(
            ['name' => 'Teszt Anna', 'email' => 'teszt.anna@example.org', 'note' => 'első'],
            new AccountActor($user)
        );

        self::assertSame('a kvízből', $this->valuesOf($result)['gate']);
        self::assertSame('a kvízből', $this->submittedOf($result)['gate']);
    }
}
