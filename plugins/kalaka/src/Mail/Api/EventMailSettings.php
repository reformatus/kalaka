<?php

declare(strict_types=1);

namespace Kalaka\Mail\Api;

/**
 * An event's mail settings: its layout and its action-mail catalogue, every action present, in catalogue
 * order. mail.md, "Configuration".
 */
final readonly class EventMailSettings
{
    /**
     * @param string $layoutHtml the event's layout, raw HTML with one `{{content}}`; exactly `{{content}}` until set
     * @param list<ActionMailSetting> $mails
     */
    public function __construct(
        public int $eventId,
        public string $layoutHtml,
        public array $mails,
    ) {
    }

    public function mail(ActionMail $action): ActionMailSetting
    {
        return $this->mailByKey($action->value);
    }

    /** One point by its key (D1): an action mail's, or `payment_reminder`. */
    public function mailByKey(string $key): ActionMailSetting
    {
        foreach ($this->mails as $mail) {
            if ($mail->key === $key) {
                return $mail;
            }
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a point key, never output
        throw new \LogicException('Every point is in the catalogue: ' . $key);
    }

    /**
     * @return array{
     *     event_id: int,
     *     layout_html: string,
     *     mails: list<array{mail: string, label: string, enabled: bool, body_id: ?int}>
     * }
     */
    public function toArray(): array
    {
        return [
            'event_id' => $this->eventId,
            'layout_html' => $this->layoutHtml,
            'mails' => array_map(static fn (ActionMailSetting $mail): array => $mail->toArray(), $this->mails),
        ];
    }
}
