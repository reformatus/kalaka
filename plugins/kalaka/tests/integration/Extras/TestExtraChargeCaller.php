<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Extras;

use Kalaka\Extras\Api\ExtraChargeCaller;
use Kalaka\Registrations\Api\RegistrationFacts;

/** A caller that always calls its keys; the test's own, not a contract. */
final class TestExtraChargeCaller implements ExtraChargeCaller
{
    /** @param list<string> $keys */
    /** @param list<string> $keys */
    public function __construct(private readonly string $id, public array $keys)
    {
    }

    public function id(): string
    {
        return $this->id;
    }

    public function calledKeys(RegistrationFacts $facts): array
    {
        return $this->keys;
    }

    public function pointedKeys(int $eventId): array
    {
        return $this->keys;
    }
}
