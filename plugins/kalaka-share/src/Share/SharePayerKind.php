<?php

declare(strict_types=1);

namespace Kalaka\Share;

use Kalaka\Ledger\Api\PayerKind;
use Kalaka\Ledger\Api\PayerKindInput;
use Kalaka\Ledger\Api\PayerKindSource;
use Kalaka\Share\Api\ProposedShare;
use Kalaka\Share\Api\Share;

/**
 * The congregation as a payer kind (money.md, "Congregation share"): it applies to the events whose share is on.
 * It reads that one setting and nothing else; in a money settings preview or apply it reads the proposed switch,
 * so a file that turns the share on or off judges a charge naming the congregation against it. [UNAPPROVED N147, T65]
 */
final class SharePayerKind implements PayerKindSource
{
    /** The label of the kind. [UNAPPROVED T65] */
    public const LABEL = 'Gyülekezet';

    public function __construct(private readonly Share $share = new Share())
    {
    }

    public function kind(): PayerKind
    {
        return new PayerKind(ShareComponent::CONGREGATION, self::LABEL);
    }

    public function appliesTo(PayerKindInput $input): bool
    {
        $proposed = $input->proposed?->forComponent(ShareComponent::ID);
        if ($proposed instanceof ProposedShare) {
            return $proposed->on;
        }

        return $this->share->isOn($input->eventId);
    }
}
