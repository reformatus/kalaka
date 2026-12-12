<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Share;

use Kalaka\Aid\Api\Aid;
use Kalaka\Extras\Api\Extras;
use Kalaka\Foundation\Api\Actor\CliActor;
use Kalaka\Foundation\Api\Actor\UserActor;
use Kalaka\Foundation\Api\Error\RuleViolation;
use Kalaka\Forms\Api\Forms;
use Kalaka\Forms\PricePreviewMarkup;
use Kalaka\Ledger\Api\PayerKinds;
use Kalaka\Pricing\Api\DraftFee;
use Kalaka\Pricing\Api\PlainAmount;
use Kalaka\Pricing\Api\ProposedMoneySettings;
use Kalaka\Pricing\CoreFeeComponents;
use Kalaka\Pricing\SetManualConfirmation;
use Kalaka\Registrations\Answer\AnswerRequest;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Share\ShareComponent;

/**
 * A charge's fixed payer beside the congregation share (money.md, "Core money scope", "Congregation share"):
 * a congregation charge is outside the share's base and pool, a participant charge stays theirs, one file may
 * switch the share and set a payer together, and both payers' parts count for confirmation.
 */
final class ExtrasPayerShareTest extends ShareTestCase
{
    private const NBSP = "\u{00A0}";

    /** @return array<string, mixed> */
    private static function charge(
        string $key,
        string $label,
        string $amount,
        bool $shareable = false,
        ?string $payer = null,
    ): array {
        return ['key' => $key, 'label' => $label, 'amount' => $amount, 'shareable' => $shareable]
            + ($payer === null ? [] : ['payer' => $payer]);
    }

    /** @param list<array<string, mixed>> $charges */
    private function applyExtras(array $charges): void
    {
        $report = $this->settings->apply(
            $this->event,
            new ProposedMoneySettings(components: [(new Extras())->propose($this->event, $charges)]),
            new CliActor(null)
        );
        self::assertSame([], $report->failed());
    }

    /** @param list<\Kalaka\Pricing\Api\ProposedComponentSettings> $components */
    private function applyTogether(array $components): void
    {
        $report = $this->settings->apply(
            $this->event,
            new ProposedMoneySettings(components: $components),
            new CliActor(null)
        );
        self::assertSame([], $report->failed());
    }

    public function testAChosenCongregationChargeIsTheCongregationsOwnLineInEveryModeAndOutsideTheShare(): void
    {
        $this->applyShare();
        $this->applyExtras([self::charge('emp_gyulekezet', 'ÉMP gyülekezet', '20000', payer: 'congregation')]);

        $codes = ['none' => ['00A0', '00A8'], 'shared' => ['00A2', '01A1'], 'full' => ['00A5', '01A3']];
        foreach ($codes as $mode => [$withCode, $withoutCode]) {
            $amount = $mode === 'shared' ? '20000' : null;
            $with = $this->registerSharing($withCode, $mode, $amount);
            $without = $this->registerSharing($withoutCode, $mode, $amount);
            $this->writeValue($with, 'emp_gyulekezet', '1');

            // The share pair is the same as without the charge: the congregation charge never enters its base.
            self::assertSame($this->shareLines($without), $this->shareLines($with), $mode);
            self::assertSame(
                $this->balance($without),
                $this->balance($with),
                'The participant owes nothing for the congregation charge.'
            );
            self::assertSame(
                self::sum($this->balance($without, 'congregation'), '20000'),
                $this->balance($with, 'congregation'),
                $mode
            );

            $line = $this->lineOf($with, 'extras:emp_gyulekezet');
            self::assertSame(['extras:emp_gyulekezet', 'congregation', '20000'], $line);
        }
    }

    public function testAParticipantNonShareableChargeStaysTheParticipantsAtAFullShare(): void
    {
        $this->setPrice('44500');
        $this->applyOffers([self::offer('seg1', '8000')]);
        $this->applyShare();
        $this->applyExtras([self::charge('ebed', 'Ebéd', '3500')]);

        $key = $this->registerSharing('00A0', 'full');
        $this->writeValue($key, 'ebed', '1');
        $this->writeValue($key, 'seg1', '1');

        self::assertSame(['congregation 36500', 'participant -36500'], $this->shareLines($key));
        self::assertSame(['extras:ebed', 'participant', '3500'], $this->lineOf($key, 'extras:ebed'));
        self::assertSame('3500', $this->balance($key), 'The participant owes the charge.');
        self::assertSame('36500', $this->congregationBalance($key), 'The congregation owes the base less support.');
    }

