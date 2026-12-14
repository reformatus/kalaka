<?php

declare(strict_types=1);

namespace Kalaka\Mail\Body;

use Kalaka\Events\Api\AccountMode;
use Kalaka\Events\Api\Events;
use Kalaka\Forms\Api\DateText;
use Kalaka\Forms\Api\EventValues;
use Kalaka\Forms\Api\FormDefinition;
use Kalaka\Forms\Api\Forms;
use Kalaka\Forms\Api\Value;
use Kalaka\Forms\Api\ValueContext;
use Kalaka\Forms\Api\Values;
use Kalaka\Forms\Api\ValueType;
use Kalaka\Foundation\Api\Error\SystemFailure;
use Kalaka\Foundation\Api\Money\MoneyText;
use Kalaka\Mail\RecipientUnavailable;
use Kalaka\Portal\Api\MailMoney;
use Kalaka\Portal\Api\MovementType;
use Kalaka\Registrations\Api\Accounts;
use Kalaka\Registrations\Api\RegistrationFacts;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\RegisteredBy;
use Kalaka\Registrations\Api\Registrations;
use Kalaka\Registrations\Api\RegistrationStatus;
use Kalaka\Registrations\Api\SecretLinks;

/**
 * A mail's value context: the recipient, the registration and its event (events-and-forms.md, "Values and
 * conditions"), from current data. The event's keys are `EventValues::of()`, as in a form. The
 * registration's fields are the event's participant fields: a key that only another form of the event holds
 * reads as none. The recipient comes from the marked fields of
 * the slot form (the form of the first submission). It reads WordPress posts, so it runs outside any use case.
 *
 * The owner account's keys (S15, owner ruling 2026-11-16; true, false and null apart, owner ruling 2026-11-18):
 * `account.unverified`, a choice: `yes` while the registration's owner is an account Kaláka created whose
 * password was never set, `no` for an owner who is verified (a social sign-up among them), none for a guest's
 * registration or for an event whose account mode is `off` (no account step, no account facts), or a recipient
 * other than the account's own address. The texts of yes and no are „Igen” and „Nem” (`EventValues::yesNo()`). And
 * `account.password_link`, that account's set-password link, made when the mail is rendered
 * (`Registrations\Api\Accounts::passwordLink()`; the newest link wins), and only for a body that reads it; it is
 * none wherever `account.unverified` is not `yes`, so a link to set someone's password never goes to another
 * address. The link carries the slot form's marker, so the login after the password is set lands on the
 * account's registration as any other login does, the form being only its fallback (OP1, owner 2026-11-17 and
 * the 2026-11-30 login-landing ruling).
 *
 * The page link (the 2026-11-10 decision, "link to page X"): the key `page_<ID>.link` is the registrant's own
 * secret link on the published page with that ID, so following it makes the registration active there (signing
 * in alone sets none: SB-12). The page is part of the key, so a key is declared only for a page the body places
 * and that is published now; any other is an undeclared key, `BodyUnusable` at send time (a page unpublished or
 * deleted after the mail was queued fails that delivery without pausing). Made only for a body that places it.
 *
 * The payment deadline, `registration.payment_due`: a date, the due day the status page shows (the end of
 * `PaymentView::paymentDue` minus one day in the site time zone), or none wherever the page shows no deadline
 * line: no payment-due N, a request awaiting an answer, nothing due, a withdrawn or removed registration with a
 * fee still due, a waitlisted registration or a closed event. It is the page's one rule,
 * `RegistrationStatusView::paymentDeadlineDay()`, through `Portal\Api\MailMoney`, and made only for a body that
 * mentions the key (an inline value or a condition), so a mail that never reads it costs no status read.
 * [UNAPPROVED N1800]
 *
 * The amount still needed, `registration.amount_needed`: a number with its money text (D3), the missing deposit on
 * an event with a deposit and otherwise the participant's balance rounded up, and none where the page offers
 * nothing. Made through `Portal\Api\MailMoney` too, and only for a body that mentions it.
 *
 * Whether the registration is paid in full, `registration.paid_in_full`: a choice of `yes` or `no`, with no
 * display text, like `from_waitlist`, for a condition in the "payment recorded" mail. It is the status page's
 * own last money row across every payer's table (`Portal\Api\MailMoney::paidInFull()`), never the emptiness
 * of `registration.amount_needed` (which is also none once the registration is confirmed, so a deposit alone
 * on an event where the deposit confirms would read as paid in full). Made through `MailMoney` too, and only
 * for a body that mentions the key.
 */
