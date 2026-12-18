<?php

declare(strict_types=1);

namespace Kalaka\Extras\Api;

/**
 * One answer of a charge's payer question (`Api\PayerField`): the `value` a registration holds, its `label`,
 * and the payer kind whose line the charge is when that answer is chosen.
 */
final readonly class PayerOption
{
    public function __construct(
        public string $value,
        public string $label,
        public string $payer,
    ) {
    }
}
