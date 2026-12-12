<?php

declare(strict_types=1);

namespace Kalaka\Extras\Api;

/**
 * A component that can say the event's extra charges it composes with: the stored ones, or the proposed ones
 * when it is a preview's component. A caller's preview reads the same list, so the amount, label, payer and
 * `shareable` flag of a charge the file changes are the ones the apply will save.
 */
interface ProvidesCharges
{
    /** @return list<Charge> in the event's order */
    public function charges(int $eventId): array;
}
