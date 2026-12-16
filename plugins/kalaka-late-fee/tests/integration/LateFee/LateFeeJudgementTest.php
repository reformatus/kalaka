<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\LateFee;

use Kalaka\Foundation\Api\Decision\Decisions;
use Kalaka\Ledger\Api\Payer;
use Kalaka\Pricing\Api\ConfirmationRule;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\RegistrationStatus;

/**
 * AC2–AC9, AC11 and AC12: the judgement, its line, its withdrawal by a payment valued before the deadline, the
 * confirmation that follows in the same act, a manual confirmation's exemption, tiers, leaving and restoring, the
 * form's call winning over the caller's, and an event without a late fee staying exactly as before.
 */
final class LateFeeJudgementTest extends LateFeeTestCase
{
    private function lateSetup(): RegistrationKey
    {
        $this->setPrice('20000');
        $this->charge('keses');
        $this->setLateFee('keses');
        $this->dueDays(7);
        $key = $this->register('00A0');
        $this->evaluate($key);

        return $key;
    }

    private function confirmationState(RegistrationKey $key): ?string
    {
        return (new Decisions(rules: $this->rules))->currentOf($key)[ConfirmationRule::KIND]->state ?? null;
    }


    /**
     * D11 with a real deposit (kalaka-deposits is active in this suite): deposit 10 000, late fee 5 000 on the
     * `normal` and `discounted` tiers, payment due 7 days. The threshold branch is the judgement's own: without
     * the deadline cutoff, the discounted case below would read on time.
     */
    public function testWithADepositTheThresholdDecidesOnTimeLateAndExempt(): void
    {
        $this->declareField('price_tier', 'kalaka/choice-field', null, 8);
        $this->setPrice('20000');
        $this->charge('keses');
        $this->runner->run(
            new \Kalaka\Deposits\SetDeposit(),
            ['event_id' => $this->event, 'amount' => '10000'],
            new \Kalaka\Foundation\Api\Actor\CliActor(null)
        );
        $this->setLateFee('keses', ['normal', 'discounted']);
        $this->dueDays(7);

        $normal = $this->register('00A0');
        $this->writeValue($normal, 'price_tier', 'normal');
        $this->payOn($normal, '6000', '2026-12-01');
        $this->payOn($normal, '4000', '2026-12-02', 'congregation');

        $discounted = $this->register('00B0');
        $this->writeValue($discounted, 'price_tier', 'discounted');
        $this->payOn($discounted, '5000', '2026-12-01');
        $this->payOn($discounted, '5000', '2026-12-09');

        $staff = $this->register('00A2');
        $this->writeValue($staff, 'price_tier', 'staff');

        $this->moveTo('2026-12-10 09:00:00');
        $this->evaluate($normal);
        $this->evaluate($discounted);
        $this->evaluate($staff);

        self::assertSame(
            'on_time',
            $this->lateState($normal),
            'All payers together reach the deposit before the due.'
        );
        self::assertSame([], $this->lateLines($normal));
        self::assertSame(
            'late',
            $this->lateState($discounted),
            'The deposit is reached only with a payment valued after the due.'
        );
        self::assertSame(
            ['late_fee:keses participant 5000 charge:late_fee:keses:participant:1'],
            $this->lateLines($discounted)
        );
        self::assertSame('exempt', $this->lateState($staff), 'A tier the setting does not list is exempt.');
        self::assertSame([], $this->lateLines($staff));
    }

    public function testTheDeadlinePassingRecordsLateAndWritesOneLine(): void
    {
        $this->setPrice('20000');
        $this->charge('keses');
        $this->setLateFee('keses');
        $this->dueDays(7);
        $key = $this->register('00A0');
        $this->evaluate($key);
        self::assertSame(['open 2026-12-07 23:00:00'], $this->lateRecords($key));

        $this->moveTo('2026-12-08 09:00:00');
        $this->evaluate($key);

        self::assertSame('late', $this->lateState($key));
        self::assertSame(
            ['late_fee:keses participant 5000 charge:late_fee:keses:participant:1'],
            $this->lateLines($key)
        );
        self::assertSame('25000', $this->balance($key));
    }

    public function testEnoughMoneyValuedBeforeTheDeadlineIsOnTimeAndStaysSoWhenTheFeeGrows(): void
    {
        $this->setPrice('20000');
        $this->charge('keses');
        $this->setLateFee('keses');
        $this->dueDays(7);
        $key = $this->register('00A0');
        $this->payOn($key, '20000', '2026-12-01');
        $this->moveTo('2026-12-08 09:00:00');
        $this->evaluate($key);
        self::assertSame('on_time', $this->lateState($key));

        $this->declareField('extra', 'kalaka/consent-field', null, 7);
        $this->applyCharges([
            self::item('keses', 'Késedelmi díj', '5000'),
            self::item('extra', 'Extra', '3000'),
        ]);
        $this->writeValue($key, 'extra', '1');
        $this->evaluate($key);

        self::assertSame('on_time', $this->lateState($key));
        self::assertSame('3000', $this->balance($key), 'The new charge is owed.');
        self::assertSame(
            ['extras:extra participant 3000 charge:extras:extra:participant:1'],
            $this->extrasLines($key)
        );
        self::assertSame([], $this->lateLines($key));
    }


