<?php

declare(strict_types=1);

namespace Kalaka\Extras\Charges;

use Kalaka\Extras\Api\Charge;
use Kalaka\Extras\Api\ChargePointed;
use Kalaka\Foundation\Api\Module\Contributions;
use Kalaka\Registrations\Api\ItemChosen;
use Kalaka\Registrations\Api\Registrations;

/**
 * A charge an open (`registered` or `waitlisted`) registration chose is not removed (D3, the same
 * rule as #239's tier guard (N129) and #237's offer guard): the save's preview and the save itself refuse, so a
 * line is never reversed behind a registrant's back. A charge no open registration chose may be removed, and its
 * declared field stays declared. A charge is chosen by a positive value of its field: a consent's `1`, a quantity
 * of one or more (`Registrations::refuseRemovingChosen()`, with no value: `openChose()`). A plain read: one per
 * removed charge.
 *
 * The same rule guards a charge's payer question: while an open registration holds an answer, the save refuses
 * removing that answer's option, removing the question or changing its key — judged per held option value
 * (`openHolds()`); changing an option's payer is allowed, and the re-evaluation moves the lines. A removed or
 * withdrawn registration's answer blocks nothing.
 */
final class ChargeRemovalGuard
{
    public function __construct(private readonly Registrations $registrations = new Registrations())
    {
    }

    /**
     * A charge a caller points at is not removed either (money.md, "Late fee": the late fee adds an ordinary
     * charge, so taking the charge out behind it would leave the fee without a line).
     *
     * @param list<Charge> $stored the event's charges now
     * @param list<Charge> $proposed the charges the save keeps
     * @throws ItemChosen when a removed charge is chosen on an open registration, or a removed payer answer is
     *     held on one
     * @throws ChargePointed when a contributed caller points at the removed charge
     */
    public function check(int $eventId, array $stored, array $proposed): void
    {
        $pointed = [];
        foreach (Contributions::current()->extraChargeCallers() as $caller) {
            foreach ($caller->pointedKeys($eventId) as $key) {
                $pointed[$key] = true;
            }
        }
        $kept = [];
        foreach ($proposed as $charge) {
            $kept[$charge->key] = $charge;
        }
        foreach ($stored as $charge) {
            $key = $charge->key;
            if (!isset($kept[$key])) {
                if (isset($pointed[$key])) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a charge key, never output
                    throw new ChargePointed($key);
                }
                $this->registrations->refuseRemovingChosen($eventId, $key, null);
                continue;
            }
            $this->checkPayerQuestion($eventId, $charge, $kept[$key]);
        }
    }

    /**
     * The kept charge's payer question against the stored one's: removing the question, changing its key, or
     * removing an option an open registration chose is refused; a changed option payer is the re-evaluation's.
     */
    private function checkPayerQuestion(int $eventId, Charge $stored, Charge $proposed): void
    {
        $question = $stored->payerField;
        if ($question === null) {
            return;
        }
        $next = $proposed->payerField;
        if ($next === null || $next->key !== $question->key) {
            foreach ($question->options as $option) {
                $this->registrations->refuseRemovingChosen($eventId, $question->key, $option->value);
            }

            return;
        }
        $values = [];
        foreach ($next->options as $option) {
            $values[$option->value] = true;
        }
        foreach ($question->options as $option) {
            if (!isset($values[$option->value])) {
                $this->registrations->refuseRemovingChosen($eventId, $question->key, $option->value);
            }
        }
    }
}
