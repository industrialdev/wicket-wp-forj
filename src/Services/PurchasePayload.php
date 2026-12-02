<?php

declare(strict_types=1);

namespace Wicket\Forj\Services;

use WC_Order;
use WC_Order_Item_Product;
use WP_User;

/**
 * Builds the POST /commerce/purchases body for one order line item.
 */
final class PurchasePayload
{
    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public function __construct(
        private readonly Settings $settings,
    ) {}

    /**
     * @return array<string, mixed>|null Null when the buyer has no Wicket person UUID.
     */
    public function build(WC_Order $order, WC_Order_Item_Product $item): ?array
    {
        $user = $order->get_user();
        $uuid = $user instanceof WP_User ? $this->personUuid($user) : null;

        if ($uuid === null) {
            return null;
        }

        $namespaces = $this->settings->namespaces();
        $quantity = max(1, (int) $item->get_quantity());
        $subtotal = (float) $item->get_subtotal();
        $total = (float) $item->get_total();
        $paidAt = ($order->get_date_paid() ?? $order->get_date_created())?->getTimestamp() ?? time();

        $payload = [
            'external_ids' => [['namespace' => $namespaces['order_item'], 'id' => (string) $item->get_id()]],
            'purchased_at' => gmdate('Y-m-d\TH:i:s\Z', $paidAt),
            // Forj prices are per unit, before discount.
            'price' => round($subtotal / $quantity, 2),
            'discount' => round(max(0.0, $subtotal - $total) / $quantity, 2),
            'currency_code' => $order->get_currency(),
            'entitlement' => $this->entitlement($order, $item, $paidAt),
            'product' => [
                'external_ids' => [['namespace' => $namespaces['product'], 'id' => (string) $item->get_product_id()]],
            ],
            'user' => [
                'email' => $user->user_email ?: $order->get_billing_email(),
                'first_name' => $user->first_name ?: $order->get_billing_first_name(),
                'last_name' => $user->last_name ?: $order->get_billing_last_name(),
                'external_ids' => [['namespace' => $namespaces['person'], 'id' => $uuid]],
            ],
        ];

        $filtered = apply_filters('wicket_forj_purchase_payload', $payload, $order, $item);

        return is_array($filtered) ? $filtered : $payload;
    }

    /**
     * Wicket sites log people in with their person UUID as the WordPress login.
     * Forj matches external IDs case-sensitively, so the value is sent unchanged.
     */
    public function personUuid(WP_User $user): ?string
    {
        $login = (string) $user->user_login;

        return preg_match(self::UUID_PATTERN, $login) === 1 ? $login : null;
    }

    /**
     * Subscription purchases run for the paid term; one-off purchases never expire.
     *
     * @return array{starts_on: string|null, expires_on: string|null}
     */
    private function entitlement(WC_Order $order, WC_Order_Item_Product $item, int $paidAt): array
    {
        if (function_exists('wcs_get_subscriptions_for_order')) {
            $subscriptions = wcs_get_subscriptions_for_order($order, ['order_type' => ['parent', 'renewal']]);

            foreach ($subscriptions as $subscription) {
                if (!$subscription->has_product($item->get_product_id())) {
                    continue;
                }

                $endsAt = (int) $subscription->get_time('next_payment') ?: (int) $subscription->get_time('end');

                return [
                    'starts_on' => gmdate('Y-m-d', $paidAt),
                    'expires_on' => $endsAt > 0 ? gmdate('Y-m-d', $endsAt) : null,
                ];
            }
        }

        return ['starts_on' => null, 'expires_on' => null];
    }
}