    public function testAPaidLateFeeStaysAsAnOverpaymentAfterAManualConfirmation(): void
    {
        $key = $this->lateSetup();
        $this->moveTo('2026-12-10 09:00:00');
        $this->evaluate($key);
        self::assertSame('late', $this->lateState($key));

        $this->payOn($key, '5000', '2026-12-09');
        $this->evaluate($key);
        self::assertSame('late', $this->lateState($key));

        $this->setFlag($key);
        self::assertSame('exempt', $this->lateState($key));
        self::assertSame('15000', $this->balance($key), 'The paid late fee stays as an overpayment.');
        self::assertSame('confirmed', $this->confirmationState($key));
    }

    public function testAConfirmationEffectiveBeforeTheDeadlineIsOnTime(): void
    {
        $this->setPrice('20000');
        $this->charge('keses');
        $this->setLateFee('keses');
        $this->dueDays(7);
        $key = $this->register('00A0');
        $this->payOn($key, '20000', '2026-12-01');
        $this->evaluate($key);
        self::assertSame('confirmed', $this->confirmationState($key));

        $this->moveTo('2026-12-08 09:00:00');
        $this->evaluate($key);

        self::assertSame('on_time', $this->lateState($key));
        self::assertSame([], $this->lateLines($key));
    }

    public function testAPaymentValuedBeforeTheDeadlineRecordedAfterLateReversesTheLineAndConfirms(): void
    {
        $key = $this->lateSetup();
        $this->moveTo('2026-12-10 09:00:00');
        $this->evaluate($key);
        self::assertSame('late', $this->lateState($key));

        $this->payOn($key, '20000', '2026-12-01');
        $this->evaluate($key);

        self::assertSame('on_time', $this->lateState($key));
        self::assertSame('0', $this->balance($key));
        self::assertSame('confirmed', $this->confirmationState($key), 'Confirmation is decided in the same act.');
    }

    public function testAPaymentAfterTheDeadlineLeavesTheFeeAndConfirmationNeedsTheFeeToo(): void
    {
        $key = $this->lateSetup();
        $this->moveTo('2026-12-10 09:00:00');
        $this->evaluate($key);

        $this->payOn($key, '20000', '2026-12-09');
        $this->evaluate($key);

        self::assertSame('late', $this->lateState($key));
        self::assertSame('5000', $this->balance($key));
        self::assertSame(
            'unconfirmed',
            $this->confirmationState($key),
            'Confirmation needs everything owed, the late fee included.'
        );

        $this->payOn($key, '5000', '2026-12-09');
        $this->evaluate($key);

        self::assertSame('confirmed', $this->confirmationState($key));
    }

    public function testATwentyThousandTransferValuedBeforeTheDeadlineWithdrawsTheFeeWithoutADeposit(): void
    {
        $key = $this->lateSetup();
        $this->moveTo('2026-12-10 09:00:00');
        $this->evaluate($key);
        self::assertSame('late', $this->lateState($key));

        $this->payOn($key, '20000', '2026-12-01');
        $this->evaluate($key);

        self::assertSame('on_time', $this->lateState($key));
        self::assertSame('0', $this->balance($key));
    }

    public function testAManualConfirmationAfterLateExemptsItAndItsRemovalBringsItBack(): void
    {
        $key = $this->lateSetup();
        $this->moveTo('2026-12-10 09:00:00');
        $this->evaluate($key);
        self::assertSame('late', $this->lateState($key));

        $this->setFlag($key);
        self::assertSame('exempt', $this->lateState($key));
        self::assertSame('20000', $this->balance($key));
        self::assertSame('confirmed', $this->confirmationState($key));
        self::assertSame([], $this->evaluationFailureRules($key));

        $this->unconfirm($key);
        self::assertSame('late', $this->lateState($key));
        self::assertSame('25000', $this->balance($key));
    }


    public function testAnExemptionBegunBeforeTheDueReadsExemptAtOnce(): void
    {
        $key = $this->lateSetup();
        $this->evaluate($key);
        self::assertSame('open', $this->lateState($key));

        $this->setFlag($key);
        self::assertSame('exempt', $this->lateState($key), 'Exempt from the start, not only at the due.');
    }

