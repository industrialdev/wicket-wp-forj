<?php

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

// Removes the connection settings, including the encrypted credentials.
// Line-item meta stays on orders as the audit trail of what was sent to Forj.
delete_option('wicket_forj_settings');
