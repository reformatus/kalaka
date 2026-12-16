<?php

declare(strict_types=1);

namespace Kalaka\Forms\Api;

use Kalaka\Events\Api\Event;
use Kalaka\Forms\Engine\Condition\ChainMarks;
use Kalaka\Registrations\Api\RegistrationStatus;

/**
 * The after-submit section of a form (events-and-forms.md, "Forms implementation"): the block
 * `kalaka/after-submit`, at most one per form and outside any branch, holding the content that
 * replaces the form after a successful submit. It never renders in the form itself; the submit renders
 * its inner blocks with `Values::render()` and this document kind's context: the event's keys, and the
 * new registration's reference code, status and secret link (`LINK`, the same link value a mail carries
 * as `registration.link`, #416). Conditions and values inside it read only those.
 * No field block may sit in it.
 */
final class AfterSubmit
{
    public const BLOCK = ChainMarks::AFTER_SUBMIT_BLOCK;

    public const CODE = 'registration.code';

    /**
     * A choice of one: `registered` or `waitlisted`. Its display text is empty until the status words
     * (`Registrations\Api\RegistrationStatus::word()`, N20 of #162) are approved; then it reads them.
     */
    public const STATUS = 'registration.status';

    /**
     * The registration's secret link to its status page, which makes it the active one: the same link
     * value a mail carries as `registration.link` (`Mail\Body\MailValues::LINK`), from
     * `Registrations\Api\SecretLinks::url()`, given to `context()` by the caller that may call it.
     */
    public const LINK = 'registration.link';

    /** Every key of the after-submit context and its type. */
    public const TYPES = EventValues::TYPES + [
        self::CODE => ValueType::Text,
        self::STATUS => ValueType::Choice,
        self::LINK => ValueType::Text,
    ];

    /**
     * The context the after-submit section renders with; `$now` is the act's moment, `$link` the
     * registration's secret link (none when none is given, as a mail's empty link reads).
     */
    public static function context(
        Event $event,
        string $code,
        string $status,
        \DateTimeImmutable $now,
        ?string $link = null
    ): ValueContext {
        return new ValueContext(EventValues::of($event) + EventValues::now($now) + [
            self::CODE => Value::text($code, $code),
            // The status words a mail shows too (N20, approved 2026-11-16).
            self::STATUS => Value::choice([$status], RegistrationStatus::tryFrom($status)?->word() ?? ''),
            self::LINK => $link === null || $link === ''
                ? Value::none(ValueType::Text)
                : Value::text($link, $link),
        ]);
    }
}
