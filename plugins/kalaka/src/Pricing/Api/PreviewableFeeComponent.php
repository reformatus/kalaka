<?php

declare(strict_types=1);

namespace Kalaka\Pricing\Api;

/**
 * A fee component whose preview version differs from its stored one although the file names no setting of it
 * (money.md, "Money settings apply": the preview shows what the apply would do). The money settings preview asks
 * every proposed component for its apply-time version, given the proposed component list, so a decision whose
 * verdict the apply reaches with `settingsApplied` previews the same verdict. It writes nothing.
 */
interface PreviewableFeeComponent extends FeeComponent
{
    /**
     * The component as the apply's re-evaluation would compose it.
     *
     * @param int $eventId the event the preview is for
     * @param list<FeeComponent> $components the proposed component list, in composition order
     */
    public function forPreview(int $eventId, array $components): FeeComponent;
}
