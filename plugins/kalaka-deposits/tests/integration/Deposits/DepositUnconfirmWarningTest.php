<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Deposits;

use Kalaka\Deposits\SetDeposit;
use Kalaka\Foundation\Api\Actor\CliActor;
use Kalaka\Foundation\ObjectCache;
use Kalaka\Tests\Integration\Admin\RegistrationDetailTestCase;

/**
 * N2000: the unconfirm warning names the deposit when the payments only reach the deposit, and keeps today's text
 * on an event without one.
 */
final class DepositUnconfirmWarningTest extends RegistrationDetailTestCase
{
    private const DEPOSIT_WARNING = 'A befizetések már elérik a foglaló összegét, ezért a jelentkezés a '
        . 'visszavonás után azonnal újra visszaigazolt lesz.';

    private const TODAY = 'A befizetések már elérik a fizetendő összeget, ezért a jelentkezés a visszavonás után '
        . 'azonnal újra visszaigazolt lesz.';

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case names this hook in snake case
    public function set_up(): void
    {
        parent::set_up();

        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_fixed_prices', [
            'event_id' => $this->event,
            'amount' => '20000',
            'currency' => 'HUF',
            'version' => 1,
        ]);
        ObjectCache::clear();
    }

    private function deposit(string $amount): void
    {
        $this->runner->run(
            new SetDeposit(),
            ['event_id' => $this->event, 'amount' => $amount],
            new CliActor(null)
        );
    }

    private function warning(string $paid): ?string
    {
        $this->addRegistration('00A0');
        $this->addDecision('00A0', 'confirmation', 'confirmed');
        $this->addLine('manual_payment', '-' . $paid, 'manual:p1');
        $this->addLine('charge', '20000', 'charge:1');
        $seeing = $this->plainUser();
        $this->grant(
            $seeing,
            [],
            [['column' => 'code', 'write' => false]],
            ['kalaka_confirm_manually', 'kalaka_view_money']
        );

        return $this->detail($seeing)['registration']['unconfirm_warning'];
    }

    public function testTheWarningNamesTheDepositWhenThePaymentsReachIt(): void
    {
        $this->deposit('10000');

        self::assertSame(self::DEPOSIT_WARNING, $this->warning('10000'));
    }

    public function testADepositNotBelowWhatIsOwedKeepsTodaysText(): void
    {
        $this->deposit('25000');

        self::assertSame(self::TODAY, $this->warning('20000'));
    }

    public function testWithoutADepositTheWarningKeepsTodaysText(): void
    {
        self::assertSame(self::TODAY, $this->warning('20000'));
    }
}
