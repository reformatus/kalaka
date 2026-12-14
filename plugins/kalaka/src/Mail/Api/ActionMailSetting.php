<?php

declare(strict_types=1);

namespace Kalaka\Mail\Api;

/**
 * One row of an event's mail catalogue: a sending point's setting. The point is carried by its key (D1):
 * an `ActionMail`'s for the action mails, the key string for a point that is none — the payment reminder's
 * `payment_reminder`. `$action` is the case for an action mail, null for the reminder.
 */
final readonly class ActionMailSetting
{
    /** The point's key in `kalaka_action_mails`. */
    public string $key;

    /** The action mail, or null when the point is no action mail (the reminder). */
    public ?ActionMail $action;

    /**
     * @param ActionMail|string $point the action mail, or the point's key string
     * @param ?int $bodyId the body's `kalaka_mail` post; null when none is assigned
     */
    public function __construct(
        ActionMail|string $point,
        public bool $enabled,
        public ?int $bodyId,
    ) {
        $this->action = $point instanceof ActionMail ? $point : ActionMail::tryFrom($point);
        $this->key = $point instanceof ActionMail ? $point->value : $point;
    }

    /** The point's catalogue name: what causes it, or the reminder's own name (D11). */
    public function label(): string
    {
        return $this->action?->label()
            ?? ($this->key === PaymentReminder::KEY ? PaymentReminder::LABEL : $this->key);
    }

    /** @return array{mail: string, label: string, enabled: bool, body_id: ?int} */
    public function toArray(): array
    {
        return [
            'mail' => $this->key,
            'label' => $this->label(),
            'enabled' => $this->enabled,
            'body_id' => $this->bodyId,
        ];
    }
}
