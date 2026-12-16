<?php

declare(strict_types=1);

namespace Kalaka\Mail\Body;

use Kalaka\Forms\Api\Values;
use Kalaka\Foundation\Api\Error\SystemFailure;
use Kalaka\Mail\Api\ActionMail;
use Kalaka\Mail\Api\ActionMailSettings;
use Kalaka\Mail\Api\PaymentReminder;
use Kalaka\Mail\BodyUnusable;
use Kalaka\Mail\Catalogue\MailLayout;
use Kalaka\Mail\Catalogue\MailLayoutRepository;
use Kalaka\Registrations\Api\RegistrationKey;

/**
 * Renders a mail for one registration at send time, from current data (mail.md, "Content" and "Sending"):
 * the mail's body rendered by `Values::render()` with the mail's context (conditions by the one evaluator),
 * then put in the event's layout in place of `{{content}}` when its template uses the frame (a new event's layout is
 * exactly `{{content}}`). The layout's own typed `{{key}}` placeholders are filled by
 * `Values::fillPlaceholders()` in its two parts around `{{content}}` with the same context; spans, bindings and
 * chains in the layout stay verbatim, inert. The layout is raw HTML and its values are escaped by the fill. It
 * reads WordPress posts, so it runs outside any use case. Its failures name a problem code and a key, never a
 * value.
 * // `b<revision>`, or `b<revision>-l<layout row version>` when wrapped by a stored layout.
 * [UNAPPROVED R640, R641]
 */
final class MailRenderer
{
    public function __construct(
        private readonly ActionMailSettings $settings = new ActionMailSettings(),
        private readonly MailPosts $posts = new MailPosts(),
        private readonly MailValues $values = new MailValues(),
        private readonly MailLayoutRepository $layouts = new MailLayoutRepository(),
        private readonly Values $renderer = new Values(),
    ) {
    }

    /**
     * @param string $mail the mail's key: an action mail's key
     * @param \DateTimeImmutable $now the moment `time.now` reads: the sender's, passed down
     * @param ?int $lineId the ledger line that caused a "payment recorded" mail (its `payment.*` keys read it)
     * @throws SystemFailure an unknown mail (`unknown_mail`), a body without a revision, a stored layout
     *         without its one placeholder or with a typed placeholder outside the layout's allowed keys
     *         (`layout`), or what `Values::render()` and the context throw
     * @throws BodyUnusable the body's own problem: none assigned (`no_body`), gone, unpublished or of another
     *         event (`MailPosts::published()`), or, checked against the mail's keys (`Values::check()`), an
     *         undeclared key, an invalid condition, a misplaced branch
     */
    public function render(
        int $eventId,
        string $mail,
        RegistrationKey $registration,
        \DateTimeImmutable $now,
        ?int $lineId = null,
        ?int $reminderDays = null,
    ): RenderedMail {
        $action = ActionMail::tryFrom($mail);
        if ($action === null && $mail !== PaymentReminder::KEY) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a problem code and a key, never output
            throw new SystemFailure('unknown_mail ' . $mail);
        }
        $settings = $this->settings->ofEvent($eventId);
        $setting = $settings->mailByKey($mail);
        if ($setting->bodyId === null) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a problem code and a key, never output
            throw new BodyUnusable('no_body ' . $mail);
        }

        return $this->renderBody(
            $eventId,
            $setting->bodyId,
            $registration,
            $now,
            $action === ActionMail::PaymentRecorded ? $lineId : null,
            $mail === PaymentReminder::KEY ? $reminderDays : null
        );
    }

    /**
     * Renders one published body of the event for a registration, whether or not an action mail uses it: what
     * `render()` does once it has found the body, and what a manual mail (`Manual\MailBatch`) renders.
     *
     * @param \DateTimeImmutable $now the moment `time.now` reads: the sender's, passed down
     * @param ?int $lineId the ledger line a "payment recorded" mail reads: `render()` passes it only for that
     *        mail, so the `payment.*` keys are none in every other mail and in a manual one
     * @throws SystemFailure a body without a revision, a stored layout without its one placeholder or with a
     *         typed placeholder outside the layout's allowed keys (`layout`), or what `Values::render()` and the
     *         context throw
     * @throws BodyUnusable the body's own problem, as `render()`
     */
    public function renderBody(
        int $eventId,
        int $bodyId,
        RegistrationKey $registration,
        \DateTimeImmutable $now,
        ?int $lineId = null,
        ?int $reminderDays = null
    ): RenderedMail {
        $body = $this->posts->published($bodyId, $eventId);
        // Whether the levélkeret wraps the mail is the template's own flag.
        $layout = $body->usesFrame ? $this->layouts->of($eventId) : null;
        // The typed `{{money_table}}` and `{{transfer_details}}` stand for their blocks (`MailBlocks::expand()`).
        $content = MailBlocks::expand($body->content);
        try {
            $types = $this->values->types($eventId, $body->content, $reminderDays !== null);
            $this->renderer->check($content, $types, $this->values->paths($eventId));
        } catch (SystemFailure $e) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a problem code and a key, never output
            throw BodyUnusable::of($e);
        }
        // Only the "payment recorded" mail reads a line: the `payment.*` keys are none in every other mail.
        // The deadline is read only for a body or a layout that mentions its key; a condition counts too, so this
        // asks the content, not `Values::placedKeys()`.
        $mentions = static fn (string $key): bool => str_contains($body->content, $key)
            || ($layout !== null && str_contains($layout->html, $key));
        $context = $this->values->context(
            $registration,
            $now,
            MailValues::pageLinks($body->content),
            $lineId,
            $mentions(MailValues::PAYMENT_DUE),
            $mentions(MailValues::AMOUNT_NEEDED),
            $mentions(MailValues::PAID_IN_FULL),
            $reminderDays
        );
        MailInProgress::push($registration);
        try {
            $html = $this->renderer->render($content, $context);
        } finally {
            MailInProgress::pop();
        }
        $version = 'b' . $body->revision;
        if ($layout !== null) {
            if (!MailLayout::isValid($layout->html)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a problem code and a key, never output
                throw new SystemFailure('layout ' . $eventId);
            }
            [$before, $after] = $layout->parts();
            $allowed = $this->values->layoutTypes($eventId);
            foreach ([$before, $after] as $part) {
                if (str_contains($part, '{{') && $this->renderer->unknownPlaceholders($part, $allowed) !== []) {
                    // A layout key that has gone stale fails the delivery as an invalid layout does.
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a problem code and an ID, never output
                    throw new SystemFailure('layout ' . $eventId);
                }
            }
            $html = $this->renderer->fillPlaceholders($before, $context)
                . $html
                . $this->renderer->fillPlaceholders($after, $context);
            // The default layout (no stored row) is exactly `{{content}}`, so it adds nothing to the version.
            $version .= $layout->version > 0 ? '-l' . $layout->version : '';
        }

        return new RenderedMail(self::subject($body->title), $html, $version);
    }

    /** The title as WordPress stores it, as plain text. */
    private static function subject(string $title): string
    {
        return trim(html_entity_decode(wp_strip_all_tags($title), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
