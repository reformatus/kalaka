<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Mail;

use Kalaka\Events\Api\Events;
use Kalaka\Foundation\ObjectCache;
use Kalaka\Foundation\Api\UseCase\Runner;
use Kalaka\Mail\Body\MailRenderer;
use Kalaka\Mail\Body\MailValues;
use Kalaka\Mail\Reminder\QueueReminders;
use Kalaka\Mail\Reminder\ReminderMoment;
use Kalaka\Mail\Reminder\ReminderPending;
use Kalaka\Mail\Reminder\ReminderRepository;
use Kalaka\Mail\Reminder\ReminderStep;
use Kalaka\Mail\Reminder\SetReminderMoments;
use Kalaka\Pricing\Api\ConfirmationRule;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\Registrations;
use Kalaka\Registrations\Api\Requests;
use Kalaka\Tests\Integration\Foundation\TestClock;
use Kalaka\Tests\Integration\LogCapture;
use Kalaka\Tests\Integration\Registrations\TestRequestSource;

/**
 * The payment-deadline reminder (issue #306, D1–D14, AC1–AC9): the point in the catalogue, its moments,
 * the periodic step's once-only sends, the exclusions, the catch-up, the failed run, and D5's value.
 * Timeline (site zone Budapest, payment due in 7 days): registered 2026-11-27 08:00 UTC shows the
 * deadline day 2026-12-04; the 3-day row's moment is 2026-12-01 07:00 UTC (08:00 in Budapest).
 */
final class PaymentReminderTest extends MailAdminTestCase
{
    use LogCapture;

    private const REGISTERED = '2026-11-27 08:00:00';

    // --- AC1: the point, the default row, the refusals -------------------------------------------------

    public function testTheDefaultMomentStandsForAnEventThatNeverSavedOne(): void
    {
        $event = $this->world(on: false);

        self::assertSame(
            [['days_before' => 3, 'time' => '08:00']],
            array_map(static fn (ReminderMoment $m): array => $m->toArray(), $this->moments($event))
        );
        $row = array_values(array_filter(
            $this->settings($event),
            static fn (array $mail): bool => $mail['mail'] === 'payment_reminder'
        ))[0];
        self::assertSame('Közeledő fizetési határidő', $row['label']);
    }

    public function testAMomentsSaveStandsInSendingOrderAfterAReload(): void
    {
        $event = $this->world(on: false);
        $this->saveMoments($event, [
            ['days_before' => 1, 'time' => '09:00'],
            ['days_before' => 3, 'time' => '08:00'],
            ['days_before' => 3, 'time' => '07:30'],
            ['days_before' => 0, 'time' => '08:00'],
        ]);

        self::assertSame(
            [
                ['days_before' => 3, 'time' => '07:30'],
                ['days_before' => 3, 'time' => '08:00'],
                ['days_before' => 1, 'time' => '09:00'],
                ['days_before' => 0, 'time' => '08:00'],
            ],
            array_map(static fn (ReminderMoment $m): array => $m->toArray(), $this->moments($event))
        );
    }

    public function testTheMomentsRefusalsAreD11s(): void
    {
        $event = $this->world(on: false);
        $cases = [
            [[], 'kalaka_reminder_moments_empty', 'Legalább egy időpontot meg kell adni.'],
            [[['days_before' => 366, 'time' => '08:00']], 'kalaka_reminder_days_invalid',
                'A napok száma csak 0 és 365 közötti egész szám lehet.'],
            [[['days_before' => -1, 'time' => '08:00']], 'kalaka_reminder_days_invalid',
                'A napok száma csak 0 és 365 közötti egész szám lehet.'],
            [[['days_before' => 1.5, 'time' => '08:00']], 'kalaka_reminder_days_invalid',
                'A napok száma csak 0 és 365 közötti egész szám lehet.'],
            [[['days_before' => 'három', 'time' => '08:00']], 'kalaka_reminder_days_invalid',
                'A napok száma csak 0 és 365 közötti egész szám lehet.'],
            [[['days_before' => 3, 'time' => '']], 'kalaka_reminder_time_missing',
                'Minden sorban add meg, hány órától menjen ki a levél.'],
            [[['days_before' => 3]], 'kalaka_reminder_time_missing',
                'Minden sorban add meg, hány órától menjen ki a levél.'],
            [
                [['days_before' => 3, 'time' => '08:00'], ['days_before' => 3, 'time' => '08:00']],
                'kalaka_reminder_moment_duplicate',
                'Ez az időpont már szerepel a listában.',
            ],
        ];
        foreach ($cases as [$moments, $code, $text]) {
            try {
                $this->saveMoments($event, $moments);
                self::fail('Expected ' . $code . '.');
            } catch (\Kalaka\Foundation\Api\Error\RuleViolation $e) {
                self::assertSame($code, $e->errorCode());
                self::assertStringEndsWith($text, $e->publicMessage());
            }
        }
        // Nothing was stored by the refusals: the default still stands.
        self::assertSame(3, $this->moments($event)[0]->daysBefore);
    }

