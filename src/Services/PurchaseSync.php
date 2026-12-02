<?php

declare(strict_types=1);

namespace Wicket\Forj\Services;

use WC_Order;
use WC_Order_Item_Product;
use WC_Order_Refund;
use WC_Product;

/**
 * Records Forj Learn line items as Forj purchases through Action Scheduler.
 *
 * Each line item moves through: sent -> fulfilled (or pending / failed), and
 * on refund or cancellation: cancelling -> cancelled. The status lives in
 * line-item meta, which also makes every job safe to run twice.
 */
final class PurchaseSync
{
    public const GROUP = 'wicket-forj';

    public const SEND = 'wicket_forj_send';
    public const CHECK = 'wicket_forj_check';
    public const CANCEL = 'wicket_forj_cancel';

    public const PRODUCT_FLAG = '_wicket_forj_enabled';
    public const META_STATUS = '_wicket_forj_status';
    public const META_PURCHASE_ID = '_wicket_forj_purchase_id';
    public const META_MESSAGE = '_wicket_forj_message';

    public const SENT = 'sent';
    public const FULFILLED = 'fulfilled';
    public const PENDING = 'pending';
    public const FAILED = 'failed';
    public const CANCELLING = 'cancelling';
    public const CANCELLED = 'cancelled';

    /** Statuses where the purchase exists in Forj and can be cancelled. */
    private const RECORDED = [self::SENT, self::FULFILLED, self::PENDING];

    /** Retries back off 1, 2, 4, 8 and 16 minutes before giving up. */
    private const MAX_ATTEMPTS = 5;

    /** Forj answers 201 before fulfilment runs, so the first check waits a little. */
    private const CHECK_DELAY = 120;

    public function __construct(
        private readonly Settings $settings,
        private readonly ForjClient $client,
        private readonly PurchasePayload $payload,
    ) {}

    /**
     * Order reached Processing or Completed: queue every Forj line item not sent yet.
     */
    public function queueOrder(mixed $orderId): void
    {
        $order = $this->order($orderId);

        if ($order === null || !$this->settings->isEnabled()) {
            return;
        }

        foreach ($this->productItems($order) as $item) {
            if ($this->isForjProduct($item) && $this->status($item) === '') {
                $this->schedule(self::SEND, $item->get_id(), 0, 0, true);
            }
        }
    }

    /**
     * Order cancelled or fully refunded: cancel every purchase recorded in Forj.
     */
    public function cancelOrder(mixed $orderId): void
    {
        $order = $this->order($orderId);

        if ($order === null) {
            return;
        }

        foreach ($this->productItems($order) as $item) {
            if (in_array($this->status($item), self::RECORDED, true)) {
                $this->schedule(self::CANCEL, $item->get_id(), 0, 0, true);
            }
        }
    }

    /**
     * A refund was created: a fully refunded line item loses access, a partial refund only gets a note.
     */
    public function handleRefund(mixed $orderId, mixed $refundId): void
    {
        $order = $this->order($orderId);
        $refund = wc_get_order((int) $refundId);

        if ($order === null || !$refund instanceof WC_Order_Refund) {
            return;
        }

        foreach ($refund->get_items() as $refundItem) {
            $item = $order->get_item((int) $refundItem->get_meta('_refunded_item_id'));

            if (!$item instanceof WC_Order_Item_Product || !in_array($this->status($item), self::RECORDED, true)) {
                continue;
            }

            if ($this->isFullyRefunded($order, $item)) {
                $this->schedule(self::CANCEL, $item->get_id(), 0, 0, true);
            } else {
                $order->add_order_note(sprintf('Forj Learn: partial refund on "%s". Course access is unchanged.', $item->get_name()));
            }
        }
    }

    /**
     * "Send to Forj Learn" order action: queue whatever each Forj line item still needs.
     */
    public function resendOrder(WC_Order $order): int
    {
        $queued = 0;

        foreach ($this->productItems($order) as $item) {
            if ($this->isForjProduct($item) || $this->status($item) !== '') {
                $queued += (int) $this->resendItem($order, $item);
            }
        }

        return $queued;
    }