    public function testUnconfirmingAManualConfirmationBeforeTheDueReturnsLateInTheSameAct(): void
    {
        $key = $this->lateSetup();
        $this->evaluate($key);
        $this->setFlag($key);
        self::assertSame('exempt', $this->lateState($key));

        $this->moveTo('2026-12-10 09:00:00');
        $this->evaluate($key);
        self::assertSame('exempt', $this->lateState($key));

        $this->unconfirm($key);
        self::assertSame('late', $this->lateState($key), 'The stale manual confirmation does not count as on time.');
        self::assertSame(
            ['late_fee:keses participant 5000 charge:late_fee:keses:participant:1'],
            $this->lateLines($key),
            'The charge line appears in the unconfirm act.'
        );
    }

    public function testThePreviewDoesNotCountARevokedManualConfirmationAsOnTime(): void
    {
        global $wpdb;
        $key = $this->lateSetup();
        $this->evaluate($key);
        $this->setFlag($key);
        $this->moveTo('2026-12-10 09:00:00');
        // The flag is revoked (as the unconfirm act leaves it) but the confirmed record caused by it stands.
        $wpdb->update($wpdb->prefix . 'kalaka_manual_confirmations', [
            'revoked_at' => '2026-12-10 08:00:00.000000',
        ], ['event_id' => $this->event, 'code' => '00A0']);
        \Kalaka\Foundation\ObjectCache::clear();

        $rows = $this->settings->preview(
            $this->event,
            new \Kalaka\Pricing\Api\ProposedMoneySettings(components: [
                $this->lateFee->propose($this->event, ['charge' => 'keses']),
            ]),
            new \Kalaka\Foundation\Api\Actor\CliActor(null)
        );
        $row = $rows[0];
        self::assertSame('20000', \Kalaka\Pricing\Api\PlainAmount::of($row->before['participant'] ?? $this->huf('0')));
        self::assertSame('25000', \Kalaka\Pricing\Api\PlainAmount::of($row->after['participant'] ?? $this->huf('0')));
    }

    public function testAManualConfirmationBeforeTheDeadlineNeverCharges(): void
    {
        $this->setPrice('20000');
        $this->charge('keses');
        $this->setLateFee('keses');
        $this->dueDays(7);
        $key = $this->register('00A0');
        $this->evaluate($key);
        $this->setFlag($key);

        $this->moveTo('2026-12-08 09:00:00');
        $this->evaluate($key);

        self::assertSame('exempt', $this->lateState($key));
        self::assertSame([], $this->lateLines($key));
    }

    public function testAnUnlistedTierIsExemptAndChangingTheTierReversesAndRestoresTheLine(): void
    {
        $this->declareField('price_tier', 'kalaka/choice-field', null, 5);
        $this->setPrice('20000');
        $this->charge('keses');
        $this->setLateFee('keses', ['normal']);
        $this->dueDays(7);
        $key = $this->register('00A0');
        $this->writeValue($key, 'price_tier', 'student');
        $this->evaluate($key);
        self::assertSame('exempt', $this->lateState($key));
        self::assertSame([], $this->lateLines($key));

        $this->moveTo('2026-12-08 09:00:00');
        $this->evaluate($key);
        $this->writeValue($key, 'price_tier', 'normal');
        $this->evaluate($key);
        self::assertSame('late', $this->lateState($key));
        self::assertSame('25000', $this->balance($key));

        $this->writeValue($key, 'price_tier', 'student');
        $this->evaluate($key);
        self::assertSame('exempt', $this->lateState($key));
        self::assertSame('20000', $this->balance($key));
    }

    public function testWaitlistedIsNotJudgedLeavingClosesItAndARestoreJudgesAtTheNewDeadline(): void
    {
        $this->setPrice('20000');
        $this->charge('keses');
        $this->setLateFee('keses');
        $this->dueDays(7);
        $waitlisted = $this->register('00A0', RegistrationStatus::Waitlisted);
        $this->evaluate($waitlisted);
        self::assertNull($this->lateState($waitlisted));
        self::assertSame([], $this->lateLines($waitlisted));

        $key = $this->register('00B0');
        $this->evaluate($key);
        $this->moveTo('2026-12-08 09:00:00');
        $this->evaluate($key);
        self::assertSame('late', $this->lateState($key));

        $this->setStatus($key, RegistrationStatus::Withdrawn);
        $this->evaluate($key);
        self::assertSame('open', $this->lateState($key));
        self::assertSame('0', $this->balance($key));

        $this->moveTo('2026-12-23 09:00:00');
        $this->setStatus($key, RegistrationStatus::Registered, '2026-12-15 09:00:00');
        $this->evaluate($key);
        self::assertSame('late', $this->lateState($key), 'A restore is judged afresh at its new deadline.');
        self::assertSame('25000', $this->balance($key));
    }

