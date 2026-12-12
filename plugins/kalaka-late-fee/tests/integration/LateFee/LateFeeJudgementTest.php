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

        $this->charge('extra', '3000', 'Extra');
        $this->evaluate($key);

        self::assertSame('on_time', $this->lateState($key));
        self::assertSame([], $this->lateLines($key));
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