    public function testSupportAndAidLeaveACongregationChargeAtItsFullAmount(): void
    {
        $this->setPrice('44500');
        $this->applyOffers([self::offer('seg1', '8000')]);
        $report = $this->settings->apply(
            $this->event,
            new ProposedMoneySettings(components: [(new Aid())->propose($this->event, 'Teszt ösztöndíj')]),
            new CliActor(null)
        );
        self::assertSame([], $report->failed());
        $this->applyShare();
        $this->applyExtras([
            self::charge('emp_gyulekezet', 'ÉMP gyülekezet', '20000', payer: 'congregation'),
        ]);

        // A support offer lowers only the participant's base.
        $support = $this->registerSharing('00A0', 'none');
        $this->writeValue($support, 'emp_gyulekezet', '1');
        $this->writeValue($support, 'seg1', '1');
        self::assertSame(
            ['extras:emp_gyulekezet', 'congregation', '20000'],
            $this->lineOf($support, 'extras:emp_gyulekezet')
        );
        self::assertSame('36500', $this->balance($support));

        // An aid award lowers only the participant's part too.
        $aid = $this->registerSharing('00A2', 'none');
        $this->writeValue($aid, 'emp_gyulekezet', '1');
        $this->writeValue($aid, 'aid_can_pay', '5000');
        $this->answerAid($aid, '5000');
        self::assertSame(
            ['extras:emp_gyulekezet', 'congregation', '20000'],
            $this->lineOf($aid, 'extras:emp_gyulekezet')
        );
        self::assertSame('39500', $this->balance($aid));
    }

    private function answerAid(RegistrationKey $key, string $amount): void
    {
        $this->runner->run(new AnswerRequest(), [
            'event_id' => $key->eventId,
            'code' => $key->code,
            'request' => 'aid',
            'answer' => 'yes',
            'amount' => $amount,
        ], new UserActor($this->fullAccessUser()));
    }

    public function testOneFileCanSwitchTheShareAndThePayerEitherWayInEitherComponentOrder(): void
    {
        $extras = new Extras();
        foreach ([true, false] as $shareFirst) {
            $on = [$this->share->propose($this->event, true), $extras->propose(
                $this->event,
                [self::charge('emp', 'ÉMP', '20000', payer: 'congregation')]
            )];
            $off = [$this->share->propose($this->event, false), $extras->propose(
                $this->event,
                [self::charge('emp', 'ÉMP', '20000')]
            )];
            if (!$shareFirst) {
                $on = array_reverse($on);
                $off = array_reverse($off);
            }

            $this->applyTogether($on);
            self::assertTrue($this->share->isOn($this->event));
            self::assertSame('congregation', $extras->charges($this->event)[0]->payer);

            $this->applyTogether($off);
            self::assertFalse($this->share->isOn($this->event));
            self::assertSame('participant', $extras->charges($this->event)[0]->payer);
        }
    }

    public function testTurningTheShareOffWhileAChargeNamesTheCongregationIsRefusedButMovingItInTheSameFileIsNot(): void
    {
        $extras = new Extras();
        $this->applyShare();
        $this->applyExtras([self::charge('emp', 'ÉMP', '20000', payer: 'congregation')]);

        try {
            $this->applyTogether([$this->share->propose($this->event, false)]);
            self::fail('Turning the share off carried a charge naming the congregation.');
        } catch (RuleViolation $refused) {
            self::assertStringContainsString('congregation', $refused->getMessage());
            self::assertTrue($this->share->isOn($this->event));
            self::assertSame('congregation', $extras->charges($this->event)[0]->payer);
        }

        // The same file that moves the charge to the participant is accepted.
        $this->applyTogether([
            $this->share->propose($this->event, false),
            $extras->propose($this->event, [self::charge('emp', 'ÉMP', '20000')]),
        ]);
        self::assertFalse($this->share->isOn($this->event));
        self::assertSame('participant', $extras->charges($this->event)[0]->payer);
    }