final class MailValues
{
    public const RECIPIENT_EMAIL = 'recipient.email';
    public const RECIPIENT_NAME = 'recipient.name';
    public const CODE = 'registration.code';
    public const STATUS = 'registration.status';
    public const LINK = 'registration.link';

    /** [UNAPPROVED N1800] the status page's shown payment deadline, a date, or none where it shows no deadline. */
    public const PAYMENT_DUE = 'registration.payment_due';

    /**
     * What the registration still needs to pay now, a number with its money text (D3): the missing deposit on an
     * event with a deposit, otherwise the participant's balance; none where the page offers nothing.
     */
    public const AMOUNT_NEEDED = 'registration.amount_needed';

    /**
     * Whether nothing is left to pay on the registration (every payer's money table):
     * a choice of `yes` or `no`, with no display text, like `from_waitlist`; none where the status page
     * shows no money table.
     */
    public const PAID_IN_FULL = 'registration.paid_in_full';

    /** The day count of the reminder row going out (D5): a number with its text; declared for the payment reminder only. */
    public const REMINDER_DAYS = 'reminder.days_before';
    public const ACCOUNT_UNVERIFIED = 'account.unverified';
    public const ACCOUNT_PASSWORD_LINK = 'account.password_link';

    /** [UNAPPROVED T75] the page-link key's shape: `page_<ID>.link`, the ID of a published page. */
    private const PAGE_LINK = '/\Apage_([1-9][0-9]{0,18})\.link\z/D';

    /**
     * Whether the registration was admitted from the waitlist: a choice of `yes` or `no`, with no display text,
     * for a condition in the "registered" mail, which admission sends too (owner 2026-11-16): `yes` while the
     * registration last became `registered` by a staff admission (`RegisteredBy::Admission`), else `no`.
     */
    public const FROM_WAITLIST = 'registration.from_waitlist';

    /**
     * Whether a request of the registration awaits an answer now: a choice of `yes` or `no`, with no display
     * text, like `from_waitlist`, for a condition in the "answered" mail (a body can tell an answer that
     * settles every request from one that leaves another open). The same key and value as the form's fact
     * (`RegistrationFacts::AWAITS_ANSWER`), read at send time. [UNAPPROVED N86]
     */
    public const AWAITS_ANSWER = RegistrationFacts::AWAITS_ANSWER;

    /**
     * The money movement behind a "payment recorded" mail, read from its cause, the ledger line (owner topic 15, Q7).
     * `payment.amount` is the amount without a sign; `payment.direction` a choice of `in` or `out`, with the text
     * „Befizetés” or „Visszafizetés”; `payment.method` a choice, the method's word („Átutalás”, „Készpénz”,
     * „Bankkártya”, „Online” or „Kupon”); `payment.date` the value day, as the date sentences of a page read.
     * They are declared in every mail and none outside "payment recorded". [UNAPPROVED T6]
     */
    public const PAYMENT_AMOUNT = 'payment.amount';
    public const PAYMENT_DIRECTION = 'payment.direction';
    public const PAYMENT_METHOD = 'payment.method';
    public const PAYMENT_DATE = 'payment.date';

    public function __construct(
        private readonly Registrations $registrations = new Registrations(),
        private readonly SecretLinks $links = new SecretLinks(),
        private readonly Forms $forms = new Forms(),
        private readonly Events $events = new Events(),
        private readonly Accounts $accounts = new Accounts(),
        private readonly MailMoney $money = new MailMoney(),
    ) {
    }

    /**
     * Whether a body places the set-password link: an inline value or a `kalaka/value` binding naming
     * `account.password_link`, as the engine's value walk finds them (a condition naming it is not a value).
     * The save check of the "Jelentkezés rögzítve" mail asks it (S15).
     */
    public static function readsPasswordLink(string $content): bool
    {
        return in_array(self::ACCOUNT_PASSWORD_LINK, (new Values())->placedKeys($content), true);
    }

    /**
     * The IDs of the pages whose link a body places (`page_<ID>.link`), as the engine's value walk finds
     * them; whether such a page exists and is published is `types()`'s.
     *
     * @return list<int>
     */
    public static function pageLinks(string $content): array
    {
        $ids = [];
        foreach ((new Values())->placedKeys($content) as $key) {
            if (preg_match(self::PAGE_LINK, $key, $parts) === 1) {
                $ids[(int) $parts[1]] = (int) $parts[1];
            }
        }

        return array_values($ids);
    }

