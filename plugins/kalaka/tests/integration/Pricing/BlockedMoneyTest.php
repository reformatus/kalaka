<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Pricing;

use Kalaka\Events\EventRecord;
use Kalaka\Events\EventRepository;
use Kalaka\Foundation\Api\Actor\CliActor;
use Kalaka\Foundation\Api\Actor\SystemActor;
use Kalaka\Foundation\Api\Error\SystemFailure;
use Kalaka\Foundation\Api\Money\Currency;
use Kalaka\Foundation\Api\UseCase\Context;
use Kalaka\Ledger\Api\LineKind;
use Kalaka\Foundation\Api\Module\Contributions;
use Kalaka\Pricing\Api\BlockedMoney;
use Kalaka\Pricing\Api\Materializer;
use Kalaka\Foundation\Evaluation\EvaluationFailureRepository;
use Kalaka\Foundation\Evaluation\EvaluationFailureQuery;
use Kalaka\Foundation\Periodic\PeriodicRun;
use Kalaka\Foundation\Periodic\TimeRules;
use Kalaka\Pricing\Api\FeeComponentFailed;
use Kalaka\Pricing\Api\ProposedMoneySettings;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\RegistrationStatus;
use Kalaka\Tests\Integration\Foundation\Periodic\SpyTimeRule;
use Kalaka\Tests\Integration\Foundation\TestClock;

/**
 * A missing fee component blocks its event's money (money.md, "Materializer"): every act on a registration of
 * the event is refused and writes nothing, the periodic run flags it and goes on, and the composition's previews
 * (the staff dialogs, the money settings, the draft) say they cannot say. Nothing is stored: the state is read
 * from the ledger and the registered components.
 */
final class BlockedMoneyTest extends PricingTestCase
{
    /**
     * The composed example: price 10 000, support 2 000, the congregation pays the rest (8 000). Both components
     * registered write their lines.
     */
    private function composedExample(): RegistrationKey
    {
        $this->useComponents(new SupportComponent('2000'), new ShareComponent('8000'));
        $this->setPrice('10000');

        return $this->register('00A0');
    }

    /** The event's money blocked by a missing component: `support`'s lines stay, `share` is still registered. */
    private function dropSupport(): void
    {
        $this->useComponents(new ShareComponent('8000'));
    }

    public function testAnActOnAnyRegistrationOfABlockedEventIsRefusedAndWritesNothing(): void
    {
        $anna = $this->composedExample();
        $charges = $this->charges($anna);
        $participant = $this->balance($anna);
        $congregation = $this->balance($anna, 'congregation');
        $lines = $this->lineCount();

        $this->dropSupport();

        // A status change on the registration that carries the missing component's line: refused, nothing moved.
        try {
            $this->setStatus($anna, RegistrationStatus::Withdrawn);
            self::fail('The status change was written.');
        } catch (SystemFailure $failure) {
            self::assertSame('money/support', $failure->getPrevious()?->getMessage());
        }
        self::assertSame($charges, $this->charges($anna));
        self::assertSame($participant, $this->balance($anna));
        self::assertSame($congregation, $this->balance($anna, 'congregation'));
        self::assertSame($lines, $this->lineCount());

        // A registration that never had a line of the missing component is refused too (a new submit).
        try {
            $this->register('00A2');
            self::fail('The new registration was written.');
        } catch (SystemFailure $failure) {
            self::assertSame('money/support', $failure->getPrevious()?->getMessage());
        }
        self::assertSame(1, $this->registrationCount());
        self::assertSame($lines, $this->lineCount());

        // A payment recorded by hand on the blocked event is refused too and writes no line.
        try {
            $this->pay($anna, '1000');
            self::fail('The payment was written.');
        } catch (SystemFailure $failure) {
            self::assertSame('money/support', $failure->getPrevious()?->getMessage());
        }
        self::assertSame($lines, $this->lineCount());
    }

