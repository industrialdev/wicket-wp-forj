<?php

/**
 * Plugin Name: Wicket Forj Learn
 * Plugin URI: https://github.com/industrialdev/wicket-wp-forj
 * Description: Records WooCommerce course purchases in Forj Learn.
 * Version: 0.1.2
 * Requires at least: 6.5
 * Requires PHP: 8.3
 * Requires Plugins: woocommerce
 * Author: Wicket Inc.
 * Author URI: https://wicket.io
 * Text Domain: wicket-forj
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html.
 */

declare(strict_types=1);

namespace Wicket\Forj;

defined('ABSPATH') || exit;

define('WICKET_FORJ_VERSION', get_file_data(__FILE__, ['Version' => 'Version'])['Version']);

$autoloader = __DIR__ . '/vendor/autoload.php';
if (!file_exists($autoloader)) {
    add_action('admin_notices', static function (): void {
        echo '<div class="notice notice-error"><p>'
            . esc_html('Wicket Forj Learn dependencies are missing. Run `composer install --no-dev -o` inside the plugin directory.')
            . '</p></div>';
    });

    return;
}

require_once $autoloader;

add_action('plugins_loaded', static function (): void {
    Plugin::init(PluginContext::fromFile(__FILE__));
});
