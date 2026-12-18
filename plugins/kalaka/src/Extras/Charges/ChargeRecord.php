<?php

declare(strict_types=1);

namespace Kalaka\Extras\Charges;

use Kalaka\Extras\Api\Charge;
use Kalaka\Extras\Api\PayerField;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Ledger\Api\Payer;

/**
 * A row of `kalaka_extras_charges`: one extra charge of an event, at its position (0 first), whether the
 * congregation share may cover it, its payer kind (the participant unless set), and its optional payer
 * question (none unless set).
 */
final class ChargeRecord
{
    public function __construct(
        public readonly int $eventId,
        public readonly string $key,
        public int $position,
        public string $label,
        public Money $amount,
        public int $version = 0,
        public bool $shareable = false,
        public string $payer = Payer::PARTICIPANT,
        public ?PayerField $payerField = null,
    ) {
    }

    public function charge(): Charge
    {
        return new Charge(
            $this->key,
            $this->label,
            $this->amount,
            shareable: $this->shareable,
            payer: $this->payer,
            payerField: $this->payerField,
        );
    }
}
