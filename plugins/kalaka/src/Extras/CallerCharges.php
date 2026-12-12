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
 * [UNAPPROVED N2002] This precedence is not in the approved spec (D7 says "counts a called charge once"); the
 * brief asks for it: the form's call wins and the caller adds nothing.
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
