<?php

declare(strict_types=1);

namespace Wicket\Forj\Services;

use WC_Order;
use WC_Order_Item_Product;
use WC_Product;
use Wicket\Forj\PluginContext;

/**
 * Admin UI: the WooCommerce > Forj Learn page, the product checkbox, the
 * line-item status on orders, and the "Send to Forj Learn" order action.
 */
final class Admin
{
    public const PAGE = 'wicket-forj';

    public const ORDER_ACTION = 'wicket_forj_send';

    private const NONCE = 'wicket_forj';

    private const CAPABILITY = 'manage_woocommerce';

    public function __construct(
        private readonly PluginContext $context,
        private readonly Settings $settings,
        private readonly ForjClient $client,
        private readonly PurchaseSync $sync,
    ) {}

    public function addMenu(): void
    {
        add_submenu_page(
            'woocommerce',
            __('Forj Learn', 'wicket-forj'),
            __('Forj Learn', 'wicket-forj'),
            self::CAPABILITY,
            self::PAGE,
            [$this, 'renderPage'],
        );
    }

    public function renderPage(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            return;
        }

        $settings = $this->settings;
        $configured = $settings->credentials() !== null;
        $connected = $configured && $this->client->ping();
        $failed = $this->failedRows();
        // Read-only display flags set by our own redirects.
        $notice = is_string($_GET['wicket_forj_notice'] ?? null) ? sanitize_key($_GET['wicket_forj_notice']) : '';
        $count = is_numeric($_GET['count'] ?? null) ? absint($_GET['count']) : 0;

        include $this->context->path('views/settings-page.php');
    }

    public function handleSave(): void
    {
        $this->authorize();

        $input = wp_unslash($_POST['wicket_forj'] ?? []);
        $this->settings->save(is_array($input) ? $input : []);

        $this->redirect('saved');
    }

    public function handleRetry(): void
    {
        $this->authorize();

        $this->redirect('retried', $this->sync->retryFailed());
    }

    /**
     * Write-only credential input, ported from the base plugin's WicketSecret
     * field. The stored value never reaches the browser; a blank submit keeps it.
     */
    public function secretField(string $environment, string $field, string $label): string
    {
        $id = "wicket-forj-{$environment}-{$field}";
        $saved = $this->settings->hasSecret($environment, $field)
            ? '<p class="description"><em>' . esc_html__('A value is currently saved and hidden for security. Enter a new value to replace it, or leave this blank to keep it.', 'wicket-forj') . '</em></p>'
            : '';

        // The ignore attributes stop password managers filling in the admin's
        // own login here, which would overwrite the secret on save.
        return sprintf(
            '<tr><th scope="row"><label for="%1$s">%2$s</label></th><td>'
            . '<input type="password" id="%1$s" name="wicket_forj[%3$s][%4$s]" value="" class="regular-text"'
            . ' autocomplete="new-password" data-1p-ignore data-lpignore="true" data-bwignore>%5$s</td></tr>',
            esc_attr($id),
            esc_html($label),
            esc_attr($environment),
            esc_attr($field),
            $saved,
        );
    }

    public function renderProductField(): void
    {
        global $product_object;

        $product = $product_object instanceof WC_Product ? $product_object : null;

        echo '<div class="options_group show_if_simple show_if_subscription">';

        woocommerce_wp_checkbox([
            'id' => PurchaseSync::PRODUCT_FLAG,
            'label' => __('Forj Learn product', 'wicket-forj'),
            'description' => __('Record purchases of this product in Forj Learn.', 'wicket-forj'),
            'value' => $product?->get_meta(PurchaseSync::PRODUCT_FLAG) === 'yes' ? 'yes' : 'no',
        ]);

        if ($product !== null && $product->get_id() > 0) {
            printf(
                '<p class="form-field"><label>%s</label><span>%s <code>%s</code> %s <code>%d</code><br>%s <code>%s</code></span></p>',
                esc_html__('Enter on the Forj course', 'wicket-forj'),
                esc_html__('External ID namespace', 'wicket-forj'),
                esc_html($this->settings->namespaces()['product']),
                esc_html__('ID', 'wicket-forj'),
                $product->get_id(),
                esc_html__('Product URL', 'wicket-forj'),
                esc_html((string) get_permalink($product->get_id())),
            );
        }

        echo '</div>';
    }

    public function saveProductField(mixed $product): void
    {
        if (!$product instanceof WC_Product) {
            return;
        }

        // WooCommerce checks the product edit nonce before this hook runs.
        $enabled = !empty($_POST[PurchaseSync::PRODUCT_FLAG]) && $product->is_type(['simple', 'subscription']);

        $product->update_meta_data(PurchaseSync::PRODUCT_FLAG, $enabled ? 'yes' : 'no');
    }

    /**
     * renderItemStatus() shows the same data, so the raw meta rows stay hidden.
     *
     * @return array<mixed>
     */
    public function hideItemMeta(mixed $keys): array
    {
        return array_merge(is_array($keys) ? $keys : [], [
            PurchaseSync::META_STATUS,
            PurchaseSync::META_MESSAGE,
            PurchaseSync::META_PURCHASE_ID,
        ]);
    }

    public function renderItemStatus(mixed $itemId, mixed $item): void
    {
        if (!$item instanceof WC_Order_Item_Product) {
            return;
        }

        $status = (string) $item->get_meta(PurchaseSync::META_STATUS);

        if ($status === '') {
            return;
        }

        $purchaseId = (string) $item->get_meta(PurchaseSync::META_PURCHASE_ID);

        printf(
            '<p class="wicket-forj-item-status"><strong>%s</strong> %s%s<br><small>%s</small></p>',
            esc_html__('Forj Learn:', 'wicket-forj'),
            esc_html($status),
            $purchaseId === '' ? '' : ' (' . esc_html($purchaseId) . ')',
            esc_html((string) $item->get_meta(PurchaseSync::META_MESSAGE)),
        );
    }

    /**
     * @return array<mixed>
     */
    public function addOrderAction(mixed $actions): array
    {
        $actions = is_array($actions) ? $actions : [];
        $actions[self::ORDER_ACTION] = __('Send to Forj Learn', 'wicket-forj');

        return $actions;
    }

    public function handleOrderAction(mixed $order): void
    {
        if (!$order instanceof WC_Order) {
            return;
        }

        $queued = $this->sync->resendOrder($order);
        $order->add_order_note(sprintf(__('Forj Learn: queued %d line item(s).', 'wicket-forj'), $queued));
    }

    /**
     * @return list<array{order: string, url: string, item: string, message: string}>
     */
    private function failedRows(): array
    {
        $rows = [];

        foreach ($this->sync->failedItemIds() as $itemId) {
            $loaded = $this->sync->lineItem($itemId);

            if ($loaded === null) {
                continue;
            }

            [$order, $item] = $loaded;

            $rows[] = [
                'order' => (string) $order->get_order_number(),
                'url' => $order->get_edit_order_url(),
                'item' => $item->get_name(),
                'message' => (string) $item->get_meta(PurchaseSync::META_MESSAGE),
            ];
        }

        return $rows;
    }

    private function authorize(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You are not allowed to manage Forj Learn.', 'wicket-forj'), 403);
        }

        check_admin_referer(self::NONCE);
    }

    private function redirect(string $notice, int $count = 0): never
    {
        wp_safe_redirect(add_query_arg(
            ['page' => self::PAGE, 'wicket_forj_notice' => $notice, 'count' => $count],
            admin_url('admin.php'),
        ));

        exit;
    }
}
