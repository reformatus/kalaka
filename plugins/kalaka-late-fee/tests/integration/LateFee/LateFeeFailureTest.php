<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\LateFee;

use Kalaka\Foundation\Api\Actor\SystemActor;
use Kalaka\Foundation\Api\Error\SystemFailure;
use Kalaka\Foundation\Api\Evaluation\EvaluationFailures;
use Kalaka\Foundation\Api\Evaluation\Evaluations;
use Kalaka\Foundation\Evaluation\RuleFailed;
use Kalaka\Pricing\Api\Materializer;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Tests\Integration\Pricing\FailingComponent;

/**
 * The judgement composes before money, but its failure must stay the money phase's: a blocked or failing fee
 * component is reported and flagged as `money/<id>`, exactly as on an event without a late fee, never as
 * `decisions/late_fee`.
 */
final class LateFeeFailureTest extends LateFeeTestCase
{
    private function assertMoneyFailure(RegistrationKey $key, string $rule): void
    {
        try {
            (new Evaluations($this->runner))->evaluate($key, new SystemActor());
            self::fail('The evaluation should have failed.');
        } catch (SystemFailure $failure) {
            $previous = $failure->getPrevious();
            while ($previous !== null && ! $previous instanceof RuleFailed) {
                $previous = $previous->getPrevious();
            }
            self::assertInstanceOf(RuleFailed::class, $previous);
            self::assertSame($rule, $previous->getMessage());
        }
        self::assertSame($rule, (new EvaluationFailures())->ruleOf($key));
    }

    public function testAFailingComponentFailsAndFlagsTheMoneyPhaseWithAndWithoutALateFee(): void
    {
        $flaky = new FailingComponent('00A0');
        $this->useComponents($flaky);
        $this->setPrice('20000');
        $this->charge('keses');
        $this->dueDays(7);
        $key = $this->register('00A0');

        $flaky->failing = true;
        $this->moveTo('2026-12-08 09:00:00');
        $this->assertMoneyFailure($key, 'money/flaky');

        $flaky->failing = false;
        $this->evaluate($key);
        $this->setLateFee('keses');
        $flaky->failing = true;
        $this->moveTo('2026-12-09 09:00:00');
        $this->assertMoneyFailure($key, 'money/flaky');
    }

    public function testABlockedComponentFailsAndFlagsTheMoneyPhaseNotTheJudgement(): void
    {
        global $wpdb;
        $this->setPrice('20000');
        $this->charge('keses');
        $this->setLateFee('keses');
        $this->dueDays(7);
        $key = $this->register('00A0');
        $wpdb->insert($wpdb->prefix . 'kalaka_ledger_lines', [
            'event_id' => $this->event,
            'code' => '00A0',
            'kind' => 'charge',
            'payer' => 'participant',
            'amount' => '1000',
            'currency' => 'HUF',
            'source_type' => Materializer::SOURCE,
            'source_event_id' => null,
            'source_key' => 'support',
            'idempotency_key' => 'charge:support:participant:1',
            'recorded_at' => '2026-11-30 08:00:00.000000',
        ]);
        $this->moveTo('2026-12-08 09:00:00');

        $this->assertMoneyFailure($key, 'money/support');
    }
}
