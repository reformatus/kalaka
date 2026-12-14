<?php

declare(strict_types=1);

namespace Kalaka\Mail\Api;

/**
 * The payment-deadline reminder's sending point (issue #306, D1, D11): a point of the event's mail page whose
 * row in `kalaka_action_mails` carries the key `payment_reminder` beside the action mails' rows, so one
 * template serves one point stays one unique key. It is not a case of `ActionMail`: no act queues it, the
 * periodic run's reminder step does (D7). Its moments live in `kalaka_reminders` (D2).
 */
final class PaymentReminder
{
    /** The point's key in `kalaka_action_mails` and in the delivery queue. */
    public const KEY = 'payment_reminder';

    /** The point's name on the „Küldési pontok” list (D11). */
    public const LABEL = 'Közeledő fizetési határidő';

    /** The cause type of a reminder delivery: the registration (D3). */
    public const CAUSE = 'registration';

    /** The default moments of an event that never saved any: one row, 3 days at 08:00 (AC1). */
    public const DEFAULT_DAYS = 3;

    public const DEFAULT_TIME = '08:00';

    /** The delivery cause key of one (days, time) pair: `d<days>t<HHMM>`, e.g. `d3t0800` (D3). */
    public static function causeKey(int $daysBefore, string $time): string
    {
        return 'd' . $daysBefore . 't' . str_replace(':', '', $time);
    }

    /** The day count of a cause key, or null when the key is no pair. */
    public static function daysOfCause(string $causeKey): ?int
    {
        return preg_match('/\Ad([0-9]+)t([0-9]{4})\z/', $causeKey, $parts) === 1 ? (int) $parts[1] : null;
    }
}
