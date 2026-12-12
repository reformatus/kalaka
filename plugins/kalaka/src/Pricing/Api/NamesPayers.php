<?php

declare(strict_types=1);

namespace Kalaka\Pricing\Api;

/**
 * A fee component whose settings name the payer kind of an item (Extras: a charge's `payer`), so a money settings
 * preview and apply can judge them: every named payer kind must apply to the event, now or under the proposed
 * settings (money.md, "Money settings apply"). The component answers from its stored settings, or from the
 * proposed ones in a preview (the same component the composer would use).
 */
interface NamesPayers
{
    /**
     * The payer-kind IDs the component's settings name for the event.
     *
     * @return list<string>
     */
    public function namedPayers(int $eventId): array;
}