    public function testAnotherEventsRegistrationsAreUnaffected(): void
    {
        // The other event's registration is written while only core's components compose, so it has no line of
        // the component this test unregisters.
        $other = $this->otherEvent();
        $bela = new RegistrationKey($other, '00B0');
        $this->insertRegistration($this->newRegistration($other, '00B0'));
        $this->composedExample();

        $this->dropSupport();
        self::assertSame([], $this->charges($bela));

        // Touching the other event's registration succeeds and writes nothing (it has no price).
        $this->inRun(static fn (array $input, Context $context) => $context->markTouched($bela));
        self::assertSame([], $this->charges($bela));
    }

    public function testTheCompositionFailsOnABlockedEventAlsoForAStatusPreview(): void
    {
        $anna = $this->composedExample();
        $this->dropSupport();

        try {
            (new \Kalaka\Pricing\Api\FeeComposition(
                new \Kalaka\Pricing\CoreFeeComponents([new ShareComponent('8000')])
            ))->of(
                $anna,
                $this->utc($this->now),
                RegistrationStatus::Withdrawn
            );
            self::fail('The composition answered.');
        } catch (FeeComponentFailed $failed) {
            self::assertSame('support', $failed->componentId);
        }
    }

    public function testThePeriodicRunFlagsTheBlockedRegistrationAndMovesOn(): void
    {
        // The other event's registration has no line of the component that goes missing.
        $other = $this->otherEvent();
        $bela = new RegistrationKey($other, '00B0');
        $this->insertRegistration($this->newRegistration($other, '00B0'));
        $anna = $this->composedExample();
        $this->publish($this->event);
        $this->publish($other);
        $charges = $this->charges($anna);
        $lines = $this->lineCount();

        $this->dropSupport();
        $eventId = $this->event;
        $rules = new TimeRules();
        $rules->add(new SpyTimeRule(
            static fn (\Kalaka\Foundation\Api\Periodic\TimeRuleInput $input): array => [
                new RegistrationKey($input->event->id, $input->event->id === $eventId ? '00A0' : '00B0'),
            ]
        ));
        $run = new PeriodicRun(
            new TestClock($this->utc($this->now)),
            new \Kalaka\Foundation\Evaluation\PeriodicEvaluation($this->runner),
            $rules,
            new \Kalaka\Events\Api\Events(),
            new EvaluationFailureQuery()
        );

        $report = $run->run();

        self::assertNotNull($report);
        self::assertSame([1, 1], [$report->evaluated, $report->failed]);
        self::assertSame($charges, $this->charges($anna));
        self::assertSame($lines, $this->lineCount());
        self::assertSame('money/support', (new EvaluationFailureRepository())->find($anna)?->rule);
        // The other event's registration was evaluated and carries no flag.
        self::assertNull((new EvaluationFailureRepository())->find($bela));
    }

    public function testOnceTheComponentIsRegisteredAgainTheActSucceedsAndTheFlagClears(): void
    {
        $anna = $this->composedExample();
        $charges = $this->charges($anna);
        $this->dropSupport();

        $failures = new EvaluationFailureRepository();
        try {
            (new \Kalaka\Foundation\Api\Evaluation\Evaluations($this->runner))
                ->evaluate($anna, new SystemActor());
            self::fail('The evaluation succeeded.');
        } catch (SystemFailure) {
            self::assertSame('money/support', $failures->find($anna)?->rule);
        }

        // Registered again: the next evaluation composes the same amounts, clears the flag and writes no
        // correction line.
        $this->useComponents(new SupportComponent('2000'), new ShareComponent('8000'));
        (new \Kalaka\Foundation\Api\Evaluation\Evaluations($this->runner))->evaluate($anna, new SystemActor());

        self::assertNull($failures->find($anna));
        self::assertSame($charges, $this->charges($anna));
        self::assertSame('0', $this->balance($anna));
    }

