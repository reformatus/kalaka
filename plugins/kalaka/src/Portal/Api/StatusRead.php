<?php

declare(strict_types=1);

namespace Kalaka\Portal\Api;

use Kalaka\Events\Api\Event;
use Kalaka\Events\Api\Events;
use Kalaka\Events\Api\EventState;
use Kalaka\Events\Api\Phase;
use Kalaka\Foundation\Api\Decision\Decisions;
use Kalaka\Foundation\Api\Entry\Boundary;
use Kalaka\Foundation\Api\Money\Currency;
use Kalaka\Foundation\Api\LoadState;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Foundation\Api\UseCase\Runner;
use Kalaka\Ledger\Api\Balances;
use Kalaka\Ledger\Api\Ledger;
use Kalaka\Ledger\Api\Payer;
use Kalaka\Ledger\Api\PayerKinds;
use Kalaka\Ledger\Api\PayerSummary;
use Kalaka\Ledger\Api\Summary;
use Kalaka\Payments\Api\CardAmountLimits;
use Kalaka\Payments\Api\PaymentProviderInput;
use Kalaka\Payments\Api\PaymentProviders;
use Kalaka\Payments\Api\PaymentsInFlight;
use Kalaka\Portal\CardRefusalState;
use Kalaka\Portal\LineLabels;
use Kalaka\Portal\WithdrawRefusalState;
use Kalaka\Pricing\Api\BlockedMoney;
use Kalaka\Pricing\Api\ConfirmationRule;
use Kalaka\Pricing\Api\ConfirmationThresholds;
use Kalaka\Pricing\Api\Confirmations;
use Kalaka\Registrations\Api\RegistrationFacts;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\Registrations;
use Kalaka\Registrations\Api\RegistrationStatus;
use Kalaka\Registrations\Api\StatusAct;

/**
 * The read behind the participant blocks: one registration's status, phase, confirmation, money and
 * transfer details, composed from the module Apis (one statement each) and the clock. It writes nothing
 * and never evaluates.
 *
 * `money` is read for every status, the registration's own money table beside the totals of `payment`.
 * `otherPayerMoney` follows the same rule as `money` and no more: one table for each other payer with lines, for
 * every status that shows its details (`RegistrationStatus::showsDetails()`: all but waitlisted, which shows only
 * its state, so the list is empty there), because each table mirrors the participant's (a withdrawn registration
 * keeps its rows and movements on both sides). `money` itself is not gated in the read, the markup shows a
 * waitlisted registration its state alone; the new list is gated here in the read. The list's order is Ledger's
 * payer order (the `PayerKinds` declared order, then payers without a kind), never the order of the lines.
 * `payment->otherPayers` keeps its own rule (registered only). The payers come from `PayerKinds::payersOf()`
 * over one `entriesOf()` statement, so the set agrees with the money tab's; each payer with lines then costs
 * one statement (and its owed lines' names), a registration with no other payer costs the one `entriesOf()`
 * statement. [UNAPPROVED N692]
 *
 * Whether the registration is confirmed comes from Pricing's `Confirmations`. Whether a request awaits an answer
 * is computed (`RegistrationFacts::awaitsAnswer`), never read from a stored hold: it replaces the old payment
 * hold.
 *
 * The read also says what the registrant may do now (`can`): the card payment's rule and the participant's own
 * withdrawal's, the latter ending when registration closes (N661).
 */
final class StatusRead
{
    private readonly MoneyRead $money;

    /** @var array<int, bool> whether the event's money is blocked, read once per instance */
    private array $blocked = [];

    public function __construct(
        private readonly Registrations $registrations = new Registrations(),
        private readonly Events $events = new Events(),
        private readonly Decisions $decisions = new Decisions(),
        private readonly Ledger $ledger = new Ledger(),
        private readonly LineLabels $labels = new LineLabels(),
        ?MoneyRead $money = null,
        private readonly PaymentProviders $providers = new PaymentProviders(),
        private readonly PaymentsInFlight $inFlight = new PaymentsInFlight(),
        private readonly PayerKinds $payerKinds = new PayerKinds(),
        private readonly BlockedMoney $blockedMoney = new BlockedMoney(),
    ) {
        $this->money = $money ?? new MoneyRead(labels: $labels);
    }

    /** The active registration's view, or null when there is none (or it no longer exists). */
    public function forActive(): ?RegistrationStatusView
    {
        $key = ActiveRegistration::current();

        // The one-shot refusals of a card payment or a withdrawal form post are shown by the page that follows
        // it, never by a mail.
        return $key === null ? null : $this->read($key, CardRefusalState::code(), WithdrawRefusalState::code());
    }

