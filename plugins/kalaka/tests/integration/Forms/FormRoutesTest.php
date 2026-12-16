<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Forms;

use Kalaka\Events\PublishEvent;
use Kalaka\Forms\Api\FormCaching;
use Kalaka\Forms\Api\StatusLinkButton;
use Kalaka\Forms\Engine\FormPosts;
use Kalaka\Forms\StatusLinkMarkup;
use Kalaka\Forms\Engine\Rest\FormRoutes;
use Kalaka\Foundation\Api\Audit\Correlation;
use Kalaka\Foundation\Api\LoadFailure;
use Kalaka\Foundation\Api\LoadState;
use Kalaka\Foundation\Api\UseCase\Runner;
use Kalaka\Registrations\Api\RegistrationSubmit;
use Kalaka\Registrations\Api\SubmitToken;

/**
 * S12: the public routes of a form's page, through `rest_do_request()`: the availability re-fetch and the
 * submit, their refusals and their `Cache-Control`.
 */
final class FormRoutesTest extends FormsTestCase
{
    private const ANSWERS = ['name' => 'Teszt Elek', 'email' => 'teszt@example.org'];

    private const WAITLISTED_TEXT = '<p>' . RegistrationSubmit::DEFAULT_WAITLISTED . '</p>';

    private const REGISTERED_TEXT = '<p>' . RegistrationSubmit::DEFAULT_REGISTERED . '</p>';

