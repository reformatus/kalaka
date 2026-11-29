<?php

declare(strict_types=1);

namespace Kalaka\Pricing\Api;

use Kalaka\Foundation\Api\Money\Currency;
use Kalaka\Registrations\Api\RegistrationFacts;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\RegistrationStatus;

/**
 * Everything a fee component gets (modules-and-extensions.md, "Contracts": one immutable input per point).
 * `facts` is the registration's fact source (S76's one availability base, with `registeredAt`, the anchor of
 * relative dates), `before` the totals per payer of the earlier stages only, `currency` the event's, and
 * `components` the composition's components (money.md, "Materializer": what one publishes before any stage
 * through a `Pricing\Api` contract, such as the share's `OwesShareable`).
 * `draft` is true only for the price preview's read-only composition of a form's answers (S75): the
 * registration is a placeholder, so a component must not read anything stored by a real registration (the
 * manual fees, the seats it holds); it reads the answers as if submitted now. `assumeGranted` is meaningful only
 * with `draft`: a selected request nobody answered yet is composed as if it were granted, so the preview shows
 * what it would take. [UNAPPROVED N1602, N1603]
 */
final readonly class FeeComponentInput
{
    /** @param list<FeeComponent> $components the components composed, to ask what one publishes */
    public function __construct(
        public RegistrationKey $registration,
        public RegistrationStatus $status,
        public RegistrationFacts $facts,
        public StageTotals $before,
        public Currency $currency,
        public \DateTimeImmutable $now,
        public bool $draft = false,
        public bool $assumeGranted = false,
        public array $components = [],
    ) {
    }
}