    /**
     * "Retry all failed" on the settings page.
     */
    public function retryFailed(): int
    {
        $queued = 0;

        foreach ($this->failedItemIds() as $itemId) {
            $loaded = $this->lineItem($itemId);
            $queued += $loaded === null ? 0 : (int) $this->resendItem(...$loaded);
        }

        return $queued;
    }

    /**
     * @return list<int>
     */
    public function failedItemIds(int $limit = 200): array
    {
        global $wpdb;

        // WooCommerce has no CRUD query for line items by meta. The item meta
        // table is the same whether or not HPOS is on.
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT order_item_id FROM {$wpdb->prefix}woocommerce_order_itemmeta WHERE meta_key = %s AND meta_value = %s ORDER BY order_item_id DESC LIMIT %d",
            self::META_STATUS,
            self::FAILED,
            $limit,
        ));

        return array_map('intval', is_array($ids) ? $ids : []);
    }

    /**
     * Job: POST /commerce/purchases for one line item.
     */
    public function send(mixed $itemId, mixed $attempt = 0): void
    {
        $loaded = $this->lineItem((int) $itemId);

        if ($loaded === null) {
            return;
        }

        [$order, $item] = $loaded;
        $attempt = (int) $attempt;

        if (!in_array($this->status($item), ['', self::FAILED], true) || !$order->has_status(['processing', 'completed'])) {
            return;
        }

        if (!$this->ensureEnabled($order, $item)) {
            return;
        }

        $payload = $this->payload->build($order, $item);

        if ($payload === null) {
            $this->fail($order, $item, 'The customer has no Wicket person UUID, so the purchase was not sent.');

            return;
        }

        $response = $this->client->createPurchase($payload);

        if ($response === null) {
            $this->schedule(self::SEND, $item->get_id(), $attempt, 60);

            return;
        }

        if ($response['code'] === 201) {
            $this->recorded($order, $item, $response['body']);

            return;
        }

        if ($response['code'] === 422) {
            // Forj also answers 422 when this line item was recorded before. Read it back to tell.
            $existing = $this->client->getPurchase($item->get_id());

            if ($existing === null) {
                $this->schedule(self::SEND, $item->get_id(), $attempt, 60);

                return;
            }

            if ($existing['code'] === 200) {
                $this->recorded($order, $item, $existing['body']);

                return;
            }

            if (!$this->isRetryable($existing['code'])) {
                $this->fail($order, $item, $this->message($response));

                return;
            }

            $response = $existing;
        }

        $this->retryOrFail(self::SEND, $order, $item, $attempt, $response);
    }

    /**
     * Job: read fulfillment_status after a send or a cancel.
     */
    public function check(mixed $itemId, mixed $attempt = 0): void
    {
        $loaded = $this->lineItem((int) $itemId);

        if ($loaded === null) {
            return;
        }

        [$order, $item] = $loaded;
        $attempt = (int) $attempt;
        $status = $this->status($item);

        if (!in_array($status, [self::SENT, self::PENDING, self::CANCELLING], true) || !$this->ensureEnabled($order, $item)) {
            return;
        }

        $response = $this->client->getPurchase($item->get_id());

        if ($response === null) {
            $this->schedule(self::CHECK, $item->get_id(), $attempt, 60);

            return;
        }

        if ($response['code'] !== 200) {
            $this->retryOrFail(self::CHECK, $order, $item, $attempt, $response);

            return;
        }

        $fulfilment = (string) ($response['body']['fulfillment_status'] ?? '');

        if (in_array($fulfilment, ['cancelled', 'rescinded'], true)) {
            $this->update($item, self::CANCELLED, 'Forj status: ' . $fulfilment . '.');
            $order->add_order_note(sprintf('Forj Learn: access to "%s" is cancelled.', $item->get_name()));

            return;
        }

        if ($status !== self::CANCELLING && $fulfilment === 'fulfilled') {
            $this->update($item, self::FULFILLED, 'Forj granted access.');
            $order->add_order_note(sprintf('Forj Learn: access granted for "%s".', $item->get_name()));

            return;
        }

        if ($status !== self::CANCELLING && $fulfilment === 'error') {
            $this->fail($order, $item, 'Forj could not fulfil the purchase (fulfillment_status: error).');

            return;
        }

        // Still received / pending_availability, or a cancellation Forj hasn't processed yet.
        if ($attempt < self::MAX_ATTEMPTS) {
            $this->schedule(self::CHECK, $item->get_id(), $attempt + 1, $this->backoff($attempt));

            return;
        }

        if ($status === self::CANCELLING) {
            $this->update($item, self::CANCELLING, 'Forj has not confirmed the cancellation yet.');

            return;
        }

        $this->update($item, self::PENDING, sprintf('Forj status is still "%s". Forj keeps retrying; use "Send to Forj Learn" to check again.', $fulfilment));
    }

    /**
     * Job: POST /commerce/purchases/{id}/cancel.
     */
    public function cancel(mixed $itemId, mixed $attempt = 0): void
    {
        $loaded = $this->lineItem((int) $itemId);

        if ($loaded === null) {
            return;
        }

        [$order, $item] = $loaded;
        $attempt = (int) $attempt;
        $cancellable = [...self::RECORDED, self::CANCELLING, self::FAILED];

        if (!in_array($this->status($item), $cancellable, true) || !$this->ensureEnabled($order, $item)) {
            return;
        }

        $response = $this->client->cancelPurchase($item->get_id());

        if ($response === null) {
            $this->schedule(self::CANCEL, $item->get_id(), $attempt, 60);

            return;
        }

        if (in_array($response['code'], [200, 202], true)) {
            $this->update($item, self::CANCELLING, 'Cancellation requested.');
            $order->add_order_note(sprintf('Forj Learn: cancellation requested for "%s".', $item->get_name()));
            $this->schedule(self::CHECK, $item->get_id(), 0, self::CHECK_DELAY);

            return;
        }

        if ($response['code'] === 404) {
            $this->update($item, self::CANCELLED, 'Not found in Forj, so there was nothing to cancel.');

            return;
        }

        $this->retryOrFail(self::CANCEL, $order, $item, $attempt, $response);
    }

    private function resendItem(WC_Order $order, WC_Order_Item_Product $item): bool
    {
        $orderCancelled = $order->has_status(['cancelled', 'refunded']);

        $hook = match ($this->status($item)) {
            '' => $orderCancelled ? null : self::SEND,
            self::FAILED => $orderCancelled ? self::CANCEL : self::SEND,
            self::SENT, self::PENDING, self::CANCELLING => self::CHECK,
            default => null,
        };

        if ($hook === null) {
            return false;
        }

        $this->schedule($hook, $item->get_id(), 0, 0, true);

        return true;
    }

    /**
     * @param array<mixed> $purchase
     */
    private function recorded(WC_Order $order, WC_Order_Item_Product $item, array $purchase): void
    {
        $purchaseId = is_string($purchase['id'] ?? null) ? $purchase['id'] : '';

        $this->update($item, self::SENT, 'Recorded in Forj. Waiting for fulfilment.', $purchaseId);
        $order->add_order_note(sprintf('Forj Learn: recorded "%s" (purchase %s).', $item->get_name(), $purchaseId));
        $this->schedule(self::CHECK, $item->get_id(), 0, self::CHECK_DELAY);
    }

    /**
     * @param array{code: int, body: array<mixed>} $response
     */
    private function retryOrFail(string $hook, WC_Order $order, WC_Order_Item_Product $item, int $attempt, array $response): void
    {
        if ($this->isRetryable($response['code']) && $attempt < self::MAX_ATTEMPTS) {
            $this->log('warning', sprintf('Item %d: %s did not succeed (%s). Retrying.', $item->get_id(), $hook, $this->message($response)));
            $this->schedule($hook, $item->get_id(), $attempt + 1, $this->backoff($attempt));

            return;
        }

        $this->fail($order, $item, $this->message($response));
    }

    private function fail(WC_Order $order, WC_Order_Item_Product $item, string $message): void
    {
        $this->update($item, self::FAILED, $message);
        $order->add_order_note(sprintf('Forj Learn: "%s" failed. %s', $item->get_name(), $message));
    }

    private function ensureEnabled(WC_Order $order, WC_Order_Item_Product $item): bool
    {
        if ($this->settings->isEnabled()) {
            return true;
        }

        $this->fail($order, $item, 'Sending to Forj is turned off in WooCommerce > Forj Learn.');

        return false;
    }

    private function update(WC_Order_Item_Product $item, string $status, string $message, string $purchaseId = ''): void
    {
        $item->update_meta_data(self::META_STATUS, $status);
        $item->update_meta_data(self::META_MESSAGE, $message);

        if ($purchaseId !== '') {
            $item->update_meta_data(self::META_PURCHASE_ID, $purchaseId);
        }

        $item->save();

        $this->log($status === self::FAILED ? 'error' : 'info', sprintf('Item %d: %s. %s', $item->get_id(), $status, $message));
    }

    private function schedule(string $hook, int $itemId, int $attempt, int $delay, bool $dedupe = false): void
    {
        $args = [$itemId, $attempt];

        // Only dedupe when queueing from order events. Action Scheduler counts the
        // running action as scheduled, so a job rescheduling itself must skip this.
        if ($dedupe && as_has_scheduled_action($hook, $args, self::GROUP)) {
            return;
        }

        as_schedule_single_action(time() + $delay, $hook, $args, self::GROUP);
    }

    private function isFullyRefunded(WC_Order $order, WC_Order_Item_Product $item): bool
    {
        $refundedQuantity = abs((int) $order->get_qty_refunded_for_item($item->get_id()));
        $refundedTotal = round(abs((float) $order->get_total_refunded_for_item($item->get_id())), 2);
        $total = round((float) $item->get_total(), 2);

        return $refundedQuantity >= (int) $item->get_quantity() || ($total > 0 && $refundedTotal >= $total);
    }

    private function isRetryable(int $code): bool
    {
        return $code === 0 || $code === 429 || $code >= 500;
    }

    private function backoff(int $attempt): int
    {
        return 60 * (2 ** $attempt);
    }

    /**
     * @param array{code: int, body: array<mixed>} $response
     */
    private function message(array $response): string
    {
        $error = $response['body']['error_message'] ?? null;

        return is_string($error) && $error !== ''
            ? $error
            : sprintf('Forj answered HTTP %d.', $response['code']);
    }

    private function order(mixed $orderId): ?WC_Order
    {
        $order = wc_get_order((int) $orderId);

        return $order instanceof WC_Order ? $order : null;
    }

    /**
     * @return array{0: WC_Order, 1: WC_Order_Item_Product}|null
     */
    public function lineItem(int $itemId): ?array
    {
        $order = wc_get_order((int) wc_get_order_id_by_order_item_id($itemId));
        $item = $order instanceof WC_Order ? $order->get_item($itemId) : null;

        return $item instanceof WC_Order_Item_Product ? [$order, $item] : null;
    }

    /**
     * @return list<WC_Order_Item_Product>
     */
    private function productItems(WC_Order $order): array
    {
        return array_values(array_filter(
            $order->get_items(),
            static fn (mixed $item): bool => $item instanceof WC_Order_Item_Product,
        ));
    }

    private function isForjProduct(WC_Order_Item_Product $item): bool
    {
        $product = $item->get_product();

        return $product instanceof WC_Product && $product->get_meta(self::PRODUCT_FLAG) === 'yes';
    }

    private function status(WC_Order_Item_Product $item): string
    {
        $status = $item->get_meta(self::META_STATUS);

        return is_string($status) ? $status : '';
    }

    private function log(string $level, string $message): void
    {
        wc_get_logger()->log($level, $message, ['source' => self::GROUP]);
    }
}