    public function testThePayerKindsReadAnswersFromTheProposedShareSwitch(): void
    {
        self::assertSame(['participant'], $this->payerIds());
        $on = new ProposedMoneySettings(components: [$this->share->propose($this->event, true)]);
        self::assertSame(['participant', 'congregation'], $this->payerIds($on));

        $this->applyShare();
        self::assertSame(['participant', 'congregation'], $this->payerIds());
        $off = new ProposedMoneySettings(components: [$this->share->propose($this->event, false)]);
        self::assertSame(['participant'], $this->payerIds($off));
    }

    public function testConfirmationWaitsForBothPayersOrTheManualFlag(): void
    {
        $this->applyShare();
        $this->applyExtras([self::charge('ebed', 'Ebéd', '3500')]);

        $key = $this->registerSharing('00A0', 'shared', '20000');
        $this->writeValue($key, 'ebed', '1');
        self::assertSame('28000', $this->balance($key));
        self::assertSame('20000', $this->congregationBalance($key));

        // Only the participant's part paid: not confirmed yet.
        $this->pay($key, '28000');
        $this->evaluateNow($key);
        self::assertNotSame('confirmed', $this->confirmationState($key));

        // The congregation reaches its own target too: confirmed.
        $this->pay($key, '20000', ShareComponent::CONGREGATION);
        $this->evaluateNow($key);
        self::assertSame('confirmed', $this->confirmationState($key));

        // The manual flag covers a registration whose congregation has not paid.
        $other = $this->registerSharing('00A2', 'shared', '20000');
        $this->writeValue($other, 'ebed', '1');
        $this->pay($other, '28000');
        $this->evaluateNow($other);
        self::assertNotSame('confirmed', $this->confirmationState($other));
        $this->runner->run(
            new SetManualConfirmation(),
            ['event_id' => $other->eventId, 'code' => $other->code, 'reason' => 'Teszt indok'],
            new CliActor(null)
        );
        self::assertSame('confirmed', $this->confirmationState($other));
    }

    public function testThePricePreviewCountsACongregationChargeUnderTheCongregation(): void
    {
        $this->applyShare();
        $this->applyExtras([
            self::charge('emp_gyulekezet', 'ÉMP gyülekezet', '20000', payer: 'congregation'),
        ]);

        $answers = (new Forms())->participantFacts($this->event, [
            'share_mode' => 'full',
            'emp_gyulekezet' => '1',
        ]);
        $fee = (new DraftFee(components: new CoreFeeComponents()))->of(
            $this->event,
            $answers->values,
            $answers->kinds,
            $this->utc($this->now)
        );
        self::assertNotNull($fee);
        $html = PricePreviewMarkup::html($fee);
        $participant = $this->payerGroup($html, 'participant');
        $congregation = $this->payerGroup($html, 'congregation');

        self::assertStringNotContainsString('ÉMP gyülekezet', $participant);
        self::assertStringContainsString(
            '<dt>ÉMP gyülekezet</dt><dd>20' . self::NBSP . '000' . self::NBSP . 'Ft</dd>',
            $congregation
        );
        // The existing congregation total's own label, no new one (D10).
        self::assertStringContainsString(
            'Gyülekezeti hozzájárulás:</dt><dd>64' . self::NBSP . '500' . self::NBSP . 'Ft</dd>',
            $congregation
        );
        self::assertSame('64500', PlainAmount::of($fee->targets()['congregation']));
    }

    /** @return list<string> the payer-kind IDs that apply, optionally under the proposed settings */
    private function payerIds(?ProposedMoneySettings $proposed = null): array
    {
        return array_map(
            static fn (\Kalaka\Ledger\Api\PayerKind $kind): string => $kind->id,
            (new PayerKinds())->of($this->event, false, $proposed)
        );
    }

    /**
     * One of the registration's charge lines for a source: source, payer, amount.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function lineOf(\Kalaka\Registrations\Api\RegistrationKey $key, string $source): array
    {
        foreach ($this->charges($key) as $line) {
            [$lineSource, $payer, $amount] = explode(' ', $line);
            if ($lineSource === $source) {
                return [$lineSource, $payer, $amount];
            }
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a test failure message, never output
        throw new \LogicException('No line for ' . $source . '.');
    }

    private static function sum(string $a, string $b): string
    {
        return (string) ((int) $a + (int) $b);
    }

    private function payerGroup(string $html, string $payer): string
    {
        self::assertSame(
            1,
            preg_match(
                '#<section class="kalaka-money-payer kalaka-money-payer--' . $payer . '">.*?</section>#s',
                $html,
                $match
            )
        );

        return $match[0];
    }
}
