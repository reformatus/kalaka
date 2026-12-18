<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Forms;

use Kalaka\Admin\Api\AdminAccess;
use Kalaka\Forms\DefinitionCheck;
use Kalaka\Forms\Module;
use Kalaka\Foundation\Api\Error\SystemFailure;
use Kalaka\Forms\Api\Forms;

/**
 * A form holding a charge's field without that charge's payer question, or holding the payer question as a
 * multi-select (#430, D6): saving it as published is refused on every path, serving it is closed; a draft or
 * a stored definition is not checked.
 */
final class PayerQuestionFieldTest extends FormsTestCase
{
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case names it
    public function set_up(): void
    {
        parent::set_up();

        (new Module())->registerMeta();
        $user = self::factory()->user->create();
        $wpUser = get_userdata($user);
        self::assertInstanceOf(\WP_User::class, $wpUser);
        $wpUser->add_cap(AdminAccess::FULL_ACCESS);
        wp_set_current_user($user);
    }

    /** Stores the charge with its payer question the way the extras save would, for the event. */
    private function storeCharge(int $event): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_extras_charges', [
            'event_id' => $event,
            'charge_key' => 'csomag',
            'position' => 0,
            'label' => 'Csomag',
            'amount' => '5000.00000000',
            'currency' => 'HUF',
            'shareable' => 0,
            'payer' => 'participant',
            'payer_field' => wp_json_encode([
                'key' => 'ki_fizet',
                'label' => 'Ki fizeti a csomagot?',
                'options' => [
                    ['value' => 'en', 'label' => 'Én', 'payer' => 'participant'],
                    ['value' => 'gyul', 'label' => 'A gyülekezetem', 'payer' => 'congregation'],
                ],
            ]),
            'version' => 1,
        ]);
        // The choice question's field, as the extras save declares it: a form joins it by its key and offers
        // only the declared options.
        $wpdb->insert($wpdb->prefix . 'kalaka_participant_fields', [
            'event_id' => $event,
            'field_key' => 'ki_fizet',
            'version' => 1,
            'type' => 'kalaka/choice-field',
            'title' => 'Ki fizeti a csomagot?',
            'options' => wp_json_encode([
                ['value' => 'en', 'label' => 'Én', 'retired_at' => null],
                ['value' => 'gyul', 'label' => 'A gyülekezetem', 'retired_at' => null],
            ]),
            'settings' => null,
            'source' => 'extension',
            'created_at' => '2026-11-13 08:00:00.000000',
            'updated_at' => '2026-11-13 08:00:00.000000',
            'position' => 0,
            'form_writable' => 1,
            'declared_by' => 'extras',
            'money_relevant' => 1,
        ]);
    }

    /** @param array<string, mixed> $params */
    private function rest(array $params): \WP_REST_Response
    {
        $request = new \WP_REST_Request('POST', '/wp/v2/kalaka_form');
        $request->set_body_params($params);
        $response = rest_do_request($request);
        self::assertInstanceOf(\WP_REST_Response::class, $response);

        return $response;
    }

    private function chargeField(): string
    {
        return $this->field('consent', 'csomag');
    }

    /** @param array<string, mixed> $attributes */
    private function payerQuestionField(array $attributes = []): string
    {
        return $this->field('choice', 'ki_fizet', $attributes + [
            'options' => [
                ['value' => 'en', 'label' => 'Én'],
                ['value' => 'gyul', 'label' => 'A gyülekezetem'],
            ],
        ]);
    }

    public function testAPublishedSaveHoldingTheChargeWithoutItsPayerQuestionIsRefusedOnRest(): void
    {
        $event = $this->create();
        $this->storeCharge($event);

        $response = $this->rest([
            'title' => 'Regisztráció',
            'status' => 'publish',
            'content' => $this->slotFields() . $this->chargeField(),
            'meta' => ['kalaka_event_id' => $event, 'kalaka_placement' => 'registration'],
        ]);

        self::assertSame(400, $response->get_status());
        $data = $response->get_data();
        self::assertIsArray($data);
        self::assertSame(
            'Az űrlapot így nem lehet menteni: az egyik mezője olyan díjtételt állít be („csomag”), amelyhez'
            . ' kérdés tartozik arról, ki fizeti, de ez a kérdés nincs az űrlapon.',
            $data['message'] ?? null
        );
        self::assertSame([], get_posts(['post_type' => 'kalaka_form', 'post_status' => 'any']));
    }

    public function testAPublishedSaveWithAMultiSelectPayerQuestionIsRefusedOnRest(): void
    {
        $event = $this->create();
        $this->storeCharge($event);

        $response = $this->rest([
            'title' => 'Regisztráció',
            'status' => 'publish',
            'content' => $this->slotFields() . $this->chargeField()
                . $this->payerQuestionField(['multiple' => true]),
            'meta' => ['kalaka_event_id' => $event, 'kalaka_placement' => 'registration'],
        ]);

        self::assertSame(400, $response->get_status());
        $data = $response->get_data();
        self::assertIsArray($data);
        self::assertSame(
            'Az űrlapot így nem lehet menteni: az egyik mezője olyan díjtételt állít be („csomag”), amelyhez'
            . ' kérdés tartozik arról, ki fizeti, és ezen a kérdésen be van kapcsolva a „Több válasz”.'
            . ' Erre a kérdésre csak egy válasz adható.',
            $data['message'] ?? null
        );
    }

    public function testAPublishedSaveWithTheChargeAndItsPayerQuestionIsTaken(): void
    {
        $event = $this->create();
        $this->storeCharge($event);

        $response = $this->rest([
            'title' => 'Regisztráció',
            'status' => 'publish',
            'content' => $this->slotFields() . $this->chargeField() . $this->payerQuestionField(),
            'meta' => ['kalaka_event_id' => $event, 'kalaka_placement' => 'registration'],
        ]);

        self::assertSame(201, $response->get_status());
    }

    public function testADraftSaveHoldingTheChargeWithoutItsPayerQuestionIsAllowed(): void
    {
        $event = $this->create();
        $this->storeCharge($event);

        $response = $this->rest([
            'title' => 'Regisztráció',
            'status' => 'draft',
            'content' => $this->slotFields() . $this->chargeField(),
            'meta' => ['kalaka_event_id' => $event, 'kalaka_placement' => 'registration'],
        ]);

        self::assertSame(201, $response->get_status());
    }

    public function testAFormFieldThatJoinsThePayerQuestionOffersOnlyTheDeclaredOptions(): void
    {
        $event = $this->create();
        $this->storeCharge($event);

        $own = $this->field('choice', 'ki_fizet', [
            'options' => [
                ['value' => 'en', 'label' => 'Én'],
                ['value' => 'mas', 'label' => 'Más'],
            ],
        ]);
        $response = $this->rest([
            'title' => 'Regisztráció',
            'status' => 'publish',
            'content' => $this->slotFields() . $this->chargeField() . $own,
            'meta' => ['kalaka_event_id' => $event, 'kalaka_placement' => 'registration'],
        ]);

        self::assertSame(400, $response->get_status(), 'An option the payer question does not declare is refused.');
    }

    public function testANonRestSaveWithoutThePayerQuestionIsVetoed(): void
    {
        $event = $this->create();
        $this->storeCharge($event);
        $made = $this->rest([
            'title' => 'Regisztráció',
            'status' => 'publish',
            'content' => $this->slotFields() . $this->chargeField() . $this->payerQuestionField(),
            'meta' => ['kalaka_event_id' => $event, 'kalaka_placement' => 'registration'],
        ]);
        $data = $made->get_data();
        self::assertIsArray($data);
        $id = (int) $data['id'];
        $stored = (string) get_post_field('post_content', $id);

        wp_update_post(['ID' => $id, 'post_content' => $this->slotFields() . $this->chargeField()]);

        self::assertSame($stored, (string) get_post_field('post_content', $id), 'The vetoed save wrote nothing.');
        self::assertStringContainsString(
            'kérdés tartozik arról, ki fizeti, de ez a kérdés nincs az űrlapon',
            (string) get_transient(DefinitionCheck::NOTICE . get_current_user_id())
        );
    }

    public function testAServedFormWithoutThePayerQuestionIsClosedButAStoredDefinitionReads(): void
    {
        $event = $this->create();
        $this->storeCharge($event);
        $id = $this->insertForm(
            $this->slotFields() . $this->chargeField(),
            ['kalaka_event_id' => $event, 'kalaka_placement' => 'registration']
        );
        $form = $this->readForm($id);

        // The stored definition (a mail's read) is not checked.
        self::assertNotNull($this->forms->definition($form));

        try {
            $this->forms->definition($form, serving: true);
            self::fail('The served form without the payer question should be closed.');
        } catch (SystemFailure $failure) {
            self::assertStringContainsString('payer_question_missing csomag', $failure->getMessage());
        }

        (new Forms())->refreshBrokenList();
        self::assertNotSame([], array_filter(
            \Kalaka\Forms\BrokenForms::stored(),
            static fn (string $line): bool => str_contains($line, '#' . $id)
        ), 'The broken-form warning names the closed form.');
    }
}
