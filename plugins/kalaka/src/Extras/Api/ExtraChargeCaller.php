<?php

declare(strict_types=1);

namespace Kalaka\Extras\Api;

use Kalaka\Registrations\Api\RegistrationFacts;

/**
 * A second caller of an extra charge, one level below the form field that calls it today (money.md, "Late fee";
 * modules-and-extensions.md, "The extension surface"): it receives the registration's facts and returns the keys
 * of the extra charges it calls. Extras composes each caller as its own fee component under the caller's id, so
 * its lines are `<caller id>:<charge key>` with the charge's amount, label and payer, and the blocked-money check
 * follows them by that id. A charge is counted once: a form field that calls it wins, and the line stays
 * `extras:<charge key>`; the caller then adds nothing. That precedence is a fallback (owner ruling 2026-12-14):
 * a form of the event must not hold a field for a pointed charge — Forms closes such a form — so a form call
 * here is a value that is there anyway. A caller writes nothing.
 */
interface ExtraChargeCaller
{
    /** `[a-z][a-z0-9_]*`, at most 50 characters, unique: the fee component's ID and the line's source prefix. */
    public function id(): string;

    /**
     * The charge keys this caller calls for the registration, whatever the form says.
     *
     * @return list<string>
     */
    public function calledKeys(RegistrationFacts $facts): array;

    /**
     * The charge keys this caller points at for the event, whatever a registration says: the removal guard
     * refuses taking such a charge out (a money settings preview and apply), and no form of the event may
     * hold a field with such a key (Forms closes it).
     *
     * @return list<string>
     */
    public function pointedKeys(int $eventId): array;
}
