<?php

declare(strict_types=1);

namespace Kalaka\Mail\Body;

use Kalaka\Mail\Api\ActionMails;
use Kalaka\Mail\Api\PaymentReminder;
use Kalaka\Mail\Delivery;
use Kalaka\Mail\MailComposer;
use Kalaka\Mail\MailMessage;

/**
 * The composer bound into the sender: the recipients are the registration's contact email and its owner
 * account's current address, the mail is rendered by `MailRenderer` (mail.md, "Sending": rendered at send
 * time from current data). A secret link in the mail is only ever in the message; the sender stores the
 * version, never the content.
 */
final class ActionMailComposer implements MailComposer
{
    public function __construct(
        private readonly MailRenderer $renderer = new MailRenderer(),
        private readonly MailValues $values = new MailValues(),
    ) {
    }

    /** @return list<string> */
    public function recipient(Delivery $delivery): array
    {
        return $this->values->recipients($delivery->registration);
    }

    /** @param list<string> $to */
    public function compose(Delivery $delivery, array $to, \DateTimeImmutable $now): MailMessage
    {
        // A "payment recorded" mail is caused by a ledger line: its key is the line's ID.
        $line = $delivery->causeType === ActionMails::LINE_CAUSE && ctype_digit($delivery->causeKey)
            ? (int) $delivery->causeKey
            : null;
        // A reminder delivery's cause key is its (days, time) pair (D3): the day count is the mail's
        // `reminder.days_before` value (D5), read from the cause at send time.
        $reminderDays = $delivery->mail === PaymentReminder::KEY
            ? PaymentReminder::daysOfCause($delivery->causeKey)
            : null;
        $mail = $this->renderer->render(
            $delivery->registration->eventId,
            $delivery->mail,
            $delivery->registration,
            $now,
            $line,
            $reminderDays
        );

        return new MailMessage($mail->subject, $mail->html, ['Content-Type: text/html; charset=UTF-8'], $mail->version);
    }
}