    public function testZeroDaysIsAccepted(): void
    {
        $event = $this->world(on: false);
        $this->saveMoments($event, [['days_before' => 0, 'time' => '08:00']]);

        self::assertSame(0, $this->moments($event)[0]->daysBefore);
    }

    public function testThePointSwitchesOnOnlyWithAPublishedTemplate(): void
    {
        $event = $this->published();
        $this->dueIn($event, 7);
        $draft = wp_insert_post([
            'post_type' => 'kalaka_mail',
            'post_status' => 'draft',
            'post_title' => 'Emlékeztető',
            'post_content' => $this->paragraph('Szia'),
            'meta_input' => ['kalaka_event_id' => $event],
        ], true);
        self::assertIsInt($draft);

        try {
            $this->updateMail([
                'event_id' => $event,
                'mail' => 'payment_reminder',
                'body_id' => $draft,
                'enabled' => true,
            ]);
            self::fail('A draft template cannot switch the point on.');
        } catch (\Kalaka\Foundation\Api\Error\RuleViolation $e) {
            self::assertSame('kalaka_point_template_unpublished', $e->errorCode());
        }
    }

    public function testTheReminderPointSwitchesOnInAnEventWithAccounts(): void
    {
        $event = $this->world(on: false);
        global $wpdb;
        $wpdb->update($wpdb->prefix . 'kalaka_events', ['account_mode' => 'optional'], ['id' => $event]);
        ObjectCache::clear();
        $body = $this->reminderBody($event);

        $this->switchOn($event, 'payment_reminder', $body);
        self::assertTrue($this->settings($event)[5]['enabled']);
    }

    /** Owner ruling 2026-12-14 (R621): a reminder mail goes to the contact and the owner's addresses too. */
    public function testAReminderGoesToBothAddressesInOneCall(): void
    {
        $event = $this->world();
        $key = $this->person($event, '12A3');
        $owner = self::factory()->user->create(['user_email' => 'tulajdonos@example.test', 'role' => 'subscriber']);
        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'kalaka_registrations',
            ['owner_user_id' => $owner],
            ['event_id' => $event, 'code' => $key->code]
        );
        ObjectCache::clear();

        $this->atTime('2026-12-01 07:05:00');
        $this->step();
        self::assertCount(1, $this->reminders());

        $sent = [];
        add_filter('pre_wp_mail', static function (mixed $result, array $atts) use (&$sent): bool {
            $sent[] = $atts;

            return true;
        }, 10, 2);
        try {
            (new \Kalaka\Mail\Sender(fn () => $this->runner, new \Kalaka\Mail\Body\KindComposer()))->send();
        } finally {
            remove_all_filters('pre_wp_mail');
        }

