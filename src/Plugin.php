<?php

declare(strict_types=1);

namespace Wicket\Forj;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Wicket\Forj\Services\Admin;
use Wicket\Forj\Services\ForjClient;
use Wicket\Forj\Services\PurchasePayload;
use Wicket\Forj\Services\PurchaseSync;
use Wicket\Forj\Services\Settings;

final class Plugin
{
    private static ?self $instance = null;

    /** @var array<class-string, object> */
    private array $services = [];

    private bool $booted = false;

    /**
     * Pure constructor: zero side effects, no hooks registered, no services booted.
     */
    public function __construct(
        private readonly PluginContext $context,
    ) {}

    public static function init(PluginContext $context): self
    {
        if (self::$instance === null) {
            self::$instance = new self($context);
            self::$instance->boot();
        }

        return self::$instance;
    }

    public static function reset(): void
    {
        self::$instance = null;
    }

    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        $this->booted = true;
        $this->registerServices();
    }

    public function isBooted(): bool
    {
        return $this->booted;
    }

    public function getContext(): PluginContext
    {
        return $this->context;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T|null
     */
    public function get(string $class): ?object
    {
        $service = $this->services[$class] ?? null;

        return $service instanceof $class ? $service : null;
    }

    public function declareHposCompatibility(): void
    {
        if (class_exists(FeaturesUtil::class)) {
            FeaturesUtil::declare_compatibility('custom_order_tables', $this->context->mainFile, true);
        }
    }

    private function registerServices(): void
    {
        $settings = new Settings();
        $client = new ForjClient($settings);
        $sync = new PurchaseSync($settings, $client, new PurchasePayload($settings));
        $admin = new Admin($this->context, $settings, $client, $sync);

        $this->services = [
            Settings::class => $settings,
            ForjClient::class => $client,
            PurchaseSync::class => $sync,
            Admin::class => $admin,
        ];

        add_action('before_woocommerce_init', [$this, 'declareHposCompatibility']);

        // Order events.
        add_action('woocommerce_order_status_processing', [$sync, 'queueOrder']);
        add_action('woocommerce_order_status_completed', [$sync, 'queueOrder']);
        add_action('woocommerce_order_status_cancelled', [$sync, 'cancelOrder']);
        add_action('woocommerce_order_status_refunded', [$sync, 'cancelOrder']);
        add_action('woocommerce_order_refunded', [$sync, 'handleRefund'], 10, 2);

        // Action Scheduler jobs; args are [line item ID, attempt].
        add_action(PurchaseSync::SEND, [$sync, 'send'], 10, 2);
        add_action(PurchaseSync::CHECK, [$sync, 'check'], 10, 2);
        add_action(PurchaseSync::CANCEL, [$sync, 'cancel'], 10, 2);

        // Admin.
        add_action('admin_menu', [$admin, 'addMenu']);
        add_action('admin_post_wicket_forj_save', [$admin, 'handleSave']);
        add_action('admin_post_wicket_forj_retry', [$admin, 'handleRetry']);
        add_action('woocommerce_product_options_general_product_data', [$admin, 'renderProductField']);
        add_action('woocommerce_admin_process_product_object', [$admin, 'saveProductField']);
        add_action('woocommerce_after_order_itemmeta', [$admin, 'renderItemStatus'], 10, 2);
        add_filter('woocommerce_hidden_order_itemmeta', [$admin, 'hideItemMeta']);
        add_filter('woocommerce_order_actions', [$admin, 'addOrderAction']);
        add_action('woocommerce_order_action_' . Admin::ORDER_ACTION, [$admin, 'handleOrderAction']);
    }
}
