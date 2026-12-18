<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Extras;

use Kalaka\Extras\Api\ExtraChargeCaller;
use Kalaka\Registrations\Api\RegistrationFacts;

/** A caller that points at the charge key `csomag`, as the late fee points at its charge; the test's own. */
final class TestPayerChargeCaller implements ExtraChargeCaller
{
    public function id(): string
    {
        return 'test_payer_caller';
    }

    public function calledKeys(RegistrationFacts $facts): array
    {
        return [];
    }

    public function pointedKeys(int $eventId): array
    {
        return ['csomag'];
    }
}
