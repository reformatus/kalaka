<?php

declare(strict_types=1);

namespace Kalaka\Portal\Api;

use Kalaka\Events\Api\Phase;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\RegistrationStatus;

/**
 * What the participant blocks show for one registration (Backend seam SB-1..SB-13). A read: building it
 * writes nothing and evaluates nothing. It never carries the secret or the cookie's value.
 *
 * `confirmation` and `payment` are set only while the status is `registered`; `transfer` only when the
 * transfer block may show (SB-4: registered, the event open, not awaiting an answer, some payer's balance above zero
 * after rounding, and the event's bank details set). `money` is the participant's money table, set for every
 * status (a withdrawn or removed registration keeps its rows and movements); it is read beside `payment`,
 * whose `lines` go when the blocks switch to it. `otherPayerMoney` is one `OtherPayerMoney` for each other payer
 * that has lines on the registration, in Ledger's payer order (`PayerKinds::payersOf()`: the declared order of the
 * kinds, never line order), empty when there is none or the registration is waitlisted (it shows only its state:
 * `showsDetails()`); otherwise, like `money`, read for every status, while `payment->otherPayers` stays
 * `registered` only. [UNAPPROVED N692] `can` is what the registrant may do now, and `cardPayment` the
 * latest card payment request (null for none, for a registration that is not registered, and while no provider
 * is contributed). `cardRefusal` is the code a refused no-script card payment post came back with, read once
 * by the active registration's page (null otherwise); `withdrawRefusal` is the same for a refused no-script
 * withdrawal post (`can.withdraw` is what the registrant may do now). `cardAmounts` is what a card payment may ask
 * for, set only while `can.payCard`. [UNAPPROVED N660]
 *
 * `depositApplies` says the event has a deposit (a threshold applies to this registration, confirmed or not);
 * `depositMissing` is the missing deposit the page offers and may be paid, null when there is none. Both are false
 * or null on a site without the deposit extension or on an event without a deposit, so every block reads as it did.
 */
final readonly class RegistrationStatusView
{
    /** @param list<OtherPayerMoney> $otherPayerMoney */
    public function __construct(
        public RegistrationKey $key,
        public Availability $availability,
        public string $eventName,
        public RegistrationStatus $status,
        public Phase $phase,
        public ?ConfirmationView $confirmation,
        public ?PaymentView $payment,
        public ?TransferDetails $transfer,
        public ParticipantMoney $money,
        public array $otherPayerMoney = [],
        public RegistrationCan $can = new RegistrationCan(),
        public ?CardPaymentView $cardPayment = null,
        public ?string $cardRefusal = null,
        public ?CardAmountsView $cardAmounts = null,
        public ?string $withdrawRefusal = null,
        public bool $depositApplies = false,
        public ?Money $depositMissing = null,
    ) {
    }

    /**
     * Whether the money table shows on the status page: the page's rule. An open event's registered, withdrawn
     * or removed registration shows it, except while a request awaits an answer (`payment` is set only while
     * registered): then the page shows no money table, confirmed or not (owner ruling 2026-12-16, #419). A
     * waitlisted registration shows none (nothing is payable until it is in), and a closed or archived event
     * shows nothing of the registration (SB-11).
     */
    public function showsMoney(): bool
    {
        return $this->availability === Availability::Open
            && $this->status !== RegistrationStatus::Waitlisted
            && ($this->payment === null || !$this->payment->awaitsAnswer);
    }

    /**
     * Whether the mail's money block shows its table: the mail's own rule, unchanged by #419. An open event's
     * registered, withdrawn or removed registration shows it, a waitlisted one none, and a closed or archived
     * event nothing; a request awaiting an answer does not hide it — whether the block is placed is the
     * template's choice (owner ruling 2026-12-16, #419).
     */
    public function showsMoneyInMail(): bool
    {
        return $this->availability === Availability::Open && $this->status !== RegistrationStatus::Waitlisted;
    }

    /**
     * The payment deadline as the status page shows it: the due day of `payment->paymentDue`, a calendar day in
     * the site time zone; null wherever the page shows no deadline line. The guards are the line's: the money
     * table must show on the page (`showsMoney()`: an open event, not waitlisted, no request awaiting an answer),
     * the payment read must exist, something must
     * be due, no request may await an answer and the event must have a payment-due N (`paymentDue` is already null
     * while an answer is awaited). The one rule of the page's line and of the mail key
     * `registration.payment_due`. On an event with a deposit a confirmed registration shows no
     * deadline line (D8).
     */
    public function paymentDeadlineDay(): ?string
    {
        if (
            !$this->showsMoney()
            || $this->payment === null
            || $this->payment->awaitsAnswer
            || $this->payment->paymentDue === null
            || $this->money->due === null
            || !$this->money->due->isPositive()
            || ($this->depositApplies && $this->confirmation !== null && $this->confirmation->confirmed)
        ) {
            return null;
        }

        return $this->payment->paymentDue->setTimezone(wp_timezone())->modify('-1 day')->format('Y-m-d');
    }
}
