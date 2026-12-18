<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Forms;

use Kalaka\Admin\Api\AdminAccess;
use Kalaka\Events\PublishEvent;
use Kalaka\Extras\Api\Extras;
use Kalaka\Extras\Charges\SetExtraCharges;
use Kalaka\Forms\DefinitionCheck;
use Kalaka\Forms\Module;
use Kalaka\Foundation\Api\Actor\GuestActor;
use Kalaka\Foundation\Api\Error\SystemFailure;
use Kalaka\Forms\Api\Forms;
use Kalaka\Foundation\Api\Module\Contributions;
use Kalaka\Foundation\Api\UseCase\Runner;
use Kalaka\Foundation\Decision\DecisionRules;
use Kalaka\Foundation\Evaluation\Evaluation;
use Kalaka\Ledger\Api\PayerKind;
use Kalaka\Ledger\Api\PayerKindInput;
use Kalaka\Ledger\Api\PayerKindSource;
use Kalaka\Pricing\Api\ConfirmationRule;
use Kalaka\Pricing\Api\Materializer;
use Kalaka\Pricing\Api\MoneySettings;
use Kalaka\Pricing\Api\ProposedMoneySettings;
use Kalaka\Pricing\CoreFeeComponents;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\RegistrationSubmit;
use Kalaka\Registrations\Api\SubmitRequest;
use Kalaka\Registrations\Api\SubmitToken;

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

    /** Whether this test has declared the congregation payer kind (a test may submit several times). */
    private bool $congregationDeclared = false;

    /** Declares the congregation payer kind for this test only; the contributions guard restores it after. */
    private function declareCongregation(): void
    {
        if ($this->congregationDeclared) {
            return;
        }
        $this->congregationDeclared = true;
        $with = clone Contributions::current();
        $with->payerKindSource(new class () implements PayerKindSource {
            public function kind(): PayerKind
            {
                return new PayerKind('congregation', 'Gyülekezet');
            }

            public function appliesTo(PayerKindInput $input): bool
            {
                return true;
            }
        });
        Contributions::record($with);
    }

    /** @return array<string, mixed> the `csomag` charge, with or without its payer question */
    private static function payerChargeItem(bool $question = true): array
    {
        $item = ['key' => 'csomag', 'label' => 'Csomag', 'amount' => '5000'];

        return $question ? $item + ['payer_field' => [
            'key' => 'ki_fizet',
            'label' => 'Ki fizeti a csomagot?',
            'options' => [
                ['value' => 'en', 'label' => 'Én', 'payer' => 'participant'],
                ['value' => 'gyul', 'label' => 'A gyülekezetem', 'payer' => 'congregation'],
            ],
        ]] : $item;
    }

    /** A runner whose evaluation composes the money, as a submit in production runs. */
    private function moneyRunner(): Runner
    {
        $money = new Materializer(new CoreFeeComponents());
        $rules = new DecisionRules();
        $rules->add(new ConfirmationRule($money->composition()), true);

        return new Runner($this->runner->clock(), true, new Evaluation($rules, money: $money));
    }

    /** @param array<string, mixed> $answers */
    private function submitAnswers(int $form, array $answers): RegistrationKey
    {
        return (new RegistrationSubmit($this->moneyRunner()))->submit(
            new SubmitRequest($form, $this->readForm($form)->version, $answers, SubmitToken::generate()),
            new GuestActor()
        )->registration;
    }

    /** @return list<string> the charge's ledger lines as "payer amount", oldest first */
    private function payerLines(RegistrationKey $key): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT payer, amount FROM %i'
            . " WHERE event_id = %d AND code = %s AND kind = 'charge' AND source_key = 'extras:csomag' ORDER BY id",
            $wpdb->prefix . 'kalaka_ledger_lines',
            $key->eventId,
            $key->code
        ), ARRAY_A);
        self::assertIsArray($rows);

        return array_map(
            static fn (array $row): string => $row['payer'] . ' '
                . (str_contains((string) $row['amount'], '.')
                    ? rtrim(rtrim((string) $row['amount'], '0'), '.')
                    : $row['amount']),
            $rows
        );
    }

    /**
     * AC3 through a real submit: the charge called with each payer answer writes that payer's line and
     * nothing else; called with no payer answer, and not called at all, it writes no line.
     */
    public function testASubmitWithTheChargeAndEachPayerAnswerWritesOnlyThatPayersLine(): void
    {
        $this->declareCongregation();
        $event = $this->create();
        $this->update($event);
        $this->transition(new PublishEvent(), $event);
        $this->runner->run(new SetExtraCharges(), [
            'event_id' => $event,
            'currency' => 'HUF',
            'charges' => [self::payerChargeItem()],
        ], $this->admin);
        $form = $this->insertForm(
            $this->slotFields() . $this->chargeField() . $this->payerQuestionField(),
            ['kalaka_event_id' => $event]
        );
        $base = ['name' => 'Teszt Elek', 'email' => 'teszt@example.org'];

        $mine = $this->submitAnswers($form, $base + ['csomag' => true, 'ki_fizet' => 'en']);
        $theirs = $this->submitAnswers($form, $base + ['csomag' => true, 'ki_fizet' => 'gyul']);
        $unanswered = $this->submitAnswers($form, $base + ['csomag' => true]);
        $uncalled = $this->submitAnswers($form, $base + ['csomag' => false, 'ki_fizet' => 'en']);

        self::assertSame(['participant 5000'], $this->payerLines($mine));
        self::assertSame(['congregation 5000'], $this->payerLines($theirs));
        self::assertSame([], $this->payerLines($unanswered), 'Called with no payer answer owes nothing on nobody.');
        self::assertSame([], $this->payerLines($uncalled), 'Not called writes nothing from the charge.');
    }

    /**
     * AC7's later-apply case through a real money settings apply: a published form holding the charge's
     * field serves while the charge has no payer question; an apply that gives the charge one closes it
     * on serve and names it in the broken-form warning.
     */
    public function testAMoneySettingsApplyGivingTheChargeItsPayerQuestionClosesThePublishedForm(): void
    {
        $this->declareCongregation();
        $event = $this->create();
        $settings = new MoneySettings($this->runner, new CoreFeeComponents());
        $apply = function (array $charge) use ($settings, $event): void {
            $report = $settings->apply(
                $event,
                new ProposedMoneySettings(components: [(new Extras())->propose($event, [$charge])]),
                $this->admin
            );
            self::assertSame([], $report->failed());
        };

        $apply(self::payerChargeItem(false));
        $id = $this->insertForm(
            $this->slotFields() . $this->chargeField(),
            ['kalaka_event_id' => $event, 'kalaka_placement' => 'registration']
        );
        self::assertNotNull(
            $this->forms->definition($this->readForm($id), serving: true),
            'The published form serves while the charge has no payer question.'
        );

        $apply(self::payerChargeItem(true));

        $form = $this->readForm($id);
        self::assertNotNull($this->forms->definition($form), 'The stored definition still reads.');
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