    /** The registration's view, or null when it or its event does not exist. */
    public function of(RegistrationKey $key): ?RegistrationStatusView
    {
        return $this->read($key, null, null);
    }

    private function read(
        RegistrationKey $key,
        ?string $cardRefusal,
        ?string $withdrawRefusal,
    ): ?RegistrationStatusView {
        $registration = $this->registrations->find($key);
        $event = $registration === null ? null : $this->events->find($key->eventId);
        if ($registration === null || $event === null) {
            return null;
        }
        $availability = self::availability($event);

        $confirmation = null;
        $payment = null;
        $transfer = null;
        $can = new RegistrationCan();
        $card = null;
        $amounts = null;
        $depositApplies = false;
        $depositMissing = null;
        $others = $registration->status->showsDetails() ? $this->otherPayerMoney($key, $event->currency) : [];
        if ($registration->status->isLive()) {
            $now = Runner::current()->clock()->now();
            $decisions = $this->decisions->currentOf($key);
            $confirmed = Confirmations::confirmedIn($decisions);
            $confirmation = new ConfirmationView(
                $confirmed,
                $decisions[ConfirmationRule::KIND]->effectiveAt ?? null
            );
            $facts = $this->registrations->factsOf($key, $event, $now);
            $awaits = $facts !== null && $facts->awaitsAnswer === true;
            $summary = $this->ledger->summaryOf($key);
            $payment = $this->payment($event, $confirmed, $awaits, $now, $facts?->paymentDue(), $summary);
            // One balance read per status read: the rule's input is the balance, never the display summary.
            $balances = $this->ledger->balancesOf($key);
            $balance = $balances->of(Payer::PARTICIPANT, $event->currency);
            $threshold = $facts === null ? null : $this->threshold($facts, $summary, $event, $now);
            $depositApplies = $availability === Availability::Open && $threshold !== null;
            $depositMissing = $this->missingDeposit(
                $threshold,
                $summary,
                $balance,
                $event->currency,
                $registration->status,
                $confirmed,
                $awaits,
                $availability
            );
            $transfer = $this->transfer(
                $key,
                $event,
                $availability,
                $payment,
                $balances,
                $others,
                $depositMissing
            );
            [$can, $card, $amounts] = $this->card(
                $key,
                $event,
                $availability,
                $payment,
                $balance,
                $depositMissing
            );
        }
        $can = $this->withdrawCan($registration->status, $event, $can);

        return new RegistrationStatusView(
            $key,
            $availability,
            $event->name,
            $registration->status,
            self::phase($registration->status, $confirmation !== null && $confirmation->confirmed),
            $confirmation,
            $payment,
            $transfer,
            $this->money->of($key, $event->currency),
            $others,
            $can,
            $card,
            $cardRefusal,
            $amounts,
            $withdrawRefusal,
            $depositApplies,
            $depositMissing,
        );
    }

    /**
     * What the registrant may withdraw now, beside the card payment's `can` of the read above. The participant's
     * own withdrawal ends when registration closes (N661), so `withdraw` is false then and
     * `withdrawUnavailable` says why.
     */
    private function withdrawCan(RegistrationStatus $status, Event $event, RegistrationCan $can): RegistrationCan
    {
        $allowed = LoadState::current()->isOpen() && StatusAct::Withdraw->allowedFrom($status);
        $closed = $allowed && $event->registrationHasClosed(Runner::current()->clock()->now());

        return new RegistrationCan(
            $can->payCard,
            $allowed && !$closed,
            $closed ? RegistrationCan::WITHDRAW_REGISTRATION_CLOSED : null
        );
    }

    /**
     * One table for each payer other than the participant that has lines, in Ledger's payer order
     * (`PayerKinds::payersOf()`, the declared order of the kinds), not line order.
     * [UNAPPROVED N692]
     *
     * @return list<OtherPayerMoney>
     */
    private function otherPayerMoney(RegistrationKey $key, Currency $currency): array
    {
        $entries = $this->ledger->entriesOf($key);
        $withLines = [];
        foreach ($entries as $entry) {
            $withLines[$entry->payer] = true;
        }
        unset($withLines[Payer::PARTICIPANT]);
        if ($withLines === []) {
            return [];
        }

        $tables = [];
        foreach ($this->payerKinds->payersOf($key, $entries, true) as $payer => $label) {
            if (isset($withLines[$payer])) {
                $tables[] = new OtherPayerMoney($payer, $label ?? $payer, $this->money->of($key, $currency, $payer));
            }
        }

        return $tables;
    }