    /**
     * The keys and types a mail of the event may read: the context's keys, as `context()` declares them, and
     * the page links `$content` places that point at a page published now (`page_<ID>.link`). A
     * body is checked against them at save (`BodyCheck`) and again before the claim, in `MailRenderer`
     * (a failure there is `BodyUnusable`).
     *
     * @return array<string, ValueType>
     */
    public function types(int $eventId, string $content = '', bool $reminder = false): array
    {
        return [
            ...array_map(
                static fn (Value $value): ValueType => $value->type,
                $this->forms->participantValues($eventId, [])
            ),
            ...EventValues::TYPES,
            self::RECIPIENT_EMAIL => ValueType::Text,
            self::RECIPIENT_NAME => ValueType::Text,
            self::CODE => ValueType::Text,
            self::STATUS => ValueType::Choice,
            self::LINK => ValueType::Text,
            self::PAYMENT_DUE => ValueType::Date,
            self::AMOUNT_NEEDED => ValueType::Number,
            self::PAID_IN_FULL => ValueType::Choice,
            ...($reminder ? [self::REMINDER_DAYS => ValueType::Number] : []),
            self::FROM_WAITLIST => ValueType::Choice,
            self::AWAITS_ANSWER => ValueType::Choice,
            self::ACCOUNT_UNVERIFIED => ValueType::Choice,
            self::ACCOUNT_PASSWORD_LINK => ValueType::Text,
            self::PAYMENT_AMOUNT => ValueType::Number,
            self::PAYMENT_DIRECTION => ValueType::Choice,
            self::PAYMENT_METHOD => ValueType::Choice,
            self::PAYMENT_DATE => ValueType::Date,
            ...array_fill_keys(
                array_map(
                    static fn (int $page): string => 'page_' . $page . '.link',
                    array_values(array_filter(self::pageLinks($content), self::isPublishedPage(...)))
                ),
                ValueType::Text
            ),
        ];
    }

    /**
     * The participant fields of the event whose value is a path (`PathFieldType`,
     * the congregation field): a mail's condition reads them with `contains`, never `equals`, as a form's
     * does. Checked with `types()`.
     *
     * @return list<string>
     */
    public function paths(int $eventId): array
    {
        return $this->forms->pathKeys($eventId);
    }

