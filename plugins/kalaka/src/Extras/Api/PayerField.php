<?php

declare(strict_types=1);

namespace Kalaka\Extras\Api;

/**
 * A charge's optional payer question (money.md, "Core money scope"): a choice participant field, declared by
 * Extras next to the charge's own field when the charges are saved, titled with `label`, whose options each
 * fix the payer the charge's line lands on. A called charge with no answer, or an answer that is no option,
 * owes nothing on nobody. One payer question belongs to one charge.
 */
final readonly class PayerField
{
    /**
     * @param list<PayerOption> $options the answers, each fixing one payer
     */
    public function __construct(
        public string $key,
        public string $label,
        public array $options = [],
    ) {
    }

    /** The payer the given answer names, or nothing when the answer is no declared option. */
    public function payerFor(string $answer): ?string
    {
        foreach ($this->options as $option) {
            if ($option->value === $answer) {
                return $option->payer;
            }
        }

        return null;
    }
}
