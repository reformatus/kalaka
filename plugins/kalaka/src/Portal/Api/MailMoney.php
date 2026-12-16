<?php

declare(strict_types=1);

namespace Kalaka\Portal\Api;

use Kalaka\Ledger\Api\Ledger;
use Kalaka\Ledger\Api\LineKind;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Mail\Api\PaymentRecordedLines;
use Kalaka\Portal\MailMarkup;
use Kalaka\Portal\MoneyWords;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\RegistrationStatus;

/**
 * What a mail reads of the money (mail.md, "Content"): the money tables — the participant's and each other payer's —
 * and the transfer block as mail markup, and the words of one money movement, all through the same read as the
 * page (`StatusRead`, `MoneyRead`) at send time. The money block and `paid_in_full` follow the mail's own rule
 * (`RegistrationStatusView::showsMoneyInMail()`), which still shows the table while a request awaits an answer;
 * the page hides it then (owner ruling 2026-12-16, #419). Plain reads: nothing here writes,
 * and no access rule applies (the mail goes to the registration's own contact).
 */
final class MailMoney
{
    public function __construct(
        private readonly StatusRead $status = new StatusRead(),
        private readonly Ledger $ledger = new Ledger(),
    ) {
    }

    /**
     * The money tables in mail markup: the participant's, then each other payer's under its label, stacked (owner
     * ruling 2026-11-30: a mail shows the congregation's table too, never side by side). Empty when the registration
     * or its event does not exist, and wherever the mail's rule shows no money table
     * (`RegistrationStatusView::showsMoneyInMail()`: a waitlisted registration has none). While a request awaits
     * an answer the table still renders — whether the block is placed is the template's choice, and the status
     * page's hiding it changes nothing here (owner ruling 2026-12-16, #419).
     */
    public function table(RegistrationKey $key): string
    {
        $view = $this->status->of($key);

        return $view === null || !$view->showsMoneyInMail()
            ? ''
            : MailMarkup::tables($view->money, $view->otherPayerMoney);
    }

    /** The transfer block in mail markup; empty exactly where the page's transfer block renders nothing (SB-4). */
    public function transfer(RegistrationKey $key): string
    {
        $transfer = $this->status->of($key)?->transfer;

        return $transfer === null ? '' : MailMarkup::transfer($transfer);
    }

    /**
     * The payment deadline as the page shows it, the due day `YYYY-MM-DD`, or null where the page shows no deadline
     * line: the one rule `RegistrationStatusView::paymentDeadlineDay()`, read through the page's own read at send
     * time, for the mail key `registration.payment_due`. [UNAPPROVED N1800]
     */
    public function paymentDeadlineDay(RegistrationKey $key): ?string
    {
        return $this->status->of($key)?->paymentDeadlineDay();
    }

    /**
     * What the registration still needs to pay now, for the mail key `registration.amount_needed` (D3): the missing
     * deposit on an event with a deposit, otherwise the participant's balance rounded up to the payable unit. None
     * where the page offers nothing: not `registered`, confirmed, an answer awaited, the event not open, or nothing
     * to pay. The same status read as the page, so the mail and the page agree.
     */
    public function amountNeeded(RegistrationKey $key): ?Money
    {
        $view = $this->status->of($key);
        if (
            $view === null
            || !$view->showsMoneyInMail()
            || $view->status !== RegistrationStatus::Registered
            || ($view->confirmation !== null && $view->confirmation->confirmed)
            || $view->payment === null
            || $view->payment->awaitsAnswer
        ) {
            return null;
        }
        if ($view->depositApplies) {
            return $view->depositMissing;
        }
        $amount = $view->payment->participant->balance->roundedUpToPayableUnit();

        return $amount->isPositive() ? $amount : null;
    }

    /**
     * Whether nothing is left to pay for the mail key `registration.paid_in_full`: the status page's own
     * last row of every money table (`MoneyRead`: `due` is set unless the payer overpaid, and is zero when
     * settled; below one fillér counts as zero, money.md "Amounts"). True when the participant's and every
     * other payer's table has no positive `due` — the registration as a whole, not the participant's payer
     * alone — and false while any payer still owes. Unlike `amountNeeded()` it does not
     * stop at confirmation: a registration confirmed by its deposit alone still owes the rest. Null where
     * the mail's rule shows no money table (`RegistrationStatusView::showsMoneyInMail()`: no view, a waitlisted
     * registration, a closed or archived event); a registration with no charges has a
     * zero `due` on every table and reads true. While a request awaits an answer it still reads yes/no as
     * before, although the status page shows no money table then (owner ruling 2026-12-16, #419).
     */
    public function paidInFull(RegistrationKey $key): ?bool
    {
        $view = $this->status->of($key);
        if ($view === null || !$view->showsMoneyInMail()) {
            return null;
        }
        if (self::owes($view->money)) {
            return false;
        }
        foreach ($view->otherPayerMoney as $other) {
            if (self::owes($other->money)) {
                return false;
            }
        }

        return true;
    }

    /** Whether a payer's money table still shows an amount due (its last row, `Még fizetendő`). */
    private static function owes(ParticipantMoney $money): bool
    {
        return $money->due !== null && $money->due->isPositive();
    }

    /**
     * The movement a payment or a refund line of the participant is, as the table lists it, with its method's ID;
     * null for any other line, a correction or another payer's line included (a correction sends no "payment
     * recorded" mail, so it reads as none).
     */
    public function movement(RegistrationKey $key, int $lineId): ?MailMovement
    {
        foreach ($this->ledger->entriesOf($key) as $entry) {
            if ($entry->id !== $lineId) {
                continue;
            }
            if (!PaymentRecordedLines::announces($entry->kind, $entry->payer, $entry->correction)) {
                return null;
            }
            $row = MoneyRead::movement($entry);

            $methodId = $entry->kind->carriesMethod()
                ? $entry->method?->value
                : ($entry->kind === LineKind::Coupon ? 'coupon' : 'online');

            return new MailMovement($row, $methodId);
        }

        return null;
    }

    /** A movement's type word as the table shows it: „Befizetés”, „Visszafizetés” or „Korrekció”. */
    public static function typeWord(MovementType $type): string
    {
        return MoneyWords::typeOf($type);
    }
}