    private Runner $previous;

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case and WP-CLI name this hook in snake case
    public function set_up(): void
    {
        parent::set_up();
        // The routes use the published runner: the test's, with its clock.
        $this->previous = Runner::current();
        Runner::publish($this->runner);
        $GLOBALS['wp_rest_server'] = null;
        if (!\WP_Block_Type_Registry::get_instance()->is_registered(StatusLinkButton::BLOCK)) {
            register_block_type(StatusLinkButton::BLOCK, [
                'render_callback' => static fn (): string => StatusLinkMarkup::render(),
            ]);
        }
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case and WP-CLI name this hook in snake case
    public function tear_down(): void
    {
        Runner::publish($this->previous);
        $GLOBALS['wp_rest_server'] = null;
        wp_set_current_user(0);
        parent::tear_down();
    }

    /** @return array<string, mixed> */
    private function when(string $key, string $value): array
    {
        return ['match' => 'all', 'items' => [['key' => $key, 'operator' => 'equals', 'value' => $value]]];
    }

    /** @param array<string, mixed> $attributes */
    private function page(string $inner, array $attributes = []): string
    {
        return '<!-- wp:kalaka/form-page' . ($attributes === [] ? '' : ' ' . wp_json_encode($attributes)) . ' -->'
            . $inner . '<!-- /wp:kalaka/form-page -->';
    }

    /** A choice of track, and a choice of module whose PRO option shows only for the PRO track. */
    private function tracks(): string
    {
        return $this->field('choice', 'track', ['options' => [
            ['value' => 'ifi', 'label' => 'Ifi'],
            ['value' => 'pro', 'label' => 'PRO'],
        ]]) . $this->field('choice', 'module', ['options' => [
            ['value' => 'ifi_a', 'label' => 'Ifi A'],
            ['value' => 'pro_a', 'label' => 'PRO A', 'condition' => $this->when('track', 'pro')],
        ]]);
    }

    /** A choice of fee, and a choice of modules whose PRO options show only for the fee `extra`. */
    private function feeAndModules(): string
    {
        $extra = $this->when('fee', 'extra');

        return $this->field('choice', 'fee', ['options' => [
            ['value' => 'basic', 'label' => 'Alap'],
            ['value' => 'extra', 'label' => 'Támogatott'],
        ]]) . '<!-- wp:kalaka/if ' . wp_json_encode(['condition' => $extra]) . ' -->'
            . $this->field('text', 'supporter') . '<!-- /wp:kalaka/if -->'
            . $this->field('choice', 'modules', ['multiple' => true, 'options' => [
                ['value' => 'ifi_a', 'label' => 'IFI A'],
                ['value' => 'pro_a', 'label' => 'PRO A', 'condition' => $extra],
                ['value' => 'pro_b', 'label' => 'PRO B', 'condition' => $extra],
            ]]);
    }

    /** A choice of tier whose every option shows only for the PRO track (`tracks()`). */
    private function tiers(): string
    {
        $pro = $this->when('track', 'pro');

        return $this->field('choice', 'tier', ['required' => true, 'options' => [
            ['value' => 'pro_a', 'label' => 'PRO A', 'condition' => $pro],
            ['value' => 'pro_b', 'label' => 'PRO B', 'condition' => $pro],
        ]]);
    }

    /**
     * The after-submit section: a thank-you with the reference code, the status-link button (#416),
     * and a line for the waitlist.
     */
    private function afterSubmit(): string
    {
        return '<!-- wp:kalaka/after-submit --><!-- wp:paragraph --><p>Köszönjük! Kódod: '
            . '<span data-kalaka-value="registration.code">kód</span></p><!-- /wp:paragraph -->'
            . '<!-- wp:kalaka/status-link-button /-->'
            . '<!-- wp:kalaka/if ' . wp_json_encode(['condition' => $this->when('registration.status', 'waitlisted')])
            . ' --><!-- wp:paragraph --><p>Most várólistára kerültél.</p><!-- /wp:paragraph -->'
            . '<!-- /wp:kalaka/if --><!-- /wp:kalaka/after-submit -->';
    }

    /**
     * Two pages, then a terminal page for the young: page 0 the basics and the mode, page 1 a required
     * room for camp, page 2 terminal for young.
     */
    private function pages(): string
    {
        return $this->page($this->slotFields() . $this->field('choice', 'mode', ['required' => true, 'options' => [
            ['value' => 'camp', 'label' => 'Tábor'],
            ['value' => 'young', 'label' => 'Fiatal'],
        ]]))
            . $this->page($this->field('text', 'room', ['required' => true]), [
                'condition' => $this->when('mode', 'camp'),
            ])
            . $this->page('<!-- wp:paragraph --><p>Csak 14 éves kortól.</p><!-- /wp:paragraph -->', [
                'terminal' => true,
                'condition' => $this->when('mode', 'young'),
            ]);
    }

    /**
     * A published event with the capacity, and a registration-slot form of it with the content.
     *
     * @param array<string, mixed> $meta
     */
    private function openForm(string $content = '', int $capacity = 10, array $meta = []): int
    {
        $event = $this->create();
        $this->update($event, ['capacity' => $capacity]);
        $this->transition(new PublishEvent(), $event);

        return $this->insertForm(
            $content === '' ? $this->slotFields() : $content,
            $meta + ['kalaka_event_id' => $event]
        );
    }

    /** @param array<array-key, mixed>|string $body */
    private function post(int $form, string $what, array|string $body): \WP_REST_Response
    {
        $request = new \WP_REST_Request('POST', '/' . FormRoutes::NAMESPACE . '/forms/' . $form . '/' . $what);
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(is_string($body) ? $body : (string) wp_json_encode($body));

        return rest_do_request($request);
    }

    /**
     * @param array<string, mixed> $answers
     * @return array<string, mixed>
     */
    private function submitBody(int $form, array $answers = self::ANSWERS, ?string $token = null): array
    {
        return [
            'version' => $this->readForm($form)->version,
            'answers' => $answers,
            'token' => $token ?? SubmitToken::generate(),
        ];
    }

    /**
     * @param array<string, mixed> $answers
     * @return array<string, mixed>
     */
    private function availabilityBody(int $form, array $answers = [], ?int $page = null): array
    {
        $body = ['version' => $this->readForm($form)->version, 'answers' => $answers];
        if ($page !== null) {
            $body['page'] = $page;
        }

        return $body;
    }

    /** @return array<string, mixed> */
    private function data(\WP_REST_Response $response): array
    {
        $data = $response->get_data();
        self::assertIsArray($data);

        return $data;
    }

    private function assertRefused(\WP_REST_Response $response, int $status, string $code): void
    {
        self::assertSame($status, $response->get_status());
        self::assertSame($code, $this->data($response)['code']);
        self::assertSame(FormCaching::CACHE_CONTROL, $response->get_headers()['Cache-Control'] ?? null);
    }

    private function registrations(int $form): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test inspection; table prefix and constants only
            "SELECT COUNT(*) FROM {$wpdb->prefix}kalaka_registrations WHERE event_id = %d",
            $this->readForm($form)->eventId
        ));
    }

    public function testTheAvailabilityAnswersTheReadModelAndTheChoiceFieldsReRenderedForTheAnswers(): void
    {
        $form = $this->openForm($this->slotFields() . $this->tracks());

        $response = $this->post($form, 'availability', $this->availabilityBody($form, ['track' => 'ifi']));

        self::assertSame(200, $response->get_status());
        $data = $this->data($response);
        self::assertEquals(
            [
                'fields' => ['name' => true, 'email' => true, 'track' => true, 'module' => true],
                'chains' => [],
                'options' => ['module' => ['ifi_a']],
                'triggers' => ['track'],
                'withheld' => [],
                'pages' => [],
                'errors' => new \stdClass(),
            ],
            $data['availability']
        );
        self::assertSame(['module'], array_keys((array) $data['parts']));
        $part = (string) ((array) $data['parts'])['module'];
        self::assertStringContainsString('data-kalaka-field="module"', $part);
        self::assertStringContainsString('value="ifi_a"', $part);
        self::assertStringNotContainsString('value="pro_a"', $part);

        $pro = $this->data($this->post($form, 'availability', $this->availabilityBody($form, ['track' => 'pro'])));
        self::assertSame(['ifi_a', 'pro_a'], $pro['availability']['options']['module']);
        self::assertStringContainsString('value="pro_a"', (string) ((array) $pro['parts'])['module']);
    }

    /**
     * events-and-forms.md, "Conditions": a choice field none of whose options is offered "renders nothing";
     * from the re-fetch it comes back as its hidden, marked wrapper, and shows its options once one is offered.
     */
    public function testAChoiceFieldPartWithNoOfferedOptionIsHiddenUntilOneIsOffered(): void
    {
        $form = $this->openForm($this->slotFields() . $this->tracks() . $this->tiers());

        $none = $this->data($this->post($form, 'availability', $this->availabilityBody($form)));
        self::assertSame([], $none['availability']['options']['tier']);
        $hidden = (string) ((array) $none['parts'])['tier'];
        self::assertStringStartsWith(
            '<div class="kalaka-field wp-block-kalaka-choice-field" data-kalaka-field="tier"'
            . ' hidden data-kalaka-no-options>',
            trim($hidden)
        );
        self::assertStringNotContainsString('value="pro_a"', $hidden);

        $pro = $this->data($this->post($form, 'availability', $this->availabilityBody($form, ['track' => 'pro'])));
        self::assertSame(['pro_a', 'pro_b'], $pro['availability']['options']['tier']);
        $offered = (string) ((array) $pro['parts'])['tier'];
        self::assertStringContainsString('data-kalaka-field="tier">', $offered);
        self::assertStringNotContainsString('data-kalaka-no-options', $offered);
        self::assertStringContainsString('value="pro_a"', $offered);
    }

    public function testTheChoiceFieldPartIsTheFieldsBlockWithItsErrorElementAndABranchShowsForItsTrigger(): void
    {
        $form = $this->openForm($this->slotFields() . $this->feeAndModules());

        $extra = $this->data($this->post(
            $form,
            'availability',
            $this->availabilityBody($form, ['fee' => 'extra', 'supporter' => 'x'])
        ));

        self::assertSame(['fee'], $extra['availability']['triggers']);
        self::assertSame([0], $extra['availability']['chains']);
        self::assertTrue($extra['availability']['fields']['supporter']);
        self::assertSame(['modules' => ['ifi_a', 'pro_a', 'pro_b']], $extra['availability']['options']);
        self::assertSame(['modules'], array_keys((array) $extra['parts']));
        $part = (string) ((array) $extra['parts'])['modules'];
        self::assertStringStartsWith('<div class="kalaka-field wp-block-kalaka-choice-field"', trim($part));
        self::assertStringContainsString('data-kalaka-field="modules"', $part);
        self::assertStringContainsString('value="pro_b"', $part);
        self::assertStringContainsString(
            '<span id="kalaka-field-modules-error" class="kalaka-field__error" hidden></span>',
            $part
        );

        $basic = $this->data($this->post($form, 'availability', $this->availabilityBody($form, ['fee' => 'basic'])));
        self::assertSame([null], $basic['availability']['chains']);
        self::assertFalse($basic['availability']['fields']['supporter']);
        self::assertStringNotContainsString('value="pro_a"', (string) ((array) $basic['parts'])['modules']);
    }

    /** @param list<array<string, mixed>> $items @return array<string, mixed> */
    private function allOf(array $items): array
    {
        return ['match' => 'all', 'items' => $items];
    }

    /** @return array<string, mixed> */
    private function item(string $key, string $operator, mixed $value): array
    {
        return ['key' => $key, 'operator' => $operator, 'value' => $value];
    }

    /** @param array<string, mixed>|null $condition */
    private function branch(string $name, ?array $condition, string $inner): string
    {
        $attributes = $condition === null ? '' : ' ' . wp_json_encode(['condition' => $condition]);

        return '<!-- wp:kalaka/' . $name . $attributes . ' -->' . $inner . '<!-- /wp:kalaka/' . $name . ' -->';
    }

    /**
     * #383's cases in one form: chain 0 `fee = extra AND event.seats_left > 0` (supporter / plain_note),
     * chain 1 `event.seats_left = 0` alone (full_note / open_note), chain 2 the answer-driven
     * `fee = basic` holding chain 3, a withheld chain inside it (inner_open / inner_full).
     */
    private function withheldChainsForm(int $capacity = 10): int
    {
        $seatsPositive = $this->allOf([$this->item('event.seats_left', 'greaterThan', '0')]);

        return $this->openForm(
            $this->slotFields()
            . $this->field('choice', 'fee', ['options' => [
                ['value' => 'basic', 'label' => 'Alap'],
                ['value' => 'extra', 'label' => 'Támogatott'],
            ]])
            . $this->branch('if', $this->allOf([
                $this->item('fee', 'equals', 'extra'),
                $this->item('event.seats_left', 'greaterThan', '0'),
            ]), $this->field('text', 'supporter', ['required' => true]))
            . $this->branch('else', null, $this->field('text', 'plain_note'))
            . $this->branch(
                'if',
                $this->allOf([$this->item('event.seats_left', 'equals', '0')]),
                $this->field('text', 'full_note')
            )
            . $this->branch('else', null, $this->field('text', 'open_note'))
            . $this->branch(
                'if',
                $this->when('fee', 'basic'),
                $this->branch('if', $seatsPositive, $this->field('text', 'inner_open'))
                . $this->branch('else', null, $this->field('text', 'inner_full'))
            ),
            $capacity
        );
    }

    public function testBranchesCarryOnlyTheHeldBranchOfAWithheldChain(): void
    {
        $form = $this->withheldChainsForm();

        // `fee = extra` with seats left: the AND chain's `if` holds, the seats = 0 chain's `else` holds,
        // and the answer-driven chain around chain 3 does not, so chain 3 sends nothing at all (#383).
        $extra = $this->data($this->post($form, 'availability', $this->availabilityBody($form, ['fee' => 'extra'])));
        self::assertSame([0, 1, 3], $extra['availability']['withheld']);
        self::assertSame([0, 1, null, null], $extra['availability']['chains']);
        $branches = (array) $extra['branches'];
        self::assertSame([0, 1], array_keys($branches));
        self::assertStringStartsWith('<div data-kalaka-chain="0" data-kalaka-branch="0">', trim($branches[0]));
        self::assertStringContainsString('data-kalaka-field="supporter"', $branches[0]);
        self::assertStringContainsString(
            '<span id="kalaka-field-supporter-error" class="kalaka-field__error" hidden></span>',
            $branches[0]
        );
        self::assertStringNotContainsString('plain_note', $branches[0]);
        self::assertStringContainsString('data-kalaka-field="open_note"', $branches[1]);
        self::assertStringNotContainsString('full_note', $branches[1]);
        self::assertStringNotContainsString('inner_open', wp_json_encode($branches));

        // `fee = basic`: the AND chain's `else` holds and the withheld chain inside the answer-driven
        // branch that now holds sends its own held branch; the other branches' markup is nowhere.
        $basic = $this->data($this->post($form, 'availability', $this->availabilityBody($form, ['fee' => 'basic'])));
        $branches = (array) $basic['branches'];
        self::assertSame([0, 1, 3], array_keys($branches));
        self::assertStringContainsString('data-kalaka-field="plain_note"', $branches[0]);
        self::assertStringNotContainsString('supporter', $branches[0]);
        self::assertStringContainsString('data-kalaka-field="inner_open"', $branches[3]);
        self::assertStringNotContainsString('inner_full', $branches[3]);
    }

    public function testBranchesForSeatsLeftEqualsZeroAlone(): void
    {
        $form = $this->withheldChainsForm(0);

        $extra = $this->data($this->post($form, 'availability', $this->availabilityBody($form, ['fee' => 'extra'])));
        $branches = (array) $extra['branches'];
        self::assertSame([0, 1], array_keys($branches));
        // No places left: the AND chain falls to its `else`, the seats = 0 chain's `if` holds.
        self::assertStringContainsString('data-kalaka-field="plain_note"', $branches[0]);
        self::assertStringNotContainsString('supporter', $branches[0]);
        self::assertStringContainsString('<div data-kalaka-chain="1" data-kalaka-branch="0">', $branches[1]);
        self::assertStringContainsString('data-kalaka-field="full_note"', $branches[1]);
        self::assertStringNotContainsString('open_note', $branches[1]);

        $basic = $this->data($this->post($form, 'availability', $this->availabilityBody($form, ['fee' => 'basic'])));
        $branches = (array) $basic['branches'];
        self::assertSame([0, 1, 3], array_keys($branches));
        self::assertStringContainsString('data-kalaka-field="inner_full"', $branches[3]);
        self::assertStringNotContainsString('inner_open', $branches[3]);
    }

    public function testANestedWithheldChainInsideAWithheldBranchSendsOnlyWhatHolds(): void
    {
        $inner = $this->branch(
            'if',
            $this->allOf([$this->item('event.seats_left', 'equals', '0')]),
            $this->field('text', 'inner_full')
        ) . $this->branch('else', null, $this->field('text', 'inner_open'));
        $content = $this->slotFields()
            . $this->branch(
                'if',
                $this->allOf([$this->item('event.seats_left', 'greaterThan', '0')]),
                $inner
            )
            . $this->branch('else', null, $this->field('text', 'outer_else'));

        $open = $this->openForm($content, 10);
        $data = $this->data($this->post($open, 'availability', $this->availabilityBody($open)));
        $branches = (array) $data['branches'];
        self::assertSame([0, 1], array_keys($branches));
        // The outer branch carries the inner chain's anchor and its held branch, nothing of the other.
        self::assertStringContainsString('<template data-kalaka-branch-anchor="1"></template>', $branches[0]);
        self::assertStringContainsString('data-kalaka-field="inner_open"', $branches[0]);
        self::assertStringNotContainsString('inner_full', $branches[0]);
        self::assertStringNotContainsString('outer_else', $branches[0]);
        self::assertStringContainsString('data-kalaka-field="inner_open"', $branches[1]);

        $full = $this->openForm($content, 0);
        $data = $this->data($this->post($full, 'availability', $this->availabilityBody($full)));
        $branches = (array) $data['branches'];
        // The outer branch does not hold: no inner branch is sent with it, or on its own.
        self::assertSame([0], array_keys($branches));
        self::assertStringContainsString('data-kalaka-field="outer_else"', $branches[0]);
        self::assertStringNotContainsString('inner_open', $branches[0]);
        self::assertStringNotContainsString('inner_full', $branches[0]);
    }

    public function testABranchSentLaterOffersOnlyItsOptionsAndHoldsItsGrid(): void
    {
        $never = $this->when('fee', 'extra');
        $form = $this->openForm(
            $this->slotFields() . $this->field('choice', 'fee', ['options' => [
                ['value' => 'basic', 'label' => 'Alap'],
                ['value' => 'extra', 'label' => 'Támogatott'],
            ]])
            . $this->branch(
                'if',
                $this->allOf([$this->item('event.seats_left', 'greaterThan', '0')]),
                $this->field('choice', 'module', ['options' => [
                    ['value' => 'free', 'label' => 'Szabad'],
                    ['value' => 'paid', 'label' => 'Fizetős', 'condition' => $never],
                ]]) . $this->block('kalaka/choice-grid', [
                    'label' => 'Részvétel',
                    'options' => [['value' => 'yes', 'label' => 'Igen']],
                    'rows' => [
                        ['key' => 'friday', 'label' => 'Péntek'],
                        ['key' => 'saturday', 'label' => 'Szombat'],
                    ],
                ])
            )
        );

        $data = $this->data($this->post(
            $form,
            'availability',
            $this->availabilityBody($form, self::ANSWERS + ['fee' => 'basic'])
        ));
        $html = ((array) $data['branches'])[0];

        self::assertStringContainsString('value="free"', $html);
        self::assertStringNotContainsString('value="paid"', $html);
        foreach (['friday', 'saturday'] as $row) {
            self::assertTrue($data['availability']['fields'][$row]);
            self::assertStringContainsString('name="' . $row . '"', $html);
        }
        $tags = new \WP_HTML_Tag_Processor($html);
        while ($tags->next_tag('input')) {
            self::assertNull($tags->get_attribute('disabled'));
        }
    }

    public function testBranchesOnAPageThatShows(): void
    {
        $form = $this->openForm(
            $this->page($this->slotFields() . $this->field('choice', 'fee', ['options' => [
                ['value' => 'basic', 'label' => 'Alap'],
                ['value' => 'extra', 'label' => 'Támogatott'],
            ]]))
            . $this->page(
                $this->branch(
                    'if',
                    $this->allOf([$this->item('event.seats_left', 'greaterThan', '0')]),
                    $this->field('text', 'supporter')
                ) . $this->branch('else', null, $this->field('text', 'plain_note')),
                ['condition' => $this->when('fee', 'extra')]
            )
        );

        $extra = $this->data($this->post(
            $form,
            'availability',
            $this->availabilityBody($form, self::ANSWERS + ['fee' => 'extra'], 1)
        ));
        $branches = (array) $extra['branches'];
        self::assertSame([0], array_keys($branches));
        self::assertStringContainsString('data-kalaka-field="supporter"', $branches[0]);

        // The page does not show: its withheld branch is not sent.
        $basic = $this->data($this->post(
            $form,
            'availability',
            $this->availabilityBody($form, self::ANSWERS + ['fee' => 'basic'], 0)
        ));
        self::assertEquals(new \stdClass(), $basic['branches']);
    }

    public function testAFormWithoutOptionConditionsHasNoPartsAndTheJsonHasObjects(): void
    {
        $form = $this->openForm();

        $response = $this->post($form, 'availability', $this->availabilityBody($form));

        self::assertSame(200, $response->get_status());
        self::assertSame(
            '{"availability":{"fields":{"name":true,"email":true},"chains":[],"options":[],"triggers":[],'
            . '"withheld":[],"pages":[],"errors":{}},"parts":{},"branches":{}}',
            wp_json_encode($response->get_data())
        );
    }

    public function testTheAvailabilityWritesNothing(): void
    {
        $form = $this->openForm($this->slotFields() . $this->tracks());
        $entries = count($this->entriesOf('kalaka-portal/submit-registration'));

        $statements = $this->statementsDuring(function () use ($form): void {
            $this->post($form, 'availability', $this->availabilityBody($form, self::ANSWERS + ['track' => 'pro']));
        });

        $writes = array_filter(
            $statements,
            static fn (string $query): bool => preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $query) === 1
                && str_contains($query, 'kalaka_')
        );
        self::assertSame([], array_values($writes));
        self::assertSame(0, $this->registrations($form));
        self::assertCount($entries, $this->entriesOf('kalaka-portal/submit-registration'));
    }

    public function testAPageAsksForThatPagesErrorsOnly(): void
    {
        $form = $this->openForm($this->pages());

        $first = $this->data($this->post($form, 'availability', $this->availabilityBody($form, [], 0)));
        self::assertSame([true, false, false], $first['availability']['pages']);
        self::assertSame(['name', 'email', 'mode'], array_keys((array) $first['availability']['errors']));

        $camp = self::ANSWERS + ['mode' => 'camp'];
        $basicsDone = $this->data($this->post($form, 'availability', $this->availabilityBody($form, $camp, 0)));
        self::assertSame([true, true, false], $basicsDone['availability']['pages']);
        self::assertEquals(new \stdClass(), $basicsDone['availability']['errors']);

        $room = $this->data($this->post($form, 'availability', $this->availabilityBody($form, $camp, 1)));
        self::assertSame(['room'], array_keys((array) $room['availability']['errors']));

        // Without a page, no error shows while someone is typing.
        $none = $this->data($this->post($form, 'availability', $this->availabilityBody($form, $camp)));
        self::assertEquals(new \stdClass(), $none['availability']['errors']);
    }

    public function testAPageOutOfRangeOrOfTheWrongTypeIsInvalidInput(): void
    {
        $paged = $this->openForm($this->pages());
        $plain = $this->openForm();

        $outOfRange = $this->post($paged, 'availability', $this->availabilityBody($paged, [], 3));
        $this->assertRefused($outOfRange, 400, 'kalaka_invalid_input');
        $noPages = $this->post($plain, 'availability', $this->availabilityBody($plain, [], 0));
        $this->assertRefused($noPages, 400, 'kalaka_invalid_input');
        $this->assertRefused(
            $this->post($paged, 'availability', ['page' => '0'] + $this->availabilityBody($paged)),
            400,
            'kalaka_invalid_input'
        );
    }

    public function testAMalformedBodyIsInvalidInputOnBothRoutes(): void
    {
        $form = $this->openForm();
        $version = $this->readForm($form)->version;

        foreach (
            [
                ['availability', '7'],
                ['availability', ['answers' => []]],
                ['availability', ['version' => (string) $version, 'answers' => []]],
                ['availability', ['version' => $version, 'answers' => 'x']],
                ['availability', ['version' => $version, 'answers' => ['undeclared' => 'x']]],
                ['submit', ['version' => $version, 'answers' => self::ANSWERS]],
                ['submit', ['version' => $version, 'answers' => self::ANSWERS, 'token' => 'short']],
                ['submit', ['version' => $version, 'token' => SubmitToken::generate()]],
                ['submit', ['answers' => self::ANSWERS, 'token' => SubmitToken::generate()]],
            ] as [$what, $body]
        ) {
            $this->assertRefused($this->post($form, $what, $body), 400, 'kalaka_invalid_input');
        }
        self::assertSame(0, $this->registrations($form));
    }

    public function testAnOutdatedVersionIsRefusedOnBothRoutes(): void
    {
        $form = $this->openForm();
        $old = $this->readForm($form)->version;
        wp_update_post(['ID' => $form, 'post_content' => $this->slotFields() . $this->field('text', 'more')]);
        self::assertNotSame($old, $this->readForm($form)->version);

        $availability = $this->post($form, 'availability', ['version' => $old, 'answers' => []]);
        $this->assertRefused($availability, 409, 'kalaka_form_outdated');
        self::assertSame(
            'Az űrlap időközben megváltozott. Töltsd újra az oldalt, és próbáld újra.',
            $this->data($availability)['message']
        );
        $submit = ['version' => $old, 'answers' => self::ANSWERS, 'token' => SubmitToken::generate()];
        $this->assertRefused($this->post($form, 'submit', $submit), 409, 'kalaka_form_outdated');
        self::assertSame(0, $this->registrations($form));
    }

    public function testAnUnknownFormIsNotFoundOnBothRoutes(): void
    {
        $post = self::factory()->post->create();
        $body = ['version' => 1, 'answers' => self::ANSWERS, 'token' => SubmitToken::generate()];

        foreach ([999999, $post] as $id) {
            $this->assertRefused($this->post($id, 'availability', $body), 404, 'kalaka_not_found');
            $this->assertRefused($this->post($id, 'submit', $body), 404, 'kalaka_not_found');
        }
    }

    public function testAClosedFormIsRefusedWithItsCodesOnBothRoutes(): void
    {
        $form = $this->openForm();
        $now = $this->runner->clock()->now()->setTimezone(wp_timezone());
        $at = static fn (int $days): string => $now->setTime(0, 0)
            ->modify(sprintf('%+d days', $days))->format('Y-m-d H:i');
        $this->update($this->readForm($form)->eventId, [
            'registration_opens_at' => $at(-10),
            'registration_closes_at' => $at(-1),
            'starts_at' => $at(30),
            'ends_at' => $at(36),
        ]);

        $bodies = ['availability' => $this->availabilityBody($form), 'submit' => $this->submitBody($form)];
        foreach ($bodies as $what => $body) {
            $response = $this->post($form, $what, $body);
            $this->assertRefused($response, 403, 'kalaka_form_refused');
            self::assertSame('Ez az űrlap most nem küldhető be.', $this->data($response)['message']);
            self::assertSame(['outside_registration_window'], $this->data($response)['data']['refusals']);
        }
        self::assertSame(0, $this->registrations($form));
    }

    public function testARoleGatedFormIsRefusedToAGuestAndOpenToAUserWithTheRole(): void
    {
        $form = $this->openForm('', 10, [FormPosts::META_REQUIRED_ROLE => 'editor']);

        $guestAvailability = $this->post($form, 'availability', $this->availabilityBody($form));
        $this->assertRefused($guestAvailability, 403, 'kalaka_form_refused');
        self::assertSame(['role_required'], $this->data($guestAvailability)['data']['refusals']);
        $guest = $this->post($form, 'submit', $this->submitBody($form));
        $this->assertRefused($guest, 403, 'kalaka_form_refused');
        self::assertSame(['role_required'], $this->data($guest)['data']['refusals']);

        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
        self::assertSame(200, $this->post($form, 'availability', $this->availabilityBody($form))->get_status());
        $response = $this->post($form, 'submit', $this->submitBody($form));
        self::assertSame(200, $response->get_status());
        self::assertSame('registered', $this->data($response)['status']);
        self::assertSame(1, $this->registrations($form));
        self::assertSame('account', $this->entriesOf('kalaka-portal/submit-registration')[0]['actor_type']);
    }

    public function testASubmitRegistersThenWaitlistsWhenTheEventIsFull(): void
    {
        $form = $this->openForm('', 1);
        $event = $this->readForm($form)->eventId;

        $first = $this->post($form, 'submit', $this->submitBody($form));
        self::assertSame(200, $first->get_status());
        self::assertSame(FormCaching::CACHE_CONTROL, $first->get_headers()['Cache-Control'] ?? null);
        $data = $this->data($first);
        self::assertSame($event, $data['event']);
        self::assertSame('registered', $data['status']);
        self::assertFalse($data['repeated']);
        self::assertSame(self::REGISTERED_TEXT, $data['after_submit']);
        self::assertMatchesRegularExpression('/\A[0-9A-Z]{4}\z/', $data['code']);
        self::assertArrayNotHasKey('html', $data);

        $second = $this->data($this->post($form, 'submit', $this->submitBody($form, [
            'name' => 'Második Elek',
            'email' => 'masodik@example.org',
        ])));
        self::assertSame('waitlisted', $second['status']);
        self::assertSame(self::WAITLISTED_TEXT, $second['after_submit']);
        self::assertSame(2, $this->registrations($form));

        $entry = $this->entriesOf('kalaka-portal/submit-registration')[0];
        self::assertSame('guest', $entry['actor_type']);
    }

    public function testARepeatAnswersTheFirstAfterSubmitAndAReusedTokenIsRefused(): void
    {
        $form = $this->openForm();
        $body = $this->submitBody($form);

        self::assertSame(200, $this->post($form, 'submit', $body)->get_status());
        $repeat = $this->post($form, 'submit', $body);

        self::assertSame(200, $repeat->get_status());
        self::assertSame(['repeated' => true, 'after_submit' => self::REGISTERED_TEXT], $this->data($repeat));

        $other = ['answers' => ['name' => 'Más Elek', 'email' => 'mas@example.org']] + $body;
        $reused = $this->post($form, 'submit', $other);
        $this->assertRefused($reused, 409, 'kalaka_token_reused');
        self::assertSame(
            'Ez az űrlap már nem küldhető be. Töltsd újra az oldalt, ha új jelentkezést szeretnél küldeni.',
            $this->data($reused)['message']
        );
        self::assertSame(1, $this->registrations($form));
    }

    public function testTheAfterSubmitSectionRendersWithTheCodeAndAWaitlistLineOnlyOnTheWaitlist(): void
    {
        $form = $this->openForm($this->slotFields() . $this->afterSubmit(), 1);

        $first = $this->data($this->post($form, 'submit', $this->submitBody($form)));
        self::assertSame('registered', $first['status']);
        self::assertStringContainsString('Köszönjük!', $first['after_submit']);
        self::assertStringContainsString('Kódod: ' . $first['code'], wp_strip_all_tags($first['after_submit']));
        self::assertStringNotContainsString('várólistára', $first['after_submit']);
        self::assertStringNotContainsString('data-kalaka-value', $first['after_submit']);
        // The status-link button (#416): the registration's secret link, as a mail's is made.
        self::assertMatchesRegularExpression(
            '/<a href="[^"]*kalaka_link=' . $this->readForm($form)->eventId . '\.' . $first['code']
                . '\.[A-Za-z0-9_-]{22}" class="wp-element-button[^"]*">Tovább a jelentkezésemre<\/a>/',
            $first['after_submit']
        );

        $second = $this->data($this->post($form, 'submit', $this->submitBody($form, [
            'name' => 'Második Elek',
            'email' => 'masodik@example.org',
        ])));
        self::assertSame('waitlisted', $second['status']);
        self::assertStringContainsString('várólistára', $second['after_submit']);
        // A waitlisted submit's button carries its own registration's secret link too (#416).
        self::assertMatchesRegularExpression(
            '/kalaka_link=' . $this->readForm($form)->eventId . '\.' . $second['code']
                . '\.[A-Za-z0-9_-]{22}"[^>]*>Tovább a jelentkezésemre<\/a>/',
            $second['after_submit']
        );
        self::assertStringNotContainsString(
            'kalaka_link=' . $this->readForm($form)->eventId . '.' . $first['code'] . '.',
            $second['after_submit']
        );
    }

    public function testTheAfterSubmitButtonOpensTheEventsStatusPage(): void
    {
        $form = $this->openForm($this->slotFields() . $this->afterSubmit());
        $event = $this->readForm($form)->eventId;
        $page = self::factory()->post->create(['post_type' => 'page', 'post_status' => 'publish']);
        $this->events->update(
            ['status_page_post_id' => $page] + $this->updateInput($event, $this->versionOf($event)),
            $this->admin
        );

        $first = $this->data($this->post($form, 'submit', $this->submitBody($form)));

        self::assertSame(
            1,
            preg_match('/<a href="([^"]+)" class="wp-element-button[^"]*">/', $first['after_submit'], $m)
        );
        $href = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5);
        self::assertStringStartsWith(rtrim((string) get_permalink($page), '?'), $href);
        parse_str((string) wp_parse_url($href, PHP_URL_QUERY), $query);
        self::assertStringStartsWith(
            $event . '.' . $first['code'] . '.',
            (string) ($query['kalaka_link'] ?? '')
        );

        // A slot trashed meanwhile falls back to the home address.
        wp_trash_post($page);
        $secondForm = $this->openForm($this->slotFields() . $this->afterSubmit());
        $secondEvent = $this->readForm($secondForm)->eventId;
        $page2 = self::factory()->post->create(['post_type' => 'page', 'post_status' => 'publish']);
        $this->events->update(
            ['status_page_post_id' => $page2] + $this->updateInput($secondEvent, $this->versionOf($secondEvent)),
            $this->admin
        );
        wp_trash_post($page2);
        $second = $this->data($this->post($secondForm, 'submit', $this->submitBody($secondForm)));
        self::assertSame(
            1,
            preg_match('/<a href="([^"]+)" class="wp-element-button[^"]*">/', $second['after_submit'], $m)
        );
        $href = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5);
        self::assertStringStartsWith(rtrim(home_url('/'), '?'), $href);
        self::assertStringNotContainsString('page_id=' . $page2, $href);
        parse_str((string) wp_parse_url($href, PHP_URL_QUERY), $query);
        self::assertStringStartsWith(
            $secondEvent . '.' . $second['code'] . '.',
            (string) ($query['kalaka_link'] ?? '')
        );
    }

    public function testARepeatAnswersOnlyTheFirstRegistrationsAfterSubmitSection(): void
    {
        $form = $this->openForm($this->slotFields() . $this->afterSubmit());
        $body = $this->submitBody($form);

        $first = $this->data($this->post($form, 'submit', $body));
        $repeat = $this->data($this->post($form, 'submit', $body));

        self::assertSame(['repeated', 'after_submit'], array_keys($repeat));
        self::assertTrue($repeat['repeated']);
        self::assertSame($first['after_submit'], $repeat['after_submit']);
        self::assertStringContainsString('Kódod: ' . $first['code'], wp_strip_all_tags($repeat['after_submit']));
        self::assertSame(1, $this->registrations($form));
    }

    public function testMissingAnswersAreRefusedPerField(): void
    {
        $form = $this->openForm();

        $response = $this->post($form, 'submit', $this->submitBody($form, ['name' => 'Teszt Elek']));

        $this->assertRefused($response, 400, 'kalaka_invalid_answers');
        self::assertSame(['email'], array_keys($this->data($response)['data']['fields']));
        self::assertSame(0, $this->registrations($form));
    }

    public function testASubmitThatShowsATerminalPageIsRefusedAndWritesNothing(): void
    {
        $form = $this->openForm($this->pages());

        $availability = $this->data($this->post(
            $form,
            'availability',
            $this->availabilityBody($form, self::ANSWERS + ['mode' => 'young'])
        ));
        self::assertSame([true, false, true], $availability['availability']['pages']);

        $response = $this->post($form, 'submit', $this->submitBody($form, self::ANSWERS + ['mode' => 'young']));

        $this->assertRefused($response, 403, 'kalaka_form_terminal');
        self::assertSame('Ez az űrlap most nem küldhető be.', $this->data($response)['message']);
        self::assertSame(0, $this->registrations($form));

        $campAnswers = self::ANSWERS + ['mode' => 'camp', 'room' => 'A1'];
        $camp = $this->post($form, 'submit', $this->submitBody($form, $campAnswers));
        self::assertSame(200, $camp->get_status());
    }

    public function testAFailureInsideARouteIsOurHungarian500WithNoContext(): void
    {
        $form = $this->openForm($this->slotFields() . $this->tracks());
        $throw = static function (string $html, array $block): string {
            if (($block['blockName'] ?? null) === 'kalaka/choice-field') {
                throw new \RuntimeException('render exploded');
            }

            return $html;
        };
        add_filter('render_block', $throw, 10, 2);
        try {
            $response = null;
            $log = $this->capturedErrorLog(function () use ($form, &$response): void {
                $response = $this->post($form, 'availability', $this->availabilityBody($form));
            });
        } finally {
            remove_filter('render_block', $throw, 10);
        }

        self::assertInstanceOf(\WP_REST_Response::class, $response);
        $this->assertRefused($response, 500, 'kalaka_system_failure');
        $data = $this->data($response);
        self::assertStringStartsWith('Váratlan hiba történt. Próbáld újra később.', $data['message']);
        self::assertStringNotContainsString('exploded', $data['message']);
        self::assertSame(Correlation::id(), $data['data']['correlation']);
        self::assertStringContainsString('REST /kalaka-portal/v1/forms/(?P<id>\d+)/availability failed', $log);
        self::assertStringContainsString('render exploded', $log);
    }

    public function testAClosedSiteRefusesBothRoutes(): void
    {
        $form = $this->openForm();
        LoadState::record([new LoadFailure('x', 'y')]);
        try {
            $availability = $this->post($form, 'availability', $this->availabilityBody($form));
            $this->assertRefused($availability, 503, 'kalaka_site_closed');
            $this->assertRefused($this->post($form, 'submit', $this->submitBody($form)), 503, 'kalaka_site_closed');
        } finally {
            LoadState::record([]);
        }
        self::assertSame(0, $this->registrations($form));
    }
}
