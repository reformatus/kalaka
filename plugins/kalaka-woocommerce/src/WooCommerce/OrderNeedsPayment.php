<?php

declare(strict_types=1);

namespace Kalaka\WooCommerce;

use Kalaka\Foundation\Api\Entry\Boundary;
use Kalaka\Pricing\Api\BlockedMoney;

/**
 * `woocommerce_order_needs_payment` for Kaláka orders (money.md, "Payments"): an unpaid order whose event's money
 * is blocked cannot be paid, so the gateway is never asked to charge.
 *
 * WooCommerce asks this question twice in one request (its pay action and the Store API checkout) and completes
 * an order as free when the first answer is true and the second false. The first answer for an order is therefore
 * kept for the whole request, whatever it was. A failure is reported and the incoming answer stands, as the
 * module's failure isolation requires.
 */
final class OrderNeedsPayment
{
    /** @var array<int, bool> this request's first answer per order ID */
    private array $answers = [];

    public function __construct(private readonly BlockedMoney $blocked = new BlockedMoney())
    {
    }

    /**
     * @param array<int, string> $validStatuses the statuses WooCommerce counts as payable; the filter passes them
     */
    public function filter(bool $needsPayment, mixed $order, array $validStatuses): bool
    {
        if (!$order instanceof \WC_Order) {
            return $needsPayment;
        }
        $id = $order->get_id();
        if (array_key_exists($id, $this->answers)) {
            return $this->answers[$id];
        }
        try {
            $mine = new KalakaOrder($order);
            if (!$mine->isKalaka()) {
                // Not ours: WooCommerce's own answer stands, and is not remembered here.
                return $needsPayment;
            }
            $this->answers[$id] = $this->decide($needsPayment, $mine);
        } catch (\Throwable $error) {
            Boundary::report('WooCommerce order needs payment ' . $order->get_id(), $error);
            // Even a failure keeps this request's first answer, so the second ask cannot turn it into a free order.
            $this->answers[$id] = $needsPayment;
        }

        return $this->answers[$id];
    }

    private function decide(bool $needsPayment, KalakaOrder $mine): bool
    {
        if (!$needsPayment) {
            return false;
        }
        $events = [];
        foreach ($mine->items() as $item) {
            $events[$item->registration->eventId] = true;
        }
        foreach (array_keys($events) as $eventId) {
            if ($this->blocked->isBlocked((int) $eventId)) {
                return false;
            }
        }

        return true;
    }
}
