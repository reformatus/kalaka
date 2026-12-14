<?php

declare(strict_types=1);

namespace Kalaka\Mail\Reminder;

use Kalaka\Mail\Api\PaymentReminder;

/**
 * One row of the payment reminder's moments (D2, D10): a day count before the shown payment deadline day
 * (0 is the deadline day) and a time of day in the site time zone, `HH:MM`. A send is identified by its
 * (days, time) pair (D3).
 */
final readonly class ReminderMoment
{
    public function __construct(
        public int $daysBefore,
        public string $time,
    ) {
    }

    /** The default one row of an event that never saved any: 3 days at 08:00 (AC1). */
    public static function defaultOne(): self
    {
        return new self(PaymentReminder::DEFAULT_DAYS, PaymentReminder::DEFAULT_TIME);
    }

    /** @return list<self> */
    public static function defaultList(): array
    {
        return [self::defaultOne()];
    }

    /** The delivery cause key of this pair (D3). */
    public function causeKey(): string
    {
        return PaymentReminder::causeKey($this->daysBefore, $this->time);
    }

    /** @return array{days_before: int, time: string} */
    public function toArray(): array
    {
        return ['days_before' => $this->daysBefore, 'time' => $this->time];
    }

    /**
     * The moments of a saved list, in sending order (D10): the earliest moment first — for one deadline day
     * the larger day count first, and within one day count the earlier time first.
     *
     * @param list<self> $moments
     * @return list<self>
     */
    public static function inSendingOrder(array $moments): array
    {
        $ordered = $moments;
        usort(
            $ordered,
            static fn (self $a, self $b): int => ($b->daysBefore <=> $a->daysBefore) ?: strcmp($a->time, $b->time)
        );

        return $ordered;
    }

    /**
     * Reads and judges a moments input (D2, D11): a list of `{days_before, time}` rows. The refusals are
     * D11's, in the dialog's own order of asking: an empty list, a day count that is not a whole number
     * from 0 to 365, a missing time, then a repeated pair. The result stands in sending order. A stored
     * row that does not judge is a programming error by the catchers: stored rows were judged at their save.
     *
     * @param mixed $input
     * @return list<self>
     * @throws ReminderMomentsEmpty no row stands
     * @throws ReminderDaysInvalid a day count outside 0–365 whole
     * @throws ReminderTimeMissing a row without a usable `HH:MM` time
     * @throws ReminderMomentDuplicate a pair twice
     */
    public static function list(mixed $input): array
    {
        if (!is_array($input) || $input === []) {
            throw new ReminderMomentsEmpty();
        }
        $moments = [];
        $seen = [];
        foreach ($input as $row) {
            $days = self::field($row, 'days_before');
            if (is_string($days) && preg_match('/\A[0-9]+\z/', $days) === 1) {
                $days = (int) $days;
            }
            if (!is_int($days) || $days < 0 || $days > 365) {
                throw new ReminderDaysInvalid();
            }
            $time = self::field($row, 'time');
            if (!is_string($time) || preg_match('/\A([01][0-9]|2[0-3]):[0-5][0-9]\z/', $time) !== 1) {
                throw new ReminderTimeMissing();
            }
            $key = $days . '|' . $time;
            if (isset($seen[$key])) {
                throw new ReminderMomentDuplicate();
            }
            $seen[$key] = true;
            $moments[] = new self($days, $time);
        }

        return self::inSendingOrder($moments);
    }

    /** One field of one row of a moments input; a row that is no array has none. */
    private static function field(mixed $row, string $key): mixed
    {
        return is_array($row) ? ($row[$key] ?? null) : null;
    }

    /**
     * One row of a moments input, judged as `list()` judges it.
     *
     * @param mixed $row
     * @throws ReminderDaysInvalid
     * @throws ReminderTimeMissing
     */
    public static function one(mixed $row): self
    {
        return self::list([$row])[0];
    }
}
