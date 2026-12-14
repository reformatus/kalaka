<?php

declare(strict_types=1);

namespace Kalaka\Mail\Reminder;

use Kalaka\Events\Api\Event;
use Kalaka\Events\Api\EventState;
use Kalaka\Mail\Api\ActionMailSettings;
use Kalaka\Mail\Api\PaymentReminder;
use Kalaka\Mail\Catalogue\MailBody;
use Kalaka\Mail\DeliveryRepository;
use Kalaka\Pricing\Api\Confirmations;
use Kalaka\Registrations\Api\Registrations;
use Kalaka\Registrations\Api\RegistrationKey;

/**
 * The one read of the reminder sends the next periodic run would queue (D7, D12, D13): for one event, each
 * `registered`, unconfirmed registration whose payment deadline is ahead (the due-window read,
 * `Registrations::paymentDueBetween()`, D8) gets its latest passed moment, leaving out what is already
 * queued. The periodic step queues them and the „Azonnali kiküldés” window counts them, so the count and
 * the run can never disagree. It reads no WordPress data but the template's facts, and runs outside any
 * use case.
 *
 * Whether the point is switched on is the caller's: the step asks it of the published events, and the
 * warning asks as if it were on, before the switch or the save that would turn the moments live. A point
 * without a published template queues nothing (D7), an unpublished event queues nothing, and a
 * registration past its deadline queues nothing.
 */
final class ReminderPending
{
    public function __construct(
        private readonly Registrations $registrations = new Registrations(),
        private readonly Confirmations $confirmations = new Confirmations(),
        private readonly ActionMailSettings $settings = new ActionMailSettings(),
        private readonly DeliveryRepository $deliveries = new DeliveryRepository(),
    ) {
    }

    /**
     * @param list<ReminderMoment> $moments the rows to judge (the stored or default ones, or a dialog's rows
     *        before they are saved)
     * @return list<PendingReminder>
     */
    public function of(Event $event, array $moments, \DateTimeImmutable $now): array
    {
        if (
            $moments === []
            || $event->state() !== EventState::Published
            || !$this->templatePublished($event->id)
        ) {
            return [];
        }

        $maxDays = max(array_map(static fn (ReminderMoment $moment): int => $moment->daysBefore, $moments));
        // The deadline instant is the window's end; a passed moment lies at most (maxDays + a day) before it,
        // so this window holds every registration a passed moment can name, and only ones whose deadline is
        // still ahead of $now.
        $until = $now->modify('+' . ($maxDays + 2) . ' days');
        $keys = $this->registrations->paymentDueBetween($event, $now, $until);
        if ($keys === []) {
            return [];
        }
        $confirmed = $this->confirmations->confirmedOf($event->id, $keys);
        $queued = $this->deliveries->reminderCauses($event->id);

        $pending = [];
        foreach ($keys as $key) {
            if ($confirmed[$key->code] ?? false) {
                continue;
            }
            $due = $this->registrations->factsOf($key, $event, $now)?->paymentDue();
            if ($due === null || $due <= $now) {
                continue;
            }
            $latest = $this->latestPassed($moments, $due, $now);
            if ($latest === null) {
                continue;
            }
            if (in_array($latest->causeKey(), $queued[$key->code] ?? [], true)) {
                continue;
            }
            $pending[] = new PendingReminder($key, $latest);
        }

        return $pending;
    }

    /**
     * How many sends `of()` names: the „Azonnali kiküldés” window's number (D13).
     *
     * @param list<ReminderMoment> $moments
     */
    public function count(Event $event, array $moments, \DateTimeImmutable $now): int
    {
        return count($this->of($event, $moments, $now));
    }

    /**
     * One moment's instant for one deadline (D4): the calendar day $days before the deadline day the
     * registrant is shown — the end instant `Event::paymentDue()` returns, minus a day, in the site time
     * zone — at the row's time. The deadline itself always comes from that one rule, never re-derived here.
     */
    public static function momentFor(\DateTimeImmutable $dueEnds, int $daysBefore, string $time): \DateTimeImmutable
    {
        $zone = wp_timezone();
        $shownDay = $dueEnds->setTimezone($zone)->modify('-1 day')->format('Y-m-d');
        $day = (new \DateTimeImmutable($shownDay . ' 00:00:00', $zone))->modify('-' . $daysBefore . ' days');

        return new \DateTimeImmutable($day->format('Y-m-d') . ' ' . $time . ':00', $zone);
    }

    /** @param list<ReminderMoment> $moments */
    private function latestPassed(array $moments, \DateTimeImmutable $due, \DateTimeImmutable $now): ?ReminderMoment
    {
        $latest = null;
        $latestAt = null;
        foreach ($moments as $moment) {
            $at = self::momentFor($due, $moment->daysBefore, $moment->time);
            if ($at <= $now && ($latestAt === null || $at > $latestAt)) {
                $latest = $moment;
                $latestAt = $at;
            }
        }

        return $latest;
    }

    /** Whether the point holds a published template: only then does any run queue (D7). */
    private function templatePublished(int $eventId): bool
    {
        $setting = $this->settings->ofEvent($eventId)->mailByKey(PaymentReminder::KEY);

        return $setting->bodyId !== null && MailBody::read($setting->bodyId)->published;
    }

    /** The registration of a code in one event, for the step that queues by code. */
    public static function keyOf(int $eventId, string $code): RegistrationKey
    {
        return new RegistrationKey($eventId, $code);
    }
}