    /**
     * The registration's contact email; null when its contact-email field has no answer. The sender asks for
     * it before the claim, so a data problem is a `RecipientUnavailable`, never another exception.
     *
     * @throws RecipientUnavailable no registration or first submission (`no_registration`), or a slot form
     *         that is unpublished now or whose submitted version has a problem (`no_recipient_form`)
     */
    public function recipient(RegistrationKey $key): ?string
    {
        $record = $this->read($key);
        if ($record === null) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a machine code, never output
            throw new RecipientUnavailable(RecipientUnavailable::NO_REGISTRATION);
        }
        try {
            $definition = $this->definition($record);
        } catch (SystemFailure) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a machine code, never output
            throw new RecipientUnavailable(RecipientUnavailable::NO_RECIPIENT_FORM);
        }
        $field = $this->marked($definition, true);
        $email = $field === null ? null : ($record['values'][$field] ?? null);

        return $email === null || $email === '' ? null : $email;
    }

    /**
     * @param \DateTimeImmutable $now the moment `time.now` reads: the sender's, passed down
     * @param bool $passwordLink whether the body reads `account.password_link`: only then is a link made
     * @param list<int> $pages the pages whose link the body places (`pageLinks()`): only those links are made
     * @param ?int $lineId the ledger line that caused a "payment recorded" mail: the `payment.*` keys read it
     * @param bool $paymentDue whether the body mentions `registration.payment_due`: only then is the status page's
     *        deadline read (one `StatusRead`), else the key is none and no read runs
     * @param bool $amountNeeded whether the body mentions `registration.amount_needed`: only then is the status
     *        page's read made, else the key is none and no read runs
     * @param bool $paidInFull whether the body mentions `registration.paid_in_full`: only then is the status
     *        page's read made, else the key is none and no read runs
     * @throws SystemFailure no such registration (`no_registration`) or event (`no_event`), a slot form that
     *         is not usable now, or a field of a type no longer contributed
     */
    public function context(
        RegistrationKey $key,
        \DateTimeImmutable $now,
        bool $passwordLink = false,
        array $pages = [],
        ?int $lineId = null,
        bool $paymentDue = false,
        bool $amountNeeded = false,
        bool $paidInFull = false,
        ?int $reminderDays = null,
    ): ValueContext {
        $record = $this->read($key);
        $link = $this->links->url($key, home_url('/'));
        if ($record === null || $link === null) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a problem code and a key, never output
            throw new SystemFailure('no_registration ' . $key->eventId . ' ' . $key->code);
        }
        $event = $this->events->find($key->eventId);
        if ($event === null) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a problem code and an ID, never output
            throw new SystemFailure('no_event ' . $key->eventId);
        }
        // The registration's own facts (code, status and its word, awaits_answer) come from the one builder.
        $facts = $this->registrations->factsOf($key, $event, $now);
        if ($facts === null) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a problem code and a key, never output
            throw new SystemFailure('no_registration ' . $key->eventId . ' ' . $key->code);
        }
        $definition = $this->definition($record);
        $email = $this->marked($definition, true);
        $name = $this->marked($definition, false);
        $recipient = $email === null ? '' : ($record['values'][$email] ?? '');
        $read = $this->registrations->find($key);
        $owner = $read?->ownerUserId;
        $fromWaitlist = $read?->registeredBy === RegisteredBy::Admission;
        // True, false and null stay apart (owner ruling 2026-11-18): none unless the event has an account step (mode
        // not `off`: no account step, no account facts), the registration has an owner and the recipient is the
        // owner's own address, then yes (unverified) or no (verified).
        $unverified = $event->accountMode !== AccountMode::Off
            && $owner !== null
            && $this->ownAddress($owner, $recipient)
                ? $this->accounts->isUnverified($owner)
                : null;
        $setPassword = $unverified === true && $passwordLink
            ? $this->accounts->passwordLink($owner, $record['form_id'])
            : null;

        $pageLinks = [];
        foreach ($pages as $page) {
            $url = self::isPublishedPage($page) ? $this->links->url($key, (string) get_permalink($page)) : null;
            $pageLinks['page_' . $page . '.link'] = self::text($url ?? '');
        }

        return new ValueContext([
            ...$pageLinks,
            ...$this->forms->participantValues($key->eventId, $record['values']),
            ...EventValues::of($event),
            ...EventValues::now($now),
            self::RECIPIENT_EMAIL => self::text($email === null ? '' : ($record['values'][$email] ?? '')),
            self::RECIPIENT_NAME => self::text($name === null ? '' : ($record['values'][$name] ?? '')),
            self::CODE => $facts->get(RegistrationFacts::CODE),
            self::STATUS => $facts->get(RegistrationFacts::STATUS),
            self::LINK => self::text($link),
            self::PAYMENT_DUE => $paymentDue ? $this->paymentDue($key) : Value::none(ValueType::Date),
            self::AMOUNT_NEEDED => $amountNeeded
                ? $this->amountNeeded($key)
                : Value::none(ValueType::Number),
            self::PAID_IN_FULL => $paidInFull
                ? $this->paidInFull($key)
                : Value::none(ValueType::Choice),
            self::FROM_WAITLIST => Value::choice([$fromWaitlist ? 'yes' : 'no'], ''),
            self::AWAITS_ANSWER => $facts->get(RegistrationFacts::AWAITS_ANSWER),
            self::ACCOUNT_UNVERIFIED => $unverified === null
                ? Value::none(ValueType::Choice)
                : EventValues::yesNo($unverified),
            self::ACCOUNT_PASSWORD_LINK => self::text($setPassword ?? ''),
            self::REMINDER_DAYS => $reminderDays === null
                ? Value::none(ValueType::Number)
                : Value::number((string) $reminderDays, (string) $reminderDays),
            ...$this->payment($key, $lineId),
        ]);
    }

    /**
     * The `registration.payment_due` value: the day the status page shows as the payment deadline, or none
     * wherever it shows no deadline line (`Portal\Api\MailMoney::paymentDeadlineDay()`). Read only for a body that
     * mentions the key. [UNAPPROVED N1800]
     */
    private function paymentDue(RegistrationKey $key): Value
    {
        $day = $this->money->paymentDeadlineDay($key);

        return $day === null ? Value::none(ValueType::Date) : Value::date($day, DateText::of($day));
    }

    /**
     * The `registration.amount_needed` value: the missing deposit or the participant's balance as the status page
     * reads it, a number with its money text, or none wherever the page offers nothing to pay (D3). Read only for
     * a body that mentions the key.
     */
    private function amountNeeded(RegistrationKey $key): Value
    {
        $amount = $this->money->amountNeeded($key);

        return $amount === null
            ? Value::none(ValueType::Number)
            : Value::number($amount->amount(), MoneyText::of($amount));
    }

    /**
     * The `registration.paid_in_full` value: `yes` when every payer's money table has nothing due, `no`
     * while any payer still owes, and none where the status page shows no money table
     * (`Portal\Api\MailMoney::paidInFull()`). Read only for a body that mentions the key.
     */
    private function paidInFull(RegistrationKey $key): Value
    {
        $paid = $this->money->paidInFull($key);

        return $paid === null
            ? Value::none(ValueType::Choice)
            : Value::choice([$paid ? 'yes' : 'no'], '');
    }

    /**
     * The `payment.*` values of the movement a "payment recorded" mail is about: all four, none when the mail has
     * no line (any other mail) or the line is not a movement.
     *
     * @return array<string, Value>
     */
    private function payment(RegistrationKey $key, ?int $lineId): array
    {
        $read = $lineId === null ? null : $this->money->movement($key, $lineId);
        if ($read === null) {
            return [
                self::PAYMENT_AMOUNT => Value::none(ValueType::Number),
                self::PAYMENT_DIRECTION => Value::none(ValueType::Choice),
                self::PAYMENT_METHOD => Value::none(ValueType::Choice),
                self::PAYMENT_DATE => Value::none(ValueType::Date),
            ];
        }
        $movement = $read->row;
        $amount = $movement->amount->isNegative() ? $movement->amount->negated() : $movement->amount;
        $out = $movement->type === MovementType::Refund;
        $method = $read->methodId;

        return [
            self::PAYMENT_AMOUNT => Value::number($amount->amount(), MoneyText::of($amount)),
            self::PAYMENT_DIRECTION => Value::choice([$out ? 'out' : 'in'], MailMoney::typeWord($movement->type)),
            self::PAYMENT_METHOD => $method === null
                ? Value::none(ValueType::Choice)
                : Value::choice([$method], (string) $movement->methodLabel),
            self::PAYMENT_DATE => Value::date($movement->valueDay, DateText::of($movement->valueDay)),
        ];
    }

    /**
     * The registration through `Registrations`: its status, the form of its first submission and its field
     * values; null when there is no such registration or it has no first submission.
     *
     * @return array{
     *     status: RegistrationStatus,
     *     form_id: int,
     *     form_version: int,
     *     values: array<string, string>,
     * }|null
     */
    private function read(RegistrationKey $key): ?array
    {
        $registration = $this->registrations->find($key);
        $first = $this->registrations->firstSubmission($key);
        if ($registration === null || $first === null) {
            return null;
        }

        return ['status' => $registration->status, ...$first, 'values' => $this->registrations->values($key)];
    }

    /**
     * The definition of the slot form's version the registration was submitted with: its marked fields are
     * the ones the answers were given in. It is read as a stored submission's, never as a form being served:
     * neither a later save that breaks the current version nor an event switched to accounts (whose forms
     * then lack the account block) loses the recipient or the context.
     *
     * @param array{form_id: int, form_version: int} $record
     * @throws SystemFailure when the slot form is not usable now (`no_form`), or the version is not one of its
     *         revisions or its definition has a problem
     */
    private function definition(array $record): FormDefinition
    {
        $form = $this->forms->form($record['form_id']);
        if ($form === null) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a problem code and a key, never output
            throw new SystemFailure('no_form ' . $record['form_id']);
        }

        return $this->forms->definition($form, $record['form_version']);
    }

    /** The key of the contact-email field (or the display-name field); null when the form has none. */
    private function marked(FormDefinition $definition, bool $email): ?string
    {
        foreach ($definition->fields as $field) {
            if ($email ? $field->isContactEmail() : $field->isDisplayName()) {
                return $field->key;
            }
        }

        return null;
    }

    /** Whether the recipient's address is the account's own, as WordPress compares e-mails. */
    private function ownAddress(int $userId, string $recipient): bool
    {
        $user = get_userdata($userId);

        return $user instanceof \WP_User && $recipient !== '' && strcasecmp($user->user_email, $recipient) === 0;
    }

    /** Whether the ID is a published page (`page` post type) that visitors can view. */
    private static function isPublishedPage(int $id): bool
    {
        $post = get_post($id);

        return $post instanceof \WP_Post && $post->post_type === 'page' && is_post_publicly_viewable($post);
    }

    private static function text(string $text): Value
    {
        return $text === '' ? Value::none(ValueType::Text) : Value::text($text, $text);
    }
}
