<?php

declare(strict_types=1);

namespace Kalaka\WooCommerce;

use Kalaka\Foundation\Api\Entry\Boundary;
use Kalaka\Foundation\Api\Periodic\PeriodicStep;
use Kalaka\Foundation\Api\UseCase\Runner;

/**
 * Picks up what a failed hook left: the last 30 days' paid orders of ours that no report has recorded are
 * recorded now, through the same idempotent function the hooks call, and so is every refund made in those
 * 30 days (the day the refund was made, not the order). An order whose recording failed is marked on the order
 * and retried with no time limit, its refunds included, until the payment and every refund are recorded
 * (money.md, "Payments"); the mark then goes. A paid order still unrecorded an hour after it was paid is
 * reported to the error log on every run (a site warning for it waits for an approved text).
 */
final class ReconcileStep implements PeriodicStep
{
    private const DAYS = 30;

    private const GRACE = 3600;

    public function __construct(
        private readonly OrderFinder $finder = new OrderFinder(),
        private readonly PaymentReporter $reporter = new PaymentReporter(),
    ) {
    }

    public function name(): string
    {
        return 'woocommerce_reconcile';
    }

    public function run(): void
    {
        if (!function_exists('wc_get_orders')) {
            return;
        }
        $now = Runner::current()->clock()->now();
        $since = $now->modify('-' . self::DAYS . ' days');
        // Every marked order, whatever its age, until its payment and every refund are recorded (D16).
        $tried = [];
        foreach ($this->finder->failed() as $order) {
            $tried[$order->get_id()] = $this->retry($order);
        }
        foreach ($this->finder->unrecordedPaidSince($since) as $order) {
            // A marked order was tried just above; this run does not try it twice.
            if ($tried[$order->get_id()] ?? $this->reporter->recordPaidIfPaid($order->get_id())) {
                continue;
            }
            $paid = $order->get_date_paid();
            if ($paid !== null && $now->getTimestamp() - $paid->getTimestamp() > self::GRACE) {
                Boundary::report(
                    'WooCommerce reconcile',
                    new \RuntimeException('Order ' . $order->get_id() . ' is paid and still not recorded.')
                );
            }
        }
        // Every refund made in the window, again: recording is idempotent by the refund and item, so one whose
        // recording failed earlier is written now and the rest write nothing.
        foreach ($this->finder->refundsSince($since) as $refund) {
            if (!isset($tried[$refund->get_parent_id()])) {
                $this->reporter->recordRefund($refund->get_parent_id(), $refund->get_id());
            }
        }
    }

    /**
     * The payment and every refund of one marked order, again; its mark goes only when all of them are recorded.
     * Recording is idempotent, so a retry writes nothing for what was recorded already. An order that was never
     * paid has no payment to record, so its refunds alone decide the mark.
     *
     * @return bool whether the payment is recorded now
     */
    private function retry(\WC_Order $order): bool
    {
        $unpaid = $order->get_date_paid() === null;
        $paid = !$unpaid && $this->reporter->recordPaidIfPaid($order->get_id());
        $recorded = $unpaid || $paid;
        foreach ($order->get_refunds() as $refund) {
            $recorded = $this->reporter->recordRefund($order->get_id(), $refund->get_id()) && $recorded;
        }
        if ($recorded) {
            $this->reporter->clearFailure($order->get_id());
        }

        return $paid;
    }
}