    /**
     * What the participant can pay now, by the one rule of what is payable (`PayableNow`): null unless the
     * registration is registered. The participant's balance only: another payer's debt never counts here.
     */
    public function payableNow(RegistrationKey $key): ?Money
    {
        $registration = $this->registrations->find($key);
        $event = $registration === null ? null : $this->events->find($key->eventId);
        if (
            $registration === null
            || $event === null
            || $registration->status !== RegistrationStatus::Registered
            || $this->blocked($key->eventId)
        ) {
            return null;
        }
        $facts = $this->registrations->factsOf($key, $event, Runner::current()->clock()->now());
        $balance = $this->ledger->balancesOf($key)->of(Payer::PARTICIPANT, $event->currency);
        $availability = self::availability($event);

        return PayableNow::amount($availability, $facts !== null && $facts->awaitsAnswer, $balance);
    }

    /** Whether the event's money is blocked (money.md, "Materializer"): no card payment starts, and no amount is offered. */
    private function blocked(int $eventId): bool
    {
        return $this->blocked[$eventId] ??= $this->blockedMoney->isBlocked($eventId);
    }

    /**
     * Card payment: whether it can be started (the one payable rule and a provider that accepts the currency) and
     * the latest request. A provider is an outside point: one that throws is reported and read as not there, never
     * breaking the page.
     *
     * @return array{RegistrationCan, ?CardPaymentView, ?CardAmountsView}
     */
    private function card(
        RegistrationKey $key,
        Event $event,
        Availability $availability,
        PaymentView $payment,
        Money $balance,
        ?Money $missingDeposit,
    ): array {
        $provider = $this->providers->active();
        if ($provider === null) {
            return [new RegistrationCan(), null, null];
        }
        try {
            $full = PayableNow::amount($availability, $payment->awaitsAnswer, $balance);
            $payable = $full !== null;
            $lookup = PaymentProviderInput::forLookup($key, $event->currency);
            $latest = $provider->latestOf($lookup);
            // Not while a request is in flight (the start's own rule): a failed or pending one is never paid, so
            // the next start replaces it. A blocked event offers no card payment at all (money.md, "Materializer").
            $idle = !$this->inFlight->is($provider, $key, $latest);
            $can = new RegistrationCan(
                $payable && $idle && $provider->accepts($lookup) && !$this->blocked($key->eventId)
            );
            $amounts = null;
            if ($can->payCard && $full !== null) {
                // One rule for the page and the endpoint; the advance is the missing deposit while it is smaller
                // than what is payable and at least the minimum.
                $limits = CardAmountLimits::of($full);
                $advance = $missingDeposit !== null
                    && $missingDeposit->isLessThan($full)
                    && !$missingDeposit->isLessThan($limits->min)
                        ? $missingDeposit
                        : null;
                $amounts = new CardAmountsView($full, $advance, $limits->min, $limits->max);
            }

            return [$can, $latest === null ? null : new CardPaymentView($latest->state, $latest->since), $amounts];
        } catch (\Throwable $e) {
            Boundary::report('Card payment state of ' . $provider->id(), $e);

            return [new RegistrationCan(), null, null];
        }
    }

    private static function availability(Event $event): Availability
    {
        return match ($event->state()) {
            EventState::Published => Availability::Open,
            EventState::Archived => Availability::Archived,
            default => Availability::EventClosed,
        };
    }

    private static function phase(RegistrationStatus $status, bool $confirmed): Phase
    {
        return match ($status) {
            RegistrationStatus::Waitlisted => Phase::Waitlisted,
            RegistrationStatus::Withdrawn => Phase::Withdrawn,
            RegistrationStatus::Removed => Phase::Removed,
            RegistrationStatus::Registered => $confirmed ? Phase::Confirmed : Phase::AwaitingPayment,
        };
    }

    private function payment(
        Event $event,
        bool $confirmed,
        bool $awaits,
        \DateTimeImmutable $now,
        ?\DateTimeImmutable $due,
        Summary $summary,
    ): PaymentView {
        $participant = self::amounts($summary->of(Payer::PARTICIPANT, $event->currency));
        $others = [];
        foreach ($summary->payers() as $payer => $amounts) {
            if ($payer !== Payer::PARTICIPANT) {
                $others[$payer] = self::amounts($amounts);
            }
        }

        // Overdue only while something is still payable, the same rule as the deadline line (SB-3).
        $owes = $participant->balance->roundedUpToPayableUnit()->isPositive();
        $overdue = $owes && !$confirmed && !$awaits && $due !== null && $now >= $due;

        return new PaymentView($participant, $others, $awaits, $due, $overdue);
    }

