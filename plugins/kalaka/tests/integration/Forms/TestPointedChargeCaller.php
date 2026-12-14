<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Forms;

use Kalaka\Extras\Api\ExtraChargeCaller;
use Kalaka\Registrations\Api\RegistrationFacts;

/** A caller that points at one charge key `keses`, as the late fee points at its charge; the test's own. */
final class TestPointedChargeCaller implements ExtraChargeCaller
{
    public function id(): string
    {
        return 'test_pointed';
    }

    public function calledKeys(RegistrationFacts $facts): array
    {
        return [];
    }

    public function pointedKeys(int $eventId): array
    {
        return ['keses'];
    }
}