    public function testTheLateFeesLinesBlockWithThePluginOffAndNothingBlocksWithoutThem(): void
    {
        // AC14: the plugin off means `late_fee` is no registered component; its lines are the same `charge`
        // lines any component writes, named by the caller's id. The line is seeded behind the repository so no
        // evaluation runs while the component is missing.
        global $wpdb;
        $anna = $this->register('00A0');
        Contributions::record(new Contributions());
        self::assertSame([], (new BlockedMoney())->missingComponents($this->event));

        $wpdb->insert($wpdb->prefix . 'kalaka_ledger_lines', [
            'event_id' => $this->event,
            'code' => '00A0',
            'kind' => LineKind::Charge->value,
            'payer' => 'participant',
            'amount' => '5000',
            'currency' => 'HUF',
            'source_type' => Materializer::SOURCE,
            'source_event_id' => null,
            'source_key' => 'late_fee:keses',
            'idempotency_key' => 'charge:late_fee:keses:participant:1',
            'recorded_at' => '2026-11-30 08:00:00.000000',
        ]);

        self::assertSame(['late_fee'], (new BlockedMoney())->missingComponents($this->event));
        self::assertSame(
            ['late_fee:keses participant 5000 charge:late_fee:keses:participant:1'],
            $this->charges($anna)
        );
    }

    public function testMoneySwitchedOffBeforeTheComponentGoesBlocksNothing(): void
    {
        $anna = $this->composedExample();

        // The settings apply switches support's money off (all its amounts zero) while it is still registered.
        $this->useComponents(new SupportComponent('0'), new ShareComponent('8000'));
        $report = $this->settings->apply($this->event, new ProposedMoneySettings(), new CliActor(null));
        self::assertSame([], $report->failed());

        // Now the component goes: no non-zero line of it stays, so the event is not blocked.
        $charges = $this->charges($anna);
        $this->useComponents(new ShareComponent('8000'));
        $this->inRun(static fn (array $input, Context $context) => $context->markTouched($anna));
        self::assertSame($charges, $this->charges($anna));
        self::assertNull((new EvaluationFailureRepository())->find($anna));
    }

    public function testMoneySettingsAreRefusedWhileBlockedAndNothingIsSaved(): void
    {
        $anna = $this->composedExample();
        $this->dropSupport();
        $charge = $this->huf('11000');
        $lines = $this->lineCount();

        try {
            $this->settings->preview($this->event, new ProposedMoneySettings($charge), new CliActor(null));
            self::fail('The preview answered.');
        } catch (SystemFailure $failure) {
            self::assertStringContainsString('support', $failure->getMessage());
        }
        try {
            $this->settings->apply($this->event, new ProposedMoneySettings($charge), new CliActor(null));
            self::fail('The apply ran.');
        } catch (SystemFailure $failure) {
            self::assertStringContainsString('support', $failure->getMessage());
        }

        self::assertSame('10000', $this->plainPrice());
        self::assertSame($lines, $this->lineCount());
        self::assertNull((new EvaluationFailureRepository())->find($anna));
    }

    public function testAnEvaluationWithEveryComponentRegisteredWritesNoLineAndSetsNoFlag(): void
    {
        $this->useComponents(new SupportComponent('2000'), new ShareComponent('8000'));
        $this->setPrice('10000');
        $anna = $this->register('00A0');
        $charges = $this->charges($anna);
        $lines = $this->lineCount();

        $this->inRun(static fn (array $input, Context $context) => $context->markTouched($anna));

        self::assertSame($charges, $this->charges($anna));
        self::assertSame($lines, $this->lineCount());
        self::assertNull((new EvaluationFailureRepository())->find($anna));
    }

    private function otherEvent(): int
    {
        $stored = $this->inRun(
            fn (array $input, Context $context): EventRecord => (new EventRepository())->upsert(
                new EventRecord('Másik tábor', currency: Currency::HUF),
                $context
            )
        );
        self::assertInstanceOf(EventRecord::class, $stored);

        return $stored->id;
    }

    private function publish(int $eventId): void
    {
        global $wpdb;
        $wpdb->update($wpdb->prefix . 'kalaka_events', ['state' => 'published'], ['id' => $eventId]);
        \Kalaka\Foundation\ObjectCache::clear();
    }

    private function plainPrice(): string
    {
        return rtrim(rtrim((string) $this->settings->fixedPrice($this->event)?->amount(), '0'), '.');
    }
}
