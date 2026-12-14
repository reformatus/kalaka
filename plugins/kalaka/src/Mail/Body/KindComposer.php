<?php

declare(strict_types=1);

namespace Kalaka\Mail\Body;

use Kalaka\Mail\Api\MailKind;
use Kalaka\Mail\Delivery;
use Kalaka\Mail\MailComposer;
use Kalaka\Mail\MailMessage;

/**
 * The composer bound into the sender: it composes a manual delivery from its send batch
 * (`ManualMailComposer`) and every other delivery as an action mail (`ActionMailComposer`). The recipients
 * are the same for both: the registration's contact email and its owner account's current address.
 */
final class KindComposer implements MailComposer
{
    public function __construct(
        private readonly ActionMailComposer $action = new ActionMailComposer(),
        private readonly ManualMailComposer $manual = new ManualMailComposer(),
    ) {
    }

    /** @return list<string> */
    public function recipient(Delivery $delivery): array
    {
        return $this->action->recipient($delivery);
    }

    /** @param list<string> $to */
    public function compose(Delivery $delivery, array $to, \DateTimeImmutable $now): MailMessage
    {
        return $delivery->kind === MailKind::Manual
            ? $this->manual->compose($delivery, $now)
            : $this->action->compose($delivery, $to, $now);
    }
}
