<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Payments;

use Kalaka\Forms\Api\ElementRole;
use Kalaka\Forms\Api\ThemeAdaptation;
use Kalaka\Forms\Api\ThemeStyle;
use Kalaka\Forms\Engine\ThemeAdapters;
use Kalaka\Foundation\Api\Module\Contributions;
use Kalaka\Ledger\Api\LineKind;
use Kalaka\Payments\Api\OpenPayment;
use Kalaka\Payments\Api\OpenPaymentState;
use Kalaka\Portal\Api\StatusRead;
use Kalaka\Portal\CardRefusalCookie;
use Kalaka\Portal\CardRefusalState;
use Kalaka\Portal\Rest\CardPaymentRoute;
use Kalaka\Portal\StatusMarkup;
use Kalaka\Pricing\Api\ConfirmationRule;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\RegistrationStatus;
use Kalaka\Registrations\Api\Registrations;
use Kalaka\Registrations\Api\Requests;
use Kalaka\Tests\Integration\Forms\TestThemeAdapter;
use Kalaka\Tests\Integration\Portal\PortalTestCase;
use Kalaka\Tests\Integration\Portal\RecordingResponse;
use Kalaka\Tests\Integration\Registrations\TestRequestSource;

/** The status read's card state, the route that starts a card payment and the bare link to it. */
final class CardPaymentPortalTest extends PortalTestCase
{
    private FakeProvider $provider;

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case names this hook in snake case
    public function set_up(): void
    {
        parent::set_up();

        $this->provider = new FakeProvider();
        $this->contribute($this->provider);
        $GLOBALS['wp_rest_server'] = null;
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case names this hook in snake case
    public function tear_down(): void
    {
        $GLOBALS['wp_rest_server'] = null;
        $_POST = [];
        $_REQUEST = [];
        unset($GLOBALS['wp_rest_auth_cookie'], $_SERVER['HTTP_X_WP_NONCE']);
        CardRefusalState::set(null);
        wp_set_current_user(0);

        parent::tear_down();
    }

    private function contribute(FakeProvider ...$providers): void
    {
        $contributions = new Contributions();
        foreach ($providers as $provider) {
            $contributions->paymentProvider($provider);
        }
        Contributions::record($contributions);
    }

    private function owing(string $amount = '5000'): RegistrationKey
    {
        $key = $this->stored('12A3');
        $this->charge($key, $amount);
        $this->activate($key);

        return $key;
    }

    public function testItCanPayByCardWhenSomethingIsPayableAndAProviderAcceptsTheCurrency(): void
    {
        $this->owing();

        $view = (new StatusRead())->forActive();

        self::assertTrue($view?->can->payCard);
        self::assertNull($view->cardPayment);
    }

    public function testItCannotWithoutAProviderOrWhenItDoesNotAcceptOrNothingIsDue(): void
    {
        $key = $this->owing();
        $this->provider->accepts = false;
        self::assertFalse((new StatusRead())->forActive()?->can->payCard);

        $this->provider->accepts = true;
        Contributions::record(new Contributions());
        self::assertFalse((new StatusRead())->forActive()?->can->payCard);

        $this->contribute($this->provider);
        $this->pay($key, '5000');
        self::assertFalse((new StatusRead())->forActive()?->can->payCard);
    }

    public function testItCannotWhileTheEventIsNotPublishedOrTheRegistrationIsNotRegistered(): void
    {
        $this->owing();
        $this->event(['state' => 'draft']);
        self::assertFalse((new StatusRead())->forActive()?->can->payCard);

        $this->event();
        $waiting = $this->stored('00A5', \Kalaka\Registrations\Api\RegistrationStatus::Waitlisted);
        $this->activate($waiting);
        self::assertFalse((new StatusRead())->forActive()?->can->payCard);
    }

    public function testItCannotPayByCardWhileTheEventsMoneyIsBlockedAndTheControlIsGone(): void
    {
        $key = $this->owing();
        // A charge of `support`, a component no one registers now: the event's money is blocked.
        $this->record($this->line($key, LineKind::Charge, '2000', 'support:1', source: 'support'));

        $view = (new StatusRead())->forActive();
        self::assertFalse($view?->can->payCard);
        self::assertNull($view?->cardAmounts);
        // The read pages still show the recorded amounts.
        self::assertStringContainsString('Fizetendő összesen', $this->statusBlock());
        self::assertStringNotContainsString('Fizetés bankkártyával', $this->statusBlock());

        // A start from an old page is refused with the existing text; the provider is never asked to charge.
        $response = $this->post('application/json', '{}');
        self::assertSame(422, $response->get_status());
        self::assertSame('kalaka_card_payment_unavailable', $response->get_data()['code'] ?? null);
        self::assertSame([], $this->provider->requests);
    }

    public function testTheLatestRequestsStateAndTimeComeFromTheProvider(): void
    {
        $this->owing();
        $since = new \DateTimeImmutable('2026-11-30 07:00:00', new \DateTimeZone('UTC'));
        $this->provider->latest = new OpenPayment(OpenPaymentState::Failed, $since, '501');

        $card = (new StatusRead())->forActive()?->cardPayment;

        self::assertSame(OpenPaymentState::Failed, $card?->state);
        self::assertEquals($since, $card?->since);
    }

    public function testAProviderThatFailsToReadNeverBreaksTheStatus(): void
    {
        $this->owing();
        $this->provider->failsToRead = true;

        $view = (new StatusRead())->forActive();

        self::assertNotNull($view);
        self::assertFalse($view->can->payCard);
        self::assertNull($view->cardPayment);
    }

    public function testTheBareLinkShowsOnlyWhileItCanBePaidByCard(): void
    {
        $key = $this->owing();

        $html = $this->statusBlock();
        self::assertStringContainsString('Fizetés bankkártyával', $html);
        self::assertStringContainsString(rest_url('kalaka-portal/v1/card-payment'), $html);

        $this->pay($key, '5000');
        self::assertStringNotContainsString('Fizetés bankkártyával', $this->statusBlock());
    }

    /**
     * Owner ruling 2026-12-16 (#419): while a request awaits an answer there is no card payment on the status
     * page, confirmed or not — `can.payCard` is false and no button or form shows — and after the answer the
     * button comes back. A stale card-refusal flash adds no line while awaiting (nothing more than the state
     * line, the confirmed box and withdrawal/leave stands then); it shows again once the answer is in.
     */
    public function testNoCardPaymentWhileARequestAwaitsAnAnswerConfirmedOrNotAndItReturnsAfterTheAnswer(): void
    {
        // Unconfirmed and owing: payable before the request, not while it awaits.
        $key = $this->owing();
        self::assertTrue((new StatusRead())->forActive()?->can->payCard);
        $read = $this->askingForAnAnswer($key);

        $view = $read->forActive();
        self::assertTrue($view?->payment?->awaitsAnswer);
        self::assertFalse($view?->can->payCard);
        self::assertNull($view?->cardAmounts);
        $html = $this->statusBlock($read);
        self::assertStringNotContainsString('Fizetés bankkártyával', $html);
        self::assertStringNotContainsString('kalaka-pay-card', $html);

        // A stale refusal cookie adds no line while awaiting.
        CardRefusalState::set('kalaka_card_payment_unavailable');
        $html = $this->statusBlock($read);
        self::assertStringNotContainsString(StatusMarkup::CARD_UNAVAILABLE, $html);
        self::assertStringNotContainsString('kalaka-card-error', $html);
        CardRefusalState::set(null);

        // Confirmed and still owing (a later charge): the green box and the awaiting line, nothing more.
        $confirmed = $this->stored('12A6');
        $this->charge($confirmed, '5000');
        $this->pay($confirmed, '5000');
        $this->decide($confirmed, ConfirmationRule::KIND, 'confirmed');
        $this->charge($confirmed, '3000');
        $readConfirmed = $this->askingForAnAnswer($confirmed);
        $this->activate($confirmed);

        $viewConfirmed = $readConfirmed->forActive();
        self::assertTrue($viewConfirmed?->payment?->awaitsAnswer);
        self::assertTrue($viewConfirmed?->confirmation?->confirmed);
        self::assertFalse($viewConfirmed?->can->payCard);
        self::assertNull($viewConfirmed?->cardAmounts);
        $html = $this->statusBlock($readConfirmed);
        self::assertStringContainsString('<strong>Visszaigazolva.</strong>', $html);
        self::assertStringContainsString('<strong>Elbírálás alatt.</strong>', $html);
        self::assertStringNotContainsString('Pénzügyek', $html);
        self::assertStringNotContainsString('Fizetés bankkártyával', $html);
        self::assertStringNotContainsString('kalaka-pay-card', $html);

        CardRefusalState::set('kalaka_card_payment_unavailable');
        $html = $this->statusBlock($readConfirmed);
        self::assertStringNotContainsString(StatusMarkup::CARD_UNAVAILABLE, $html);
        self::assertStringNotContainsString('kalaka-card-error', $html);

        // After the answer both can pay by card again (and a refusal shows its text as before).
        $this->answered($key, TestRequestSource::OFFER);
        $this->activate($key);
        self::assertTrue($read->forActive()?->can->payCard);
        $html = $this->statusBlock($read);
        self::assertStringContainsString(StatusMarkup::CARD_UNAVAILABLE, $html);
        self::assertStringNotContainsString('Elbírálás alatt', $html);
        CardRefusalState::set(null);

        $this->answered($confirmed, TestRequestSource::OFFER);
        $this->activate($confirmed);
        self::assertTrue($readConfirmed->forActive()?->can->payCard);
        self::assertStringContainsString('Fizetés bankkártyával', $this->statusBlock($readConfirmed));
    }

    /** A request on the registration (a test source), and the read that sees it. */
    private function askingForAnAnswer(RegistrationKey $key): StatusRead
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_field_values', [
            'event_id' => $key->eventId,
            'code' => $key->code,
            'field_key' => 'support',
            'version' => 1,
            'value' => 'church',
        ]);

        return new StatusRead(registrations: new Registrations(requests: new Requests([new TestRequestSource()])));
    }

    /** An answering act's record, written behind the use case. */
    private function answered(RegistrationKey $key, string $request): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_answers', [
            'event_id' => $key->eventId,
            'code' => $key->code,
            'request' => $request,
            'approved' => 1,
            'answered_at' => '2026-11-30 12:00:00.000000',
        ]);
        // The source's answer field is the truth: the act writes it beside the record.
        $wpdb->replace($wpdb->prefix . 'kalaka_field_values', [
            'event_id' => $key->eventId,
            'code' => $key->code,
            'field_key' => $request === TestRequestSource::AID ? 'aid_award' : 'support_answer',
            'version' => 1,
            'value' => $request === TestRequestSource::AID ? '9000' : 'approved',
        ]);
    }

    public function testTheBareLinkIsAPostFormCarryingThePagesAddressAsTheReturnUrlOnASingularPageOnly(): void
    {
        $this->owing();

        // Not on a singular page: the form posts, and carries no return address (the route falls back).
        $this->go_to(home_url('/'));
        $off = $this->statusBlock();
        self::assertStringContainsString('<form class="kalaka-pay-card" method="post" action="', $off);
        // Both nonces: WordPress's own (`_wpnonce`, a `wp_rest` one) and the route's own field.
        self::assertStringContainsString('name="_wpnonce"', $off);
        self::assertStringContainsString('name="kalaka_card_nonce"', $off);
        self::assertStringNotContainsString('name="return_url"', $off);

        $page = self::factory()->post->create(['post_type' => 'page', 'post_status' => 'publish']);
        $this->go_to((string) get_permalink($page));
        $on = $this->statusBlock();
        self::assertStringContainsString('method="post"', $on);
        self::assertStringContainsString(
            '<input type="hidden" name="return_url" value="' . esc_attr((string) get_permalink($page)) . '">',
            $on
        );
    }

    /** @param array<string, mixed> $params */
    private function post(string $contentType, string $body): \WP_REST_Response
    {
        $request = new \WP_REST_Request('POST', '/kalaka-portal/v1/card-payment');
        $request->set_header('Content-Type', $contentType);
        $request->set_body($body);
        if ($contentType === 'application/json') {
            $params = (array) json_decode($body, true);
        } else {
            $params = [];
            parse_str($body, $params);
        }
        // Every ordinary post carries the page's nonce, as the rendered form and a script do.
        $params[CardPaymentRoute::NONCE_FIELD] = wp_create_nonce(CardPaymentRoute::NONCE_ACTION);
        $request->set_body_params($params);

        return rest_do_request($request);
    }

    public function testAValidNonceStartsThePaymentInJsonAndInAFormPost(): void
    {
        $this->owing();

        $json = $this->post('application/json', '{}');
        $form = $this->post('application/x-www-form-urlencoded', '');

        self::assertSame(200, $json->get_status());
        self::assertSame(['url' => 'https://pay.example.test/1'], $json->get_data());
        self::assertSame(303, $form->get_status());
        self::assertCount(2, $this->provider->requests);
    }

    public function testAJsonPostWithTheNonceInTheHeaderStartsThePayment(): void
    {
        $this->owing();
        $request = new \WP_REST_Request('POST', '/kalaka-portal/v1/card-payment');
        $request->set_header('Content-Type', 'application/json');
        $request->set_header('X-WP-Nonce', wp_create_nonce(CardPaymentRoute::NONCE_ACTION));
        $request->set_body_params([]);

        $response = rest_do_request($request);

        self::assertSame(200, $response->get_status());
        self::assertCount(1, $this->provider->requests);
    }

    /** @return array<string, array{string, bool}> */
    public static function missingOrBadNonce(): array
    {
        return [
            'JSON without a nonce' => ['application/json', false],
            'JSON with a bad nonce' => ['application/json', true],
            'a form post without a nonce' => ['application/x-www-form-urlencoded', false],
            'a form post with a bad nonce' => ['application/x-www-form-urlencoded', true],
        ];
    }

    /** @dataProvider missingOrBadNonce */
    public function testAMissingOrBadNonceIsRefusedOnBothFormAndJson(string $contentType, bool $bad): void
    {
        $this->owing();
        $request = new \WP_REST_Request('POST', '/kalaka-portal/v1/card-payment');
        $request->set_header('Content-Type', $contentType);
        $request->set_body_params($bad ? [CardPaymentRoute::NONCE_FIELD => 'kalaka_wrong'] : []);

        $response = rest_do_request($request);

        self::assertSame([], $this->provider->requests);
        if ($contentType === 'application/json') {
            self::assertSame(422, $response->get_status());
            self::assertSame('kalaka_card_nonce_invalid', $response->get_data()['code'] ?? null);
        } else {
            self::assertSame(303, $response->get_status());
            self::assertStringStartsWith(
                'kalaka_card_refusal=kalaka_card_nonce_invalid;',
                (string) $response->get_headers()['Set-Cookie']
            );
        }
    }

    /**
     * WordPress's cookie check (`rest_cookie_check_errors`, on `rest_authentication_errors`) runs before any route
     * on a real request, and never under `rest_do_request()`. It reads `_wpnonce` as a `wp_rest` nonce, so the card
     * nonce goes in the route's own field. A card nonce under `_wpnonce` is refused before any route runs (the live
     * 403 of 2026-11-30).
     */
    public function testACardNonceUnderWpnonceIsRefusedByTheCookieCheck(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'subscriber']));
        $GLOBALS['wp_rest_auth_cookie'] = true;
        // phpcs:disable WordPress.Security.NonceVerification -- a test of WordPress's own check
        $_POST = ['_wpnonce' => wp_create_nonce(CardPaymentRoute::NONCE_ACTION)];
        $_REQUEST = $_POST;

        $result = rest_cookie_check_errors(null);
        // phpcs:enable WordPress.Security.NonceVerification

        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame('rest_cookie_invalid_nonce', $result->get_error_code());
    }

    /**
     * Why the form also posts a `wp_rest` nonce as `_wpnonce`: with none at all the cookie check signs the request
     * out, and the card nonce is bound to the signed-in person, so the field's rename alone would leave a signed-in
     * person unable to pay. With both, the check keeps the person and the card nonce verifies after it.
     */
    public function testTheFormsTwoNoncesPassTheCookieCheckAndKeepThePersonForTheCardNonce(): void
    {
        $user = self::factory()->user->create(['role' => 'subscriber']);
        wp_set_current_user($user);
        $GLOBALS['wp_rest_auth_cookie'] = true;
        // The form as the status page renders it for this person: WordPress's nonce and the route's own.
        $restNonce = wp_create_nonce('wp_rest');
        $cardNonce = wp_create_nonce(CardPaymentRoute::NONCE_ACTION);
        // phpcs:disable WordPress.Security.NonceVerification -- a test of WordPress's own check
        $_POST = ['_wpnonce' => $restNonce, CardPaymentRoute::NONCE_FIELD => $cardNonce];
        $_REQUEST = $_POST;
        // phpcs:enable WordPress.Security.NonceVerification

        self::assertTrue(rest_cookie_check_errors(null));
        self::assertSame($user, get_current_user_id(), 'the cookie check keeps the person signed in');
        self::assertNotFalse(wp_verify_nonce($cardNonce, CardPaymentRoute::NONCE_ACTION));

        // Without the `wp_rest` nonce a card nonce of the same person fails: the check signs the person out first.
        $cardNonce = wp_create_nonce(CardPaymentRoute::NONCE_ACTION);
        // phpcs:disable WordPress.Security.NonceVerification -- a test of WordPress's own check
        $_POST = [CardPaymentRoute::NONCE_FIELD => $cardNonce];
        $_REQUEST = $_POST;
        // phpcs:enable WordPress.Security.NonceVerification

        self::assertTrue(rest_cookie_check_errors(null));
        self::assertSame(0, get_current_user_id());
        self::assertFalse(wp_verify_nonce($cardNonce, CardPaymentRoute::NONCE_ACTION));
    }

    public function testAJsonPostGivesTheUrl(): void
    {
        $this->owing();

        $response = $this->post('application/json', (string) wp_json_encode(['return_url' => home_url('/vissza/')]));

        self::assertSame(200, $response->get_status());
        self::assertSame(['url' => 'https://pay.example.test/1'], $response->get_data());
        self::assertSame(CardPaymentRoute::returnUrl(home_url('/vissza/'), false), $this->provider->returnUrls[0]);
        self::assertStringContainsString('no-store', (string) $response->get_headers()['Cache-Control']);
    }

    public function testAFormPostIsRedirectedWith303(): void
    {
        $this->owing();

        $response = $this->post('application/x-www-form-urlencoded', 'return_url=' . rawurlencode(home_url('/x/')));

        self::assertSame(303, $response->get_status());
        self::assertSame('https://pay.example.test/1', $response->get_headers()['Location']);
        self::assertArrayNotHasKey('Set-Cookie', $response->get_headers());
    }

    public function testAReturnAddressOnAnotherSiteIsNotUsed(): void
    {
        $this->owing();

        $this->post('application/json', (string) wp_json_encode(['return_url' => 'https://elsewhere.example.net/']));

        self::assertSame(CardPaymentRoute::returnUrl(home_url('/'), false), $this->provider->returnUrls[0]);
    }

    public function testWithoutAnActiveRegistrationItIsRefusedWithItsCode(): void
    {
        $this->activate(null);

        $response = $this->post('application/json', '{}');

        self::assertSame(422, $response->get_status());
        self::assertSame('kalaka_card_payment_unavailable', $response->get_data()['code'] ?? null);
        self::assertSame([], $this->provider->requests);
    }

    public function testWhatIsNotPayableIsRefusedWithItsCodeByTheRoute(): void
    {
        $key = $this->stored('12A3');
        $this->activate($key);

        $response = $this->post('application/json', '{}');

        self::assertSame(422, $response->get_status());
        self::assertSame('kalaka_card_payment_unavailable', $response->get_data()['code'] ?? null);
    }

    public function testWithoutAProviderTheRouteGivesItsCode(): void
    {
        $this->owing();
        Contributions::record(new Contributions());

        $response = $this->post('application/json', '{}');

        self::assertSame('kalaka_no_payment_provider', $response->get_data()['code'] ?? null);
    }

    /** @return array<string, array{OpenPaymentState, bool}> */
    public static function statesAndWhetherItCanPay(): array
    {
        return [
            'pending: the next start replaces the order' => [OpenPaymentState::Pending, true],
            'failed: the next start replaces the order' => [OpenPaymentState::Failed, true],
            'processing: in flight' => [OpenPaymentState::Processing, false],
            'paid, not yet recorded' => [OpenPaymentState::Paid, false],
        ];
    }

    /** @dataProvider statesAndWhetherItCanPay */
    public function testItCanPayByCardOnlyWhileNothingIsInFlightOrPaidAndUnrecorded(
        OpenPaymentState $state,
        bool $can,
    ): void {
        $this->owing();
        $this->provider->latest = new OpenPayment($state, new \DateTimeImmutable('2026-11-30 07:00:00'), '501');

        $view = (new StatusRead())->forActive();

        self::assertSame($can, $view?->can->payCard);
        self::assertSame($state, $view?->cardPayment?->state);
        self::assertSame($can, str_contains($this->statusBlock(), 'Fizetés bankkártyával'));
    }

    public function testTheBareButtonLooksLikeTheFormsSubmitButton(): void
    {
        $this->owing();
        self::assertStringContainsString('<button type="submit" class="wp-element-button">', $this->statusBlock());

        $contributions = new Contributions();
        $contributions->paymentProvider($this->provider);
        $contributions->themeAdapter(new TestThemeAdapter(new ThemeAdaptation(
            [ElementRole::SubmitButton->value => ['et_pb_button']],
            errorColour: '#e02b20'
        )));
        Contributions::record($contributions);
        ThemeAdapters::reset();

        self::assertStringContainsString('class="wp-element-button et_pb_button"', $this->statusBlock());
        self::assertSame('wp-element-button et_pb_button', ThemeStyle::buttonClass());
        self::assertSame('#e02b20', ThemeStyle::errorColor());
        ThemeAdapters::reset();
    }

    public function testARefusedFormPostGoesBackWithOnlyTheCode(): void
    {
        $key = $this->stored('12A3');
        $this->activate($key);

        $response = $this->post(
            'application/x-www-form-urlencoded',
            'return_url=' . rawurlencode(home_url('/vissza/'))
        );

        self::assertSame(303, $response->get_status());
        self::assertSame(home_url('/vissza/') . '#' . CardPaymentRoute::ERROR_ID, $response->get_headers()['Location']);
        $cookie = (string) $response->get_headers()['Set-Cookie'];
        self::assertStringStartsWith(
            'kalaka_card_refusal=kalaka_card_payment_unavailable; Max-Age=120; Path=/',
            $cookie
        );
        self::assertStringContainsString('HttpOnly; SameSite=Lax', $cookie);
        self::assertStringContainsString('no-store', (string) $response->get_headers()['Cache-Control']);
    }

    public function testARefusedFormPostWithAnotherSitesReturnAddressGoesToTheHomePage(): void
    {
        $this->activate(null);

        $response = $this->post(
            'application/x-www-form-urlencoded',
            'return_url=' . rawurlencode('https://elsewhere.example.net/')
        );

        self::assertSame(home_url('/') . '#' . CardPaymentRoute::ERROR_ID, $response->get_headers()['Location']);
    }

    public function testAnErrorThatIsNoKalakaRefusalReachesNobodyAsItsMessage(): void
    {
        $this->owing();
        $this->provider->payThrows = new \RuntimeException('Raw English <b>message</b> from the provider');

        $json = $this->post('application/json', '{}');
        $form = $this->post('application/x-www-form-urlencoded', '');

        self::assertSame(500, $json->get_status());
        self::assertSame('kalaka_system_failure', $json->get_data()['code'] ?? null);
        self::assertStringNotContainsString('Raw English', (string) wp_json_encode($json->get_data()));
        self::assertSame(303, $form->get_status());
        self::assertSame(home_url('/') . '#' . CardPaymentRoute::ERROR_ID, $form->get_headers()['Location']);
        self::assertStringStartsWith(
            'kalaka_card_refusal=kalaka_system_failure;',
            (string) $form->get_headers()['Set-Cookie']
        );
    }

    public function testTheRefusalIsShownOnceByTheNextStatusReadAndTheCookieIsExpired(): void
    {
        $this->owing();
        $response = new RecordingResponse();

        CardRefusalCookie::read(['kalaka_card_refusal' => 'kalaka_card_payment_in_flight'], $response);

        self::assertSame(['', -1], $response->cookies['kalaka_card_refusal']);
        self::assertSame('kalaka_card_payment_in_flight', (new StatusRead())->forActive()?->cardRefusal);
        // Every block of the same request sees it (the transfer block may render first).
        self::assertSame('kalaka_card_payment_in_flight', (new StatusRead())->forActive()?->cardRefusal);

        // The next request: the cookie is gone, so is the refusal.
        CardRefusalCookie::read([], new RecordingResponse());
        self::assertNull((new StatusRead())->forActive()?->cardRefusal);
    }

    public function testTheCookieIsReadAfterCanonicalRedirection(): void
    {
        $found = false;
        foreach ($GLOBALS['wp_filter']['template_redirect']->callbacks[11] ?? [] as $callback) {
            $function = $callback['function'];
            $found = $found || (is_array($function) && $function[0] instanceof \Kalaka\Portal\Module
                && $function[1] === 'readCardRefusal');
        }
        self::assertTrue($found);
        self::assertSame(10, has_action('template_redirect', 'redirect_canonical'));
    }

    public function testACookieValueThatIsNoKnownCodeIsDroppedAndExpired(): void
    {
        $this->owing();
        $response = new RecordingResponse();

        CardRefusalCookie::read(['kalaka_card_refusal' => '<b>hack</b>'], $response);

        self::assertSame(['', -1], $response->cookies['kalaka_card_refusal']);
        self::assertNull((new StatusRead())->forActive()?->cardRefusal);
    }

    public function testNoCookieMeansNoRefusalAndSetsNothing(): void
    {
        $this->owing();
        $response = new RecordingResponse();

        CardRefusalCookie::read([], $response);

        self::assertSame([], $response->cookies);
        self::assertNull((new StatusRead())->forActive()?->cardRefusal);
    }

    public function testAPaidRequestCountsAsInFlightUntilItsLinesAreRecorded(): void
    {
        $key = $this->owing();
        $this->provider->latest = new OpenPayment(
            OpenPaymentState::Paid,
            new \DateTimeImmutable('2026-11-30 09:30:00'),
            '501'
        );
        self::assertFalse((new StatusRead())->forActive()?->can->payCard);

        $this->record($this->line(
            $key,
            LineKind::Payment,
            '-5000',
            'online:fake:order:501:71',
            paidAt: '2026-11-30 09:30:00',
            sourceType: 'fake_order',
            source: '501'
        ));
        $this->charge($key, '3000');

        self::assertTrue((new StatusRead())->forActive()?->can->payCard);
    }

    /** @return array<string, array{string, string}> */
    public static function refusalCodesAndTexts(): array
    {
        return [
            'unavailable' => [
                'kalaka_card_payment_unavailable',
                'Most nem tudsz bankkártyával fizetni. Próbáld újra később.',
            ],
            'no provider' => [
                'kalaka_no_payment_provider',
                'A bankkártyás fizetés jelenleg nem érhető el.',
            ],
            'in flight' => [
                'kalaka_card_payment_in_flight',
                'Egy korábbi bankkártyás fizetésed még nem zárult le, ezért most nem indíthatsz újat.',
            ],
            'stale nonce' => [
                'kalaka_card_nonce_invalid',
                'Az oldal nem volt naprakész, ezért a fizetés nem indult el. Próbáld újra.',
            ],
            'refused amount' => [
                'kalaka_card_amount_refused',
                'Az oldal nem volt naprakész, ezért a fizetés nem indult el. Próbáld újra.',
            ],
            'invalid input' => [
                'kalaka_invalid_input',
                'Az oldal nem volt naprakész, ezért a fizetés nem indult el. Próbáld újra.',
            ],
            'generic' => [
                'kalaka_system_failure',
                'Váratlan hiba történt. Próbáld újra később.',
            ],
        ];
    }

    /** @dataProvider refusalCodesAndTexts */
    public function testARefusalShowsItsTextAboveTheCardButtonsAsAnAlert(string $code, string $text): void
    {
        $this->owing();
        CardRefusalCookie::read(['kalaka_card_refusal' => $code], new RecordingResponse());

        $html = $this->statusBlock();

        self::assertStringContainsString($text, $html);
        self::assertStringContainsString('role="alert"', $html);
        self::assertStringContainsString('tabindex="-1"', $html);
        self::assertStringContainsString('id="' . CardPaymentRoute::ERROR_ID . '"', $html);
        self::assertStringContainsString('style="color: #cc1818"', $html);
        self::assertStringNotContainsString($code, $html);
        self::assertLessThan(
            strpos($html, 'Fizetés bankkártyával'),
            strpos($html, $text),
            'the refusal stands above the card buttons'
        );
    }

    public function testAnUnknownRefusalCodeShowsTheGenericText(): void
    {
        self::assertSame(
            'Váratlan hiba történt. Próbáld újra később.',
            StatusMarkup::cardRefusalText('kalaka_something_else')
        );
    }

    public function testARefusalUsesTheThemeAdaptersErrorColour(): void
    {
        $this->owing();
        $contributions = new Contributions();
        $contributions->paymentProvider($this->provider);
        $contributions->themeAdapter(new TestThemeAdapter(new ThemeAdaptation(
            [ElementRole::SubmitButton->value => ['et_pb_button']],
            errorColour: '#e02b20'
        )));
        Contributions::record($contributions);
        ThemeAdapters::reset();
        CardRefusalCookie::read(
            ['kalaka_card_refusal' => 'kalaka_card_payment_unavailable'],
            new RecordingResponse()
        );

        $html = $this->statusBlock();

        self::assertStringContainsString('style="color: #e02b20"', $html);
        self::assertStringContainsString('class="wp-element-button et_pb_button"', $html);
        ThemeAdapters::reset();
    }

    public function testARefusalShowsAloneWhereThereIsNoCardButton(): void
    {
        $key = $this->owing();
        $this->pay($key, '5000');
        CardRefusalCookie::read(
            ['kalaka_card_refusal' => 'kalaka_card_payment_unavailable'],
            new RecordingResponse()
        );

        $html = $this->statusBlock();
        self::assertStringContainsString(StatusMarkup::CARD_UNAVAILABLE, $html);
        self::assertStringNotContainsString('Fizetés bankkártyával', $html);

        foreach ([[RegistrationStatus::Withdrawn, '00A0'], [RegistrationStatus::Removed, '00A2']] as [$status, $code]) {
            CardRefusalState::set(null);
            $other = $this->stored($code, $status);
            $this->charge($other, '1000');
            $this->activate($other);
            CardRefusalCookie::read(['kalaka_card_refusal' => 'kalaka_no_payment_provider'], new RecordingResponse());
            $html = $this->statusBlock();
            self::assertStringContainsString(StatusMarkup::CARD_NO_PROVIDER, $html, $status->value);
            self::assertStringNotContainsString('Fizetés bankkártyával', $html, $status->value);
        }

        $waiting = $this->stored('00A5', RegistrationStatus::Waitlisted);
        $this->activate($waiting);
        CardRefusalCookie::read(['kalaka_card_refusal' => 'kalaka_card_nonce_invalid'], new RecordingResponse());
        $html = $this->statusBlock();
        self::assertStringContainsString(StatusMarkup::CARD_STALE, $html);
        self::assertStringNotContainsString('Fizetés bankkártyával', $html);
    }

    /**
     * The stale `_wpnonce` of #354, through WordPress's own cookie check and `rest_post_dispatch` (as a real
     * request's `serve_request()` runs them): a plain post becomes the route's own refusal answer, JSON and
     * other routes keep WordPress's 403.
     *
     * @param array<string, mixed> $params
     */
    private function staleNonceAnswer(
        string $route,
        string $method,
        string $contentType,
        array $params,
    ): \WP_REST_Response {
        rest_get_server();
        // phpcs:disable WordPress.Security.NonceVerification -- a test of WordPress's own cookie check
        $result = rest_cookie_check_errors(null);
        // phpcs:enable WordPress.Security.NonceVerification
        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame('rest_cookie_invalid_nonce', $result->get_error_code());

        $request = new \WP_REST_Request($method, $route);
        $request->set_header('Content-Type', $contentType);
        $request->set_body_params($params);
        $response = apply_filters(
            'rest_post_dispatch',
            rest_convert_error_to_response($result),
            rest_get_server(),
            $request
        );
        self::assertInstanceOf(\WP_REST_Response::class, $response);

        return $response;
    }

    /** @param array<string, mixed> $params */
    private function staleNoncePost(string $contentType, array $params): \WP_REST_Response
    {
        return $this->staleNonceAnswer('/kalaka-portal/v1/card-payment', 'POST', $contentType, $params);
    }

    public function testAStaleWpRestNonceOnAPlainPostBecomesTheRefusals303AndCookie(): void
    {
        $this->owing();
        $params = ['return_url' => home_url('/vissza/')];

        // Logged out, with a bad nonce.
        wp_set_current_user(0);
        $GLOBALS['wp_rest_auth_cookie'] = true;
        // phpcs:disable WordPress.Security.NonceVerification -- a test of WordPress's own cookie check
        $_POST = ['_wpnonce' => 'kalaka_wrong'];
        $_REQUEST = $_POST;
        // phpcs:enable WordPress.Security.NonceVerification
        $loggedOut = $this->staleNoncePost('application/x-www-form-urlencoded', $params);

        // Logged in, with a bad nonce.
        wp_set_current_user(self::factory()->user->create(['role' => 'subscriber']));
        $GLOBALS['wp_rest_auth_cookie'] = true;
        // phpcs:disable WordPress.Security.NonceVerification -- a test of WordPress's own cookie check
        $_POST = ['_wpnonce' => 'kalaka_wrong'];
        $_REQUEST = $_POST;
        // phpcs:enable WordPress.Security.NonceVerification
        $loggedIn = $this->staleNoncePost('application/x-www-form-urlencoded', $params);

        // Logged in at render (the nonce was made for this person), logged out at post.
        $user = self::factory()->user->create(['role' => 'subscriber']);
        wp_set_current_user($user);
        $rendered = wp_create_nonce('wp_rest');
        wp_set_current_user(0);
        $GLOBALS['wp_rest_auth_cookie'] = true;
        // phpcs:disable WordPress.Security.NonceVerification -- a test of WordPress's own cookie check
        $_POST = ['_wpnonce' => $rendered];
        $_REQUEST = $_POST;
        // phpcs:enable WordPress.Security.NonceVerification
        $loggedOutAtPost = $this->staleNoncePost('application/x-www-form-urlencoded', $params);

        $answers = ['logged out' => $loggedOut, 'logged in' => $loggedIn, 'logged out at post' => $loggedOutAtPost];
        foreach ($answers as $label => $response) {
            self::assertSame(303, $response->get_status(), $label);
            self::assertSame(
                home_url('/vissza/') . '#' . CardPaymentRoute::ERROR_ID,
                $response->get_headers()['Location'] ?? null,
                $label
            );
            self::assertStringStartsWith(
                'kalaka_card_refusal=kalaka_card_nonce_invalid;',
                (string) ($response->get_headers()['Set-Cookie'] ?? ''),
                $label
            );
            self::assertStringContainsString(
                'no-store',
                (string) ($response->get_headers()['Cache-Control'] ?? ''),
                $label
            );
        }
        self::assertSame([], $this->provider->requests);
    }

    public function testAStaleWpRestNonceFromAPopupGoesToTheReturnEndpoint(): void
    {
        $this->owing();
        wp_set_current_user(0);
        $GLOBALS['wp_rest_auth_cookie'] = true;
        // phpcs:disable WordPress.Security.NonceVerification -- a test of WordPress's own cookie check
        $_POST = ['_wpnonce' => 'kalaka_wrong'];
        $_REQUEST = $_POST;
        // phpcs:enable WordPress.Security.NonceVerification

        $params = ['return_url' => home_url('/vissza/')];
        $popup = $this->staleNoncePost('application/x-www-form-urlencoded', $params + ['popup' => '1']);
        $array = $this->staleNoncePost('application/x-www-form-urlencoded', $params + ['popup' => ['1']]);

        self::assertSame(
            CardPaymentRoute::returnUrl(home_url('/vissza/'), true),
            $popup->get_headers()['Location'] ?? null
        );
        self::assertSame(
            home_url('/vissza/') . '#' . CardPaymentRoute::ERROR_ID,
            $array->get_headers()['Location'] ?? null
        );
    }

    public function testAStaleWpRestNonceKeepsWordPresssRefusalForJsonAndOtherRoutes(): void
    {
        $this->owing();
        wp_set_current_user(0);
        $GLOBALS['wp_rest_auth_cookie'] = true;
        // phpcs:disable WordPress.Security.NonceVerification -- a test of WordPress's own cookie check
        $_POST = ['_wpnonce' => 'kalaka_wrong'];
        $_REQUEST = $_POST;
        // phpcs:enable WordPress.Security.NonceVerification

        $json = $this->staleNoncePost('application/json', ['return_url' => home_url('/vissza/')]);
        self::assertSame(403, $json->get_status());
        self::assertSame('rest_cookie_invalid_nonce', $json->as_error()?->get_error_code());

        $withdraw = $this->staleNonceAnswer(
            '/kalaka-portal/v1/withdraw',
            'POST',
            'application/x-www-form-urlencoded',
            ['return_url' => home_url('/vissza/')]
        );
        self::assertSame(403, $withdraw->get_status());
        self::assertSame('rest_cookie_invalid_nonce', $withdraw->as_error()?->get_error_code());

        $get = $this->staleNonceAnswer(
            '/kalaka-portal/v1/card-payment',
            'GET',
            'application/x-www-form-urlencoded',
            ['return_url' => home_url('/vissza/')]
        );
        self::assertSame(403, $get->get_status());
    }

    public function testAStaleWpRestNonceWithAForeignReturnAddressGoesHome(): void
    {
        $this->owing();
        wp_set_current_user(0);
        $GLOBALS['wp_rest_auth_cookie'] = true;
        // phpcs:disable WordPress.Security.NonceVerification -- a test of WordPress's own cookie check
        $_POST = ['_wpnonce' => 'kalaka_wrong'];
        $_REQUEST = $_POST;
        // phpcs:enable WordPress.Security.NonceVerification

        $response = $this->staleNoncePost(
            'application/x-www-form-urlencoded',
            ['return_url' => 'https://elsewhere.example.net/']
        );

        self::assertSame(303, $response->get_status());
        self::assertSame(
            home_url('/') . '#' . CardPaymentRoute::ERROR_ID,
            $response->get_headers()['Location'] ?? null
        );
    }
}
