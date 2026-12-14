<?php

declare(strict_types=1);

namespace Kalaka\Mail;

/**
 * The seam between the sender and the rendering of a mail, which renders at send time from current data
 * (mail.md, "Sending"). The Mail module binds `Body\ActionMailComposer`; without a bound composer the sender
 * does not run. The address is asked for and the mail composed before the claim, so a problem of the
 * delivery's own (no address, a body that cannot render) fails it with no attempt; the send is after it.
 */
interface MailComposer
{
    /**
     * The addresses to send the delivery to, from current data: the registration's contact email and its
     * owner account's current address (owner ruling 2026-12-14, R621). The sender leaves a missing or
     * invalid (`is_email()`) address out, lists an address equal ignoring case once, and fails the
     * delivery only when no address is valid.
     *
     * @return list<string>
     * @throws RecipientUnavailable when the addresses cannot be determined (the delivery fails with its reason)
     */
    public function recipient(Delivery $delivery): array;

    /**
     * `$now` is the sender's moment for this run: the one clock the body's `time.now` reads.
     *
     * @param list<string> $to the valid addresses `recipient()` gave, after the sender's filtering
     * @throws BodyUnusable when the body cannot render for its own reason (the delivery fails with it)
     * @throws \Throwable when the mail cannot be rendered otherwise: an error, recorded after the claim
     */
    public function compose(Delivery $delivery, array $to, \DateTimeImmutable $now): MailMessage;
}