    public function testARegistrationAwaitingAnAnswerIsNotJudged(): void
    {
        $with = clone \Kalaka\Foundation\Api\Module\Contributions::current();
        $with->requestSource(new \Kalaka\Tests\Integration\Registrations\TestRequestSource());
        \Kalaka\Foundation\Api\Module\Contributions::record($with);

        $this->setPrice('20000');
        $this->charge('keses');
        $this->setLateFee('keses');
        $this->dueDays(7);
        $key = $this->register('00A0');
        $this->writeValue($key, 'support', 'church');
        $this->moveTo('2026-12-10 09:00:00');
        $this->evaluate($key);

        self::assertSame('open', $this->lateState($key), 'An awaiting registration is not judged.');
        self::assertSame([], $this->lateLines($key));
    }

    /**
     * The take-back half of D19 (#419): a registration judged late, its line written, is not judged while a
     * request awaits an answer — the next evaluation goes back to `open` and the materializer reverses the
     * late-fee line, so the balance is the fee alone again. The never-judged half is
     * `testARegistrationAwaitingAnAnswerIsNotJudged` above.
     */
    public function testARequestAwaitingAnAnswerTakesBackALateFeeItHad(): void
    {
        $with = clone \Kalaka\Foundation\Api\Module\Contributions::current();
        $with->requestSource(new \Kalaka\Tests\Integration\Registrations\TestRequestSource());
        \Kalaka\Foundation\Api\Module\Contributions::record($with);

        $key = $this->lateSetup();
        self::assertSame('open', $this->lateState($key));

        $this->moveTo('2026-12-08 09:00:00');
        $this->evaluate($key);
        self::assertSame('late', $this->lateState($key));
        self::assertSame(
            ['late_fee:keses participant 5000 charge:late_fee:keses:participant:1'],
            $this->lateLines($key)
        );
        self::assertSame('25000', $this->balance($key));

        // A request now awaits an answer: no payment due, not judged, and the fee it had goes with the
        // judgement back to `open` — its line reversed in the same evaluation.
        $this->writeValue($key, 'support', 'church');
        $this->evaluate($key);

        self::assertSame('open', $this->lateState($key));
        self::assertSame(
            [
                'late_fee:keses participant 5000 charge:late_fee:keses:participant:1',
                'late_fee:keses participant -5000 charge:late_fee:keses:participant:2',
            ],
            $this->lateLines($key)
        );
        self::assertSame('20000', $this->balance($key), 'The late fee is taken back; the fee alone remains.');
    }

    public function testATickedFormFieldKeepsTheChargeOnTheExtrasLineAndTheCallerAddsNothing(): void
    {
        $this->declareField('keses', 'kalaka/consent-field', null, 6);
        $this->setPrice('20000');
        $this->charge('keses');
        $this->setLateFee('keses');
        $this->dueDays(7);
        $key = $this->register('00A0');
        $this->writeValue($key, 'keses', '1');
        $this->evaluate($key);
        $this->moveTo('2026-12-08 09:00:00');
        $this->evaluate($key);

        self::assertSame('late', $this->lateState($key));
        self::assertSame([], $this->lateLines($key));
        self::assertSame(
            ['extras:keses participant 5000 charge:extras:keses:participant:1'],
            $this->extrasLines($key)
        );
        self::assertSame('25000', $this->balance($key), 'The charge is counted once.');
    }

    public function testAnEventWithoutALateFeeGetsNoRecordColumnOrLineAndItsAmountsStay(): void
    {
        $this->setPrice('20000');
        $this->charge('extra', '3000', 'Extra');
        $this->dueDays(7);
        $key = $this->register('00A0');
        $this->moveTo('2026-12-08 09:00:00');
        $this->evaluate($key);

        self::assertNull($this->lateState($key));
        self::assertSame([], $this->lateLines($key));
        self::assertSame([], $this->extrasLines($key));
        self::assertSame('20000', $this->balance($key));
        self::assertSame(
            [],
            (new Decisions(rules: $this->rules))->currentOf($key)['late_fee'] ?? [],
            'No judgement, no state.'
        );
    }

    /** @return list<string> the "evaluation failed" rules of the registration, if any */
    private function evaluationFailureRules(RegistrationKey $key): array
    {
        global $wpdb;
        $rules = $wpdb->get_col($wpdb->prepare(
            'SELECT rule FROM %i WHERE event_id = %d AND code = %s',
            $wpdb->prefix . 'kalaka_evaluation_failures',
            $key->eventId,
            $key->code
        ));
        self::assertIsArray($rules);

        return array_map('strval', $rules);
    }
}