        self::assertCount(1, $sent);
        self::assertSame(['teszt@example.test', 'tulajdonos@example.test'], $sent[0]['to']);
    }

    // --- AC2/AC3: the step sends each row once --------------------------------------------------------

    public function testTheStepSendsOnceAtTheRowsMomentAndNeverAgain(): void
    {
        $event = $this->world();
        $this->person($event, '12A3');

        $this->atTime('2026-12-01 06:05:00');
        $this->step();
        self::assertSame([], $this->reminders());

        $this->atTime('2026-12-01 07:05:00');
        $this->step();
        $sent = $this->reminders();
        self::assertCount(1, $sent);
        self::assertSame(
            ['12A3', 'payment_reminder', 'reminder', 'registration', 'd3t0800', 'pending'],
            [
                $sent[0]['code'],
                $sent[0]['mail'],
                $sent[0]['kind'],
                $sent[0]['cause_type'],
                $sent[0]['cause_key'],
                $sent[0]['status'],
            ]
        );

        // Later runs, a field edit behind the scenes and a direct re-queue of the same pair send no second.
        $this->field($event, '12A3', 'name', 'Más Név');
        $this->step();
        $inserted = $this->exec(new QueueReminders(), [
            'event_id' => $event,
            'sends' => [['code' => '12A3', 'days_before' => 3, 'time' => '08:00']],
        ]);
        self::assertSame(0, $inserted);
        self::assertCount(1, $this->reminders());
    }

    public function testTwoRowsEachSendOnceAsTheirMomentsPass(): void
    {
        $event = $this->world(moments: [
            ['days_before' => 3, 'time' => '08:00'],
            ['days_before' => 1, 'time' => '08:00'],
        ]);
        $key = $this->person($event, '12A3');

        $this->atTime('2026-12-01 07:05:00');
        $this->step();
        self::assertSame(['d3t0800'], array_column($this->reminders(), 'cause_key'));
        self::assertStringContainsString(
            '>3<',
            (new MailRenderer())->render($event, 'payment_reminder', $key, self::now(), reminderDays: 3)->html
        );

        $this->atTime('2026-12-03 07:05:00');
        $this->step();
        self::assertSame(['d3t0800', 'd1t0800'], array_column($this->reminders(), 'cause_key'));
        self::assertStringContainsString(
            '>1<',
            (new MailRenderer())->render($event, 'payment_reminder', $key, self::now(), reminderDays: 1)->html
        );

        $this->step();
        self::assertCount(2, $this->reminders());
    }

    public function testTwoRowsOnOneDayAtDifferentTimesEachSendOnce(): void
    {
        $event = $this->world(moments: [
            ['days_before' => 3, 'time' => '08:00'],
            ['days_before' => 3, 'time' => '18:00'],
        ]);
        $this->person($event, '12A3');

        $this->atTime('2026-12-01 07:05:00');
        $this->step();
        $this->atTime('2026-12-01 17:05:00');
        $this->step();

        self::assertSame(['d3t0800', 'd3t1800'], array_column($this->reminders(), 'cause_key'));
    }

    public function testARowOfTenDaysSendsRightAfterApplying(): void
    {
        // D14: payment due in 7, a row of 10 — its moment is before the registration, so the first run sends.
        $event = $this->world(moments: [['days_before' => 10, 'time' => '08:00']]);
        $this->person($event, '12A3', registeredAt: '2026-11-30 08:00:00');

        $this->atTime('2026-11-30 09:05:00');
        $this->step();

        self::assertSame(['d10t0800'], array_column($this->reminders(), 'cause_key'));
    }

    // --- AC4: the exclusions ---------------------------------------------------------------------------

    public function testNoReminderForWaitlistedWithdrawnOrRemoved(): void
    {
        $event = $this->world();
        $this->person($event, '00A0', status: 'waitlisted');
        $this->person($event, '00B0', status: 'withdrawn');
        $this->person($event, '00A2', status: 'removed');

        $this->atTime('2026-12-01 07:05:00');
        $this->step();

        self::assertSame([], $this->reminders());
    }

    public function testNoReminderForAConfirmedRegistration(): void
    {
        $event = $this->world();
        $key = $this->person($event, '12A3');
        $this->decide($key, ConfirmationRule::KIND, ConfirmationRule::CONFIRMED);

        $this->atTime('2026-12-01 07:05:00');
        $this->step();

        self::assertSame([], $this->reminders());
    }

    public function testNoReminderWhileARequestAwaitsAnAnswer(): void
    {
        $event = $this->world();
        $this->person($event, '12A3', extra: ['support' => 'church']);

        $pending = new ReminderPending(new Registrations(requests: new Requests([new TestRequestSource()])));
        $step = new ReminderStep(
            $this->runner,
            new Events(),
            new \Kalaka\Mail\Api\ActionMailSettings(),
            new ReminderRepository(),
            $pending
        );
        $this->atTime('2026-12-01 07:05:00');
        $step->run();

        self::assertSame([], $this->reminders());
    }

    public function testNoReminderOnceTheDeadlineHasPassed(): void
    {
        $event = $this->world();
        $this->person($event, '12A3', registeredAt: '2026-11-20 08:00:00');

        $this->atTime('2026-12-01 07:05:00');
        $this->step();

        self::assertSame([], $this->reminders());
    }

    public function testNoReminderInAnUnpublishedEvent(): void
    {
        $event = $this->world();
        $this->person($event, '12A3');
        global $wpdb;
        $wpdb->update($wpdb->prefix . 'kalaka_events', ['state' => 'unpublished'], ['id' => $event]);
        ObjectCache::clear();

        $this->atTime('2026-12-01 07:05:00');
        $this->step();

        self::assertSame([], $this->reminders());
    }

    public function testNoReminderWhenThePointIsOffOrItsTemplateIsNotPublished(): void
    {
        $off = $this->world(on: false);
        $this->person($off, '00A0');
        $this->atTime('2026-12-01 07:05:00');
        $this->step();
        self::assertSame([], $this->reminders(), 'Point off.');

        $drafted = $this->world();
        $this->person($drafted, '00B0');
        // The template goes back to draft behind the checks: the run queues nothing for it.
        global $wpdb;
        $body = $this->settings($drafted)[5]['body_id'];
        $wpdb->update($wpdb->posts, ['post_status' => 'draft'], ['ID' => $body]);
        clean_post_cache($body);
        ObjectCache::clear();
        $this->step();
        self::assertSame([], $this->reminders(), 'Template not published.');
    }

    // --- AC5: catch-up -----------------------------------------------------------------------------

    public function testSwitchingOnSendsOnlyTheLatestPassedRow(): void
    {
        $event = $this->world(on: false, moments: [
            ['days_before' => 5, 'time' => '08:00'],
            ['days_before' => 3, 'time' => '08:00'],
            ['days_before' => 1, 'time' => '08:00'],
        ]);
        $this->person($event, '12A3');
        $this->switchOn($event, 'payment_reminder', $this->settings($event)[5]['body_id']);

        $this->atTime('2026-12-02 07:05:00');
        $this->step();

        self::assertSame(['d3t0800'], array_column($this->reminders(), 'cause_key'));
    }

    public function testAddingARowSendsAtTheNextRunToEveryoneAlreadyPastIt(): void
    {
        $event = $this->world();
        $this->person($event, '12A3');
        $this->atTime('2026-12-01 07:05:00');
        $this->step();
        self::assertSame(['d3t0800'], array_column($this->reminders(), 'cause_key'));

        $this->saveMoments($event, [
            ['days_before' => 3, 'time' => '08:00'],
            ['days_before' => 2, 'time' => '08:00'],
        ]);
        $this->atTime('2026-12-02 07:05:00');
        $this->step();

        self::assertSame(['d3t0800', 'd2t0800'], array_column($this->reminders(), 'cause_key'));
    }

    public function testAChangedTimeIsANewPairAndGoesOutAtOnceWhenMovedEarlier(): void
    {
        $event = $this->world(moments: [['days_before' => 3, 'time' => '18:00']]);
        $this->person($event, '12A3');
        $this->atTime('2026-12-01 17:05:00');
        $this->step();
        self::assertSame(['d3t1800'], array_column($this->reminders(), 'cause_key'));

        $this->saveMoments($event, [['days_before' => 3, 'time' => '08:00']]);
        $this->step();

        self::assertSame(['d3t1800', 'd3t0800'], array_column($this->reminders(), 'cause_key'));
    }

    // --- AC6: a failed run loses nothing -------------------------------------------------------------

    public function testAFailedQueueRunLosesNothingAndAnIdleRunWritesNoAudit(): void
    {
        $event = $this->world();
        $this->person($event, '12A3');
        $this->atTime('2026-12-01 07:05:00');

        try {
            $this->exec(new QueueReminders(), [
                'event_id' => $event,
                'sends' => [
                    ['code' => '12A3', 'days_before' => 3, 'time' => '08:00'],
                    ['code' => '12A3', 'days_before' => 3, 'time' => ''],
                ],
            ]);
            self::fail('The bad send should have refused the run.');
        } catch (\Kalaka\Foundation\Api\Error\RuleViolation) {
            // The whole run rolled back.
        }
        self::assertSame([], $this->reminders());

        $this->step();
        self::assertCount(1, $this->reminders(), 'The next run sends what is still due.');

        global $wpdb;
        $audit = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}kalaka_audit_entries");
        $this->step();
        self::assertSame(
            $audit,
            (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}kalaka_audit_entries"),
            'An idle run writes no audit entry.'
        );
    }

    public function testOneEventsFailureDoesNotStopTheOthers(): void
    {
        $broken = $this->world(moments: [['days_before' => 3, 'time' => '08:00']]);
        $this->person($broken, '12A3');
        $healthy = $this->world();
        $this->person($healthy, '12A3');
        // A stored time no calendar can read: judging this event's moments throws.
        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'kalaka_reminders',
            ['moments' => '[{"days_before":3,"time":"x"}]'],
            ['event_id' => $broken]
        );
        ObjectCache::clear();
        $this->atTime('2026-12-01 07:05:00');
        [$log] = $this->captureLog(fn () => $this->step());

        self::assertSame([(string) $healthy], array_column($this->reminders(), 'event_id'));
        self::assertStringContainsString('payment reminders for event ' . $broken, $log);
    }

    // --- AC8: the template's keys ----------------------------------------------------------------------

    public function testTheReminderTemplateReadsTheRegistrationKeysAndItsOwn(): void
    {
        $event = $this->world();
        $key = $this->person($event, '12A3');
        $this->charge($key);

        $html = (new MailRenderer())->render($event, 'payment_reminder', $key, self::now(), reminderDays: 3)->html;
        self::assertStringContainsString('>3<', $html);
        self::assertStringContainsString('2026. december 4.', $html);
        self::assertStringContainsString('12A3', $html);

        $values = new MailValues();
        self::assertArrayNotHasKey(MailValues::REMINDER_DAYS, $values->types($event), 'No other mail declares it.');
        self::assertSame(
            \Kalaka\Forms\Api\ValueType::Number,
            $values->types($event, '', true)[MailValues::REMINDER_DAYS]
        );
        self::assertTrue(
            $values->context($key, self::now())->get(MailValues::REMINDER_DAYS)->isEmpty(),
            'None in every other mail.'
        );
    }

    public function testARegisteredBodyCannotReadTheReminderValue(): void
    {
        $event = $this->world(on: false);
        $body = $this->document(
            $event,
            $this->paragraph('<span data-kalaka-value="reminder.days_before">x</span>'),
            'Regisztrációs'
        );
        $this->updateMail(['event_id' => $event, 'mail' => 'registered', 'body_id' => $body]);

        $refusal = \Kalaka\Mail\Body\BodyCheck::refusal(
            $body,
            $this->paragraph('<span data-kalaka-value="reminder.days_before">x</span>'),
            $event
        );
        self::assertNotNull($refusal);
        self::assertStringContainsString('reminder.days_before', $refusal);
    }

    // --- AC9: the count behind the window ------------------------------------------------------------

    public function testThePendingCountIsTheNumberTheNextRunWouldQueue(): void
    {
        $event = $this->world(on: false);
        $this->person($event, '12A3');
        $this->person($event, '00B0');
        $found = (new Events())->find($event);
        self::assertNotNull($found);
        $now = new \DateTimeImmutable('2026-12-01 07:05:00', new \DateTimeZone('UTC'));
        $pending = new ReminderPending();

        self::assertSame(2, $pending->count($found, $this->moments($event), $now), 'Switching on.');

        $this->switchOn($event, 'payment_reminder', $this->settings($event)[5]['body_id']);
        self::assertSame(
            2,
            $pending->count($found, [new ReminderMoment(5, '08:00')], $now),
            'Saving a new row while on counts the same way.'
        );

        $this->atTime('2026-12-01 07:05:00');
        $this->step();
        self::assertSame(0, $pending->count($found, $this->moments($event), $now), 'Nothing left to queue.');
    }

    public function testThePreviewRouteAnswersTheCountForStoredAndPostedMoments(): void
    {
        $event = $this->world(on: false);
        $this->person($event, '12A3');
        $this->atTime('2026-12-01 07:05:00');
        $this->as($this->admin->userId);

        $stored = $this->rest('POST', '/events/' . $event . '/mail/reminder/preview', []);
        self::assertSame(200, $stored->get_status());
        self::assertSame(['count' => 1], $stored->get_data());

        $posted = $this->rest('POST', '/events/' . $event . '/mail/reminder/preview', [
            'moments' => [['days_before' => 1, 'time' => '08:00']],
        ]);
        self::assertSame(['count' => 0], $posted->get_data(), 'The 1-day row has not passed yet.');

        $bad = $this->rest('POST', '/events/' . $event . '/mail/reminder/preview', ['moments' => []]);
        self::assertSame(422, $bad->get_status());
    }

    // --- helpers ---------------------------------------------------------------------------------------

    /** A published event, payment due in 7 days, the reminder point on with its template (unless `$on` off). */
    private function world(bool $on = true, ?array $moments = null): int
    {
        $event = $this->published();
        $this->dueIn($event, 7);
        $body = $this->reminderBody($event);
        if ($on) {
            $this->switchOn($event, 'payment_reminder', $body);
        }
        if ($moments !== null) {
            $this->saveMoments($event, $moments);
        }

        return $event;
    }

    private function dueIn(int $event, int $days): void
    {
        global $wpdb;
        $wpdb->update($wpdb->prefix . 'kalaka_events', ['payment_due_days' => $days], ['id' => $event]);
        ObjectCache::clear();
    }

    /** The reminder's template: assigned as a draft first, then published (the editor's own flow). */
    private function reminderBody(int $event): int
    {
        $id = wp_insert_post([
            'post_type' => 'kalaka_mail',
            'post_status' => 'draft',
            'post_title' => 'Emlékeztető',
            'post_content' => $this->paragraph(
                '<span data-kalaka-value="reminder.days_before">x</span> '
                . '<span data-kalaka-value="registration.payment_due">y</span> '
                . '<span data-kalaka-value="registration.code">z</span>'
            ),
            'meta_input' => ['kalaka_event_id' => $event],
        ], true);
        self::assertIsInt($id);
        $this->updateMail(['event_id' => $event, 'mail' => 'payment_reminder', 'body_id' => $id]);
        wp_update_post(['ID' => $id, 'post_status' => 'publish'], true);
        clean_post_cache($id);
        self::assertSame('publish', get_post_status($id));

        return $id;
    }

    /** @param array<string, string> $extra extra field values */
    private function person(
        int $event,
        string $code,
        string $registeredAt = self::REGISTERED,
        string $status = 'registered',
        array $extra = [],
    ): RegistrationKey {
        $key = $this->registration($event, $code, values: [
            'name' => 'Teszt Elek',
            'email' => 'teszt@example.test',
            'camps' => '["ff"]',
            ...$extra,
        ], status: $status);
        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'kalaka_registrations',
            ['registered_at' => $registeredAt],
            ['event_id' => $event, 'code' => $code]
        );
        ObjectCache::clear();

        return $key;
    }

    /** A charge line written behind the repositories, so the payment deadline stands. */
    private function charge(RegistrationKey $key): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_ledger_lines', [
            'event_id' => $key->eventId,
            'code' => $key->code,
            'kind' => 'charge',
            'payer' => 'participant',
            'amount' => '60000',
            'currency' => 'HUF',
            'source_type' => 'fee_component',
            'source_event_id' => null,
            'source_key' => 'fixed_price',
            'idempotency_key' => 'reminder-charge',
            'value_date' => null,
            'paid_at' => null,
            'recorded_at' => '2026-11-29 10:00:00',
            'method' => null,
            'correction' => 0,
        ]);
    }

    private function field(int $event, string $code, string $field, string $value): void
    {
        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'kalaka_field_values',
            ['value' => $value],
            ['event_id' => $event, 'code' => $code, 'field_key' => $field]
        );
        ObjectCache::clear();
    }

    private function decide(RegistrationKey $key, string $kind, string $state): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_decisions', [
            'event_id' => $key->eventId,
            'code' => $key->code,
            'kind' => $kind,
            'state' => $state,
            'effective_at' => '2026-11-29 10:00:00.000000',
            'recorded_at' => '2026-11-29 10:00:00.000000',
            'cause_type' => 'test',
            'cause_key' => '1',
            'actor_type' => 'system',
        ]);
    }

    /** @param list<array<string, mixed>> $moments */
    private function saveMoments(int $event, array $moments): void
    {
        $this->exec(new SetReminderMoments(), ['event_id' => $event, 'moments' => $moments]);
    }

    /** @return list<ReminderMoment> */
    private function moments(int $event): array
    {
        return (new ReminderRepository())->momentsOf($event)->moments;
    }

    /** @return list<array<string, mixed>> the event's mail settings rows */
    private function settings(int $event): array
    {
        return (new \Kalaka\Mail\Api\ActionMailSettings())->ofEvent($event)->toArray()['mails'];
    }

    /** @return list<array<string, ?string>> the reminder deliveries, in id order */
    private function reminders(): array
    {
        return array_values(array_filter(
            $this->deliveries(),
            static fn (array $row): bool => $row['mail'] === 'payment_reminder'
        ));
    }

    private function atTime(string $utc): void
    {
        $this->useClock(new TestClock(new \DateTimeImmutable($utc, new \DateTimeZone('UTC'))));
        Runner::publish($this->runner);
    }

    private function step(): void
    {
        (new ReminderStep($this->runner))->run();
    }
}
