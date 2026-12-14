<?php

declare(strict_types=1);

namespace Kalaka\Foundation\Api\Periodic;

use Kalaka\Registrations\Api\RegistrationKey;

/**
 * A rule of work that falls due over time (foundation.md, "Deferred work"): it names the registrations that
 * became due in a window and never writes. An extension contributes one with `Contributions::timeRule()`;
 * its window is kept per rule and event when it throws.
 */
interface TimeRule
{
    /** A stable, unique identifier such as `late_fee`: the key of a kept window and the name in the error log. */
    public function name(): string;

    /** @return list<RegistrationKey> */
    public function due(TimeRuleInput $input): array;
}
