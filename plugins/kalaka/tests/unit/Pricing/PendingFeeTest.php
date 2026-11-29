<?php

declare(strict_types=1);

namespace Kalaka\Tests\Unit\Pricing;

use Kalaka\Foundation\Api\Money\Currency;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Pricing\Api\FeeTargets;
use Kalaka\Pricing\Api\PendingFee;
use PHPUnit\Framework\TestCase;

/** A draft's pending fees (S75): reported beside the targets, never subtracted from them. */
final class PendingFeeTest extends TestCase
{
    public function testPendingFeesAreKeptApartFromTheOwedTargets(): void
    {
        $huf = static fn (string $amount): Money => Money::of($amount, Currency::HUF);
        $pending = new PendingFee('keret', 'Teszt keret', $huf('5000'));
        $targets = FeeTargets::ofItems(['ebed' => ['participant' => $huf('3000')]]);
        $composed = new FeeTargets($targets->owed, $targets->items, [], [$pending]);

        self::assertSame([$pending], $composed->pending);
        self::assertSame('3000.00000000', $composed->owed['participant']->amount());
        self::assertSame(['ebed'], array_keys($composed->items));
        self::assertSame([], FeeTargets::none()->pending);
    }
}
