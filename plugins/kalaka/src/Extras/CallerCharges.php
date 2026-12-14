<?php

declare(strict_types=1);

namespace Kalaka\Extras;

use Kalaka\Extras\Api\ExtraChargeCaller;
use Kalaka\Registrations\Api\RegistrationFacts;

/**
 * Which caller owns each charge a registration has called (money.md, "Late fee"): the first caller, in
 * contribution order, that calls a key owns it; a form field that calls the key wins over every caller (the line
 * stays `extras:<key>`), and a charge nobody calls is no caller's. One place, so each caller component's lines,
 * shareable amount and names agree.
 *
 * The form's precedence is a fallback only (owner ruling 2026-12-14): a form of the event must not hold a field
 * for a pointed charge at all (Forms closes it), so a form call here is a value that is there anyway — an
 * earlier answer or a staff edit — and it counts once, on the extras line.
 */
final class CallerCharges
{
    /**
     * @param list<ExtraChargeCaller> $callers in contribution order
     * @return array<string, string> charge key → the owning caller's ID; a key a form calls or no caller calls
     *     is absent
     */
    public static function owners(RegistrationFacts $facts, array $callers): array
    {
        $owners = [];
        foreach ($callers as $caller) {
            foreach ($caller->calledKeys($facts) as $key) {
                if (isset($owners[$key]) || ExtrasComponent::calledByForm($facts, $key)) {
                    continue;
                }
                $owners[$key] = $caller->id();
            }
        }

        return $owners;
    }
}
