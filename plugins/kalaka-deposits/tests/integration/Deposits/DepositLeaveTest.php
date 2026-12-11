<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Deposits;

use Kalaka\Deposits\Api\Deposits;
use Kalaka\Foundation\Api\Actor\CliActor;
use Kalaka\Pricing\Api\PreviewRow;
use Kalaka\Pricing\Api\ProposedMoneySettings;
use Kalaka\Pricing\SetRetention;
use Kalaka\Registrations\Api\RegistrationStatus;
use Kalaka\Tests\Integration\Pricing\ConfirmationTestCase;
use Kalaka\Tests\Integration\Pricing\ShareComponent;

/**
 * AC11 (money.md, "Withdrawal, removal and substitution"): with `retention` = `deposit`, a leaving registration
 * keeps owing min(paid, deposit), the participant first, the rest of the deposit shared by the others; a restore
 * reverses it, and a preview composes the proposed amount.
 */
final class DepositLeaveTest extends ConfirmationTestCase
{
    private function deposit(?string $amount): void
    {
        $report = $this->settings->apply(
            $this->event,
            new ProposedMoneySettings(components: [(new Deposits())->propose($this->event, $amount)]),
            new CliActor(null)
        );
        self::assertSame([], $report->failed());
    }

    private function retention(): void
    {
        $this->runner->run(
            new SetRetention(),
            ['event_id' => $this->event, 'retention' => 'deposit'],
            new CliActor(null)
        );
    }

    /** @return list<string> the retention charge lines of the registration, oldest first */
    private function retentionLines(\Kalaka\Registrations\Api\RegistrationKey $key): array
    {
        return array_values(array_filter(
            $this->charges($key),
            static fn (string $line): bool => str_starts_with($line, 'retention ')
        ));
    }

    public function testPaidBelowTheDepositKeepsAllOfIt(): void
    {
        $this->setPrice('20000');
        $this->deposit('10000');
        $this->retention();
        $key = $this->register('00A0');
        $this->payOn($key, '4000', '2026-11-20');

        $this->setStatus($key, RegistrationStatus::Withdrawn);

        self::assertSame(['retention participant 4000 charge:retention:participant:1'], $this->retentionLines($key));
        self::assertSame('0', $this->balance($key), 'The kept part is what was paid.');
    }

    public function testPaidAboveTheDepositKeepsTheDepositAndTheRestIsAnOverpayment(): void
    {
        $this->setPrice('20000');
        $this->deposit('10000');
        $this->retention();
        $key = $this->register('00A0');
        $this->payOn($key, '33000', '2026-11-20');

        $this->setStatus($key, RegistrationStatus::Withdrawn);

        self::assertSame(['retention participant 10000 charge:retention:participant:1'], $this->retentionLines($key));
        self::assertSame('-23000', $this->balance($key));
    }

    public function testTheParticipantIsCountedFirstThenTheOthers(): void
    {
        $this->useComponents(new ShareComponent('8000'));
        $this->setPrice('20000');
        $this->deposit('10000');
        $this->retention();
        $key = $this->register('00A0');
        $this->payOn($key, '6000', '2026-11-20');
        $this->payOn($key, '8000', '2026-11-21', 'congregation');

        $this->setStatus($key, RegistrationStatus::Withdrawn);

        self::assertSame(
            [
                'retention congregation 4000 charge:retention:congregation:1',
                'retention participant 6000 charge:retention:participant:1',
            ],
            $this->retentionLines($key)
        );
    }

    public function testWithNoDepositSetNothingIsKept(): void
    {
        $this->setPrice('20000');
        $this->retention();
        $key = $this->register('00A0');
        $this->payOn($key, '30000', '2026-11-20');

        $this->setStatus($key, RegistrationStatus::Withdrawn);

        self::assertSame([], $this->retentionLines($key));
        self::assertSame('-30000', $this->balance($key), 'Everything paid is an overpayment.');
    }

    public function testThePreviewShowsTheProposedDeposit(): void
    {
        $this->setPrice('30000');
        $this->deposit('5000');
        $this->retention();
        $key = $this->register('00A0');
        $this->payOn($key, '30000', '2026-11-20');
        $this->setStatus($key, RegistrationStatus::Withdrawn);
        self::assertSame(['retention participant 5000 charge:retention:participant:1'], $this->retentionLines($key));

        $proposed = new ProposedMoneySettings(
            components: [(new Deposits())->propose($this->event, '10000')],
            retention: 'deposit'
        );
        $rows = $this->settings->preview($this->event, $proposed, new CliActor(null));
        $row = array_values(array_filter(
            $rows,
            static fn (PreviewRow $preview): bool => $preview->registration->code === '00A0'
        ))[0];

        self::assertSame('5000', rtrim(rtrim($row->before['participant']->amount(), '0'), '.'));
        self::assertSame('10000', rtrim(rtrim($row->after['participant']->amount(), '0'), '.'));

        $this->settings->apply($this->event, $proposed, new CliActor(null));
        self::assertSame(
            [
                'retention participant 5000 charge:retention:participant:1',
                'retention participant 5000 charge:retention:participant:2',
            ],
            $this->retentionLines($key)
        );
    }

    /** A new amount changes what is kept of those who left, so a deposit-only change previews and applies it. */
    public function testADepositOnlyChangeReachesThoseWhoLeft(): void
    {
        $this->setPrice('30000');
        $this->deposit('5000');
        $this->retention();
        $key = $this->register('00A0');
        $this->payOn($key, '30000', '2026-11-20');
        $this->setStatus($key, RegistrationStatus::Withdrawn);

        $proposed = new ProposedMoneySettings(components: [(new Deposits())->propose($this->event, '10000')]);
        $rows = $this->settings->preview($this->event, $proposed, new CliActor(null));
        self::assertSame(['00A0'], array_map(static fn (PreviewRow $row): string => $row->registration->code, $rows));
        self::assertSame('10000', rtrim(rtrim($rows[0]->after['participant']->amount(), '0'), '.'));

        $this->settings->apply($this->event, $proposed, new CliActor(null));
        self::assertSame(
            [
                'retention participant 5000 charge:retention:participant:1',
                'retention participant 5000 charge:retention:participant:2',
            ],
            $this->retentionLines($key)
        );
    }

    public function testARestoreReversesTheRetention(): void
    {
        $this->setPrice('20000');
        $this->deposit('10000');
        $this->retention();
        $key = $this->register('00A0');
        $this->payOn($key, '4000', '2026-11-20');
        $this->setStatus($key, RegistrationStatus::Withdrawn);
        self::assertSame('0', $this->balance($key));

        $this->setStatus($key, RegistrationStatus::Registered);

        self::assertSame(
            [
                'retention participant 4000 charge:retention:participant:1',
                'retention participant -4000 charge:retention:participant:2',
            ],
            $this->retentionLines($key),
            'The restore makes the line read zero.'
        );
        self::assertSame('16000', $this->balance($key), 'The fee is charged again for a registered one.');
    }
}
