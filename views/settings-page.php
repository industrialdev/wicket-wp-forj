<?php
/**
 * WooCommerce > Forj Learn settings page.
 *
 * @var Wicket\Forj\Services\Admin $this
 * @var Wicket\Forj\Services\Settings $settings
 * @var bool $configured
 * @var bool $connected
 * @var list<array{order: string, url: string, item: string, message: string}> $failed
 * @var string $notice
 * @var int $count
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

$environment = $settings->environment();
$environments = [
    'stage' => __('Staging', 'wicket-forj'),
    'prod' => __('Production', 'wicket-forj'),
];
?>
<div class="wrap">
    <h1><?php esc_html_e('Forj Learn', 'wicket-forj'); ?></h1>

    <style>
        .wicket-forj-status { padding: 4px 10px; display: inline-block; font-weight: 600; }
        .wicket-forj-status.positive { background-color: #95f02c; }
        .wicket-forj-status.negative { background-color: #f49275; }
    </style>

    <?php if ($notice === 'saved') { ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Settings saved.', 'wicket-forj'); ?></p></div>
    <?php } elseif ($notice === 'retried') { ?>
        <div class="notice notice-success is-dismissible"><p><?php echo esc_html(sprintf(__('%d failed line item(s) queued again.', 'wicket-forj'), $count)); ?></p></div>
    <?php } ?>

    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="wicket_forj_save">
        <?php wp_nonce_field('wicket_forj'); ?>

        <h2><?php esc_html_e('Forj Environment', 'wicket-forj'); ?></h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e('Status', 'wicket-forj'); ?></th>
                <td>
                    <?php if ($connected) { ?>
                        <span class="wicket-forj-status positive"><?php esc_html_e('CONNECTED', 'wicket-forj'); ?></span>
                    <?php } else { ?>
                        <span class="wicket-forj-status negative"><?php esc_html_e('NOT CONNECTED', 'wicket-forj'); ?></span>
                    <?php } ?>
                    <p class="description"><?php echo esc_html(sprintf(
                        $configured ? __('Using the %s credentials.', 'wicket-forj') : __('Add the API key and secret for %s below.', 'wicket-forj'),
                        $environments[$environment],
                    )); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Environment', 'wicket-forj'); ?></th>
                <td>
                    <fieldset>
                        <?php foreach ($environments as $value => $label) { ?>
                            <label>
                                <input type="radio" name="wicket_forj[environment]" value="<?php echo esc_attr($value); ?>" <?php checked($environment, $value); ?>>
                                <?php echo esc_html($label); ?>
                            </label><br>
                        <?php } ?>
                    </fieldset>
                    <p class="description"><?php esc_html_e('Switch any copy of the production database to Staging before it runs, so it cannot send real purchases.', 'wicket-forj'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Sending', 'wicket-forj'); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="wicket_forj[enabled]" value="1" <?php checked($settings->isEnabled()); ?>>
                        <?php esc_html_e('Send course purchases to Forj', 'wicket-forj'); ?>
                    </label>
                    <p class="description"><?php esc_html_e('While this is off, nothing is sent to Forj. Orders paid while it is off are not sent when you turn it back on.', 'wicket-forj'); ?><br><?php esc_html_e('To send one of those, open the order and choose "Send to Forj Learn" under Order actions. You can still tick "Forj Learn product" on products while this is off.', 'wicket-forj'); ?></p>
                </td>
            </tr>
        </table>

        <?php foreach (['prod' => $environments['prod'], 'stage' => $environments['stage']] as $value => $label) { ?>
            <h2><?php echo esc_html(sprintf(__('Forj %s', 'wicket-forj'), $label)); ?></h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="wicket-forj-<?php echo esc_attr($value); ?>-base-url"><?php esc_html_e('Base URL', 'wicket-forj'); ?></label></th>
                    <td>
                        <input type="url" class="regular-text" id="wicket-forj-<?php echo esc_attr($value); ?>-base-url" name="wicket_forj[<?php echo esc_attr($value); ?>][base_url]" value="<?php echo esc_attr($settings->baseUrl($value)); ?>">
                    </td>
                </tr>
                <?php echo $this->secretField($value, 'api_key', __('API key', 'wicket-forj')); ?>
                <?php echo $this->secretField($value, 'api_secret', __('API secret', 'wicket-forj')); ?>
            </table>
        <?php } ?>

        <?php submit_button(); ?>
    </form>

    <h2><?php esc_html_e('Failed purchases', 'wicket-forj'); ?></h2>
    <?php if ($failed === []) { ?>
        <p><?php esc_html_e('No failed line items.', 'wicket-forj'); ?></p>
    <?php } else { ?>
        <table class="widefat striped">
            <thead>
                <tr>
                    <th><?php esc_html_e('Order', 'wicket-forj'); ?></th>
                    <th><?php esc_html_e('Line item', 'wicket-forj'); ?></th>
                    <th><?php esc_html_e('Reason', 'wicket-forj'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($failed as $row) { ?>
                    <tr>
                        <td><a href="<?php echo esc_url($row['url']); ?>">#<?php echo esc_html($row['order']); ?></a></td>
                        <td><?php echo esc_html($row['item']); ?></td>
                        <td><?php echo esc_html($row['message']); ?></td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="wicket_forj_retry">
            <?php wp_nonce_field('wicket_forj'); ?>
            <?php submit_button(__('Retry all failed', 'wicket-forj'), 'secondary'); ?>
        </form>
    <?php } ?>

    <p>
        <a href="<?php echo esc_url(admin_url('admin.php?page=wc-status&tab=logs&source=' . Wicket\Forj\Services\PurchaseSync::GROUP)); ?>">
            <?php esc_html_e('View the Forj Learn log', 'wicket-forj'); ?>
        </a>
    </p>
</div>