    /**
     * SB-4: registered, the event open, not awaiting an answer, bank details set, and some payer's balance above
     * zero after rounding up. Each payer is rounded on its own, so one payer's overpayment never lowers what another
     * owes. Wider than `PayableNow`, which stays the participant's: online payment covers its lines only.
     *
     * While a missing deposit is smaller than the participant's balance, the details carry it too, and
     * `MoneyWords::transferAmounts()` shows the participant's row as „Foglaló" and „Teljes összeg".
     *
     * @param list<OtherPayerMoney> $others
     */
    private function transfer(
        RegistrationKey $key,
        Event $event,
        Availability $availability,
        PaymentView $payment,
        Balances $balances,
        array $others,
        ?Money $missingDeposit,
    ): ?TransferDetails {
        $beneficiary = trim((string) $event->transferBeneficiary);
        $account = trim((string) $event->transferAccount);
        if ($availability !== Availability::Open || $payment->awaitsAnswer || $beneficiary === '' || $account === '') {
            return null;
        }
        $payers = [[Payer::PARTICIPANT, null]];
        foreach ($others as $other) {
            $payers[] = [$other->payer, $other->label];
        }
        $amounts = [];
        foreach ($payers as [$payer, $label]) {
            $amount = $balances->of($payer, $event->currency)->roundedUpToPayableUnit();
            if ($amount->isPositive()) {
                $amounts[] = new TransferAmount($label, $amount);
            }
        }
        if ($amounts === []) {
            return null;
        }
        $balance = $balances->of(Payer::PARTICIPANT, $event->currency);
        $advance = $missingDeposit !== null && $missingDeposit->isLessThan($balance) ? $missingDeposit : null;
        $prefix = trim((string) $event->transferReferencePrefix);

        return new TransferDetails(
            $beneficiary,
            $account,
            $amounts,
            $prefix === '' ? $key->code : $prefix . ' ' . $key->code,
            $advance,
        );
    }

    private static function amounts(PayerSummary $summary): PayerAmounts
    {
        return new PayerAmounts($summary->payer, $summary->charged, $summary->paid, $summary->balance);
    }

    /** What every payer was charged together, from the ledger's summary. */
    private static function charged(Summary $summary, Currency $currency): Money
    {
        $charged = Money::zero($currency);
        foreach ($summary->payers() as $payer) {
            $charged = $charged->plus($payer->charged);
        }

        return $charged;
    }

    /**
     * The registration-wide threshold the components set, or null when none does. A component is inside code: one
     * that throws is reported and read as absent, so the page never breaks on it (the evaluation flags it as any
     * failing component).
     */
    private function threshold(
        RegistrationFacts $facts,
        Summary $summary,
        Event $event,
        \DateTimeImmutable $now,
    ): ?Money {
        try {
            return ConfirmationThresholds::registered(
                $facts,
                self::charged($summary, $event->currency),
                $now
            );
        } catch (\Throwable $failure) {
            Boundary::report('Confirmation threshold of the status read', $failure);

            return null;
        }
    }

    /** What every payer paid together, from the ledger's summary. */
    private static function paid(Summary $summary, Currency $currency): Money
    {
        $paid = Money::zero($currency);
        foreach ($summary->payers() as $payer) {
            $paid = $paid->plus($payer->paid);
        }

        return $paid;
    }

    /**
     * The missing deposit (AC6): what the threshold still needs of every payer's payments together, rounded up to
     * the payable unit, capped at the participant's balance rounded up the same way (none when that is not
     * positive), so it is always an amount a card payment accepts. None when no
     * threshold applies, the registration is not `registered`, is confirmed or awaits an answer, the event is not
     * open, or nothing is missing. The owed total is the ledger summary's, never a fee composition: the page reads no
     * composition.
     */
    private function missingDeposit(
        ?Money $threshold,
        Summary $summary,
        Money $balance,
        Currency $currency,
        RegistrationStatus $status,
        bool $confirmed,
        bool $awaits,
        Availability $availability,
    ): ?Money {
        if (
            $threshold === null
            || $status !== RegistrationStatus::Registered
            || $confirmed
            || $awaits
            || $availability !== Availability::Open
        ) {
            return null;
        }
        $missing = $threshold->minus(self::paid($summary, $currency));
        if (!$missing->isPositive()) {
            return null;
        }
        $missing = $missing->roundedUpToPayableUnit();
        $balance = $balance->roundedUpToPayableUnit();
        if (!$balance->isPositive()) {
            return null;
        }

        return $missing->isGreaterThan($balance) ? $balance : $missing;
    }
}
