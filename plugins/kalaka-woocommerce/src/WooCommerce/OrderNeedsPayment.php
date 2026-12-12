<?php

declare(strict_types=1);

namespace Kalaka\WooCommerce;

use Kalaka\Foundation\Api\Entry\Boundary;
use Kalaka\Pricing\Api\BlockedMoney;

/**
 * `woocommerce_order_needs_payment` for Kaláka orders (money.md, "Payments"): an unpaid order whose event's money
 * is blocked cannot be paid, so the gateway is never asked to charge.
 *
 * It only ever turns a yes into a no: what WooCommerce answers about the order's own status and total passes
 * through as it is. WooCommerce asks twice in one request (its pay action and the Store API checkout) and
 * completes an order as free when the first answer is true and the second false, so what this filter adds, the
 * event's blocked verdict, is read once per request. A failure is reported and reads as not blocked, as the
 * module's failure isolation requires.
 */
final class OrderNeedsPayment
{
    /** @var array<int, bool> this request's verdict per event ID: whether its money is blocked */
    private array $verdicts = [];

    public function __construct(private readonly BlockedMoney $blocked = new BlockedMoney())
    {
    }

    /**
     * @param array<int, string> $validStatuses the statuses WooCommerce counts as payable; the filter passes them
     */
    public function filter(bool $needsPayment, mixed $order, array $validStatuses): bool
    {
        if (!$needsPayment || !$order instanceof \WC_Order) {
            return $needsPayment;
        }
        try {
            $mine = new KalakaOrder($order);
            if (!$mine->isKalaka()) {
                return true;
            }
            foreach ($mine->items() as $item) {
                if ($this->isBlocked($item->registration->eventId)) {
                    return false;
                }
            }
        } catch (\Throwable $error) {
            Boundary::report('WooCommerce order needs payment ' . $order->get_id(), $error);
        }

        return true;
    }

    private function isBlocked(int $eventId): bool
    {
        if (!array_key_exists($eventId, $this->verdicts)) {
            try {
                $this->verdicts[$eventId] = $this->blocked->isBlocked($eventId);
            } catch (\Throwable $error) {
                Boundary::report('Blocked money check of event ' . $eventId, $error);
                // Remembered too: a second ask that succeeded must not turn the first answer.
                $this->verdicts[$eventId] = false;
            }
        }

        return $this->verdicts[$eventId];
    }
}
