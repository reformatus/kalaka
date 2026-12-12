<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Extras;

use Kalaka\Ledger\Api\PayerKind;
use Kalaka\Ledger\Api\PayerKindInput;
use Kalaka\Ledger\Api\PayerKindSource;

/**
 * A contributed payer kind for the extras tests: the congregation, applying where `$applies` says. It stands in
 * for the share plugin's source when the core suite runs without it, so a charge naming the congregation can be
 * saved, composed and refused where it does not apply.
 */
final class TestPayerKindSource implements PayerKindSource
{
    public const ID = 'congregation';

    public function __construct(public bool $applies = true)
    {
    }

    public function kind(): PayerKind
    {
        return new PayerKind(self::ID, 'Gyülekezet');
    }

    public function appliesTo(PayerKindInput $input): bool
    {
        return $this->applies;
    }
}
