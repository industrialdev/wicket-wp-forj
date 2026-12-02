---
title: "Forj Learn Settings and Support"
audience: [implementer, support]
wp_admin_path: "WooCommerce → Forj Learn"
php_class: Wicket\Forj\Services\Settings
db_option_prefix: wicket_forj_settings
source_files: ["src/Services/Settings.php", "src/Services/Admin.php", "views/settings-page.php"]
---

# Forj Learn Settings and Support

When an order reaches Processing or Completed, the plugin records each Forj Learn line item as a purchase in Forj. Forj then grants course access to the buyer. Refunds and cancellations remove that access.

## Requirements

- PHP 8.3+, WordPress 6.5+, WooCommerce
- WooCommerce Subscriptions, only for subscription course products
- A Forj API key and secret for each environment (Forj admin: community settings > Integrations > generate API keys)
- Buyers must log in with their Wicket account. The plugin identifies them by their Wicket person UUID.

## Status

A green **CONNECTED** label means Forj accepted the active credentials when the page loaded. **NOT CONNECTED** means the credentials are missing, wrong, or Forj is unreachable.

## Environment

Chooses which credential set the plugin uses: **Staging** (the Forj sandbox) or **Production**.

Default: Staging.

> **Warning:** a copy of the production database carries this setting. Switch any copy (local, staging) to Staging before it runs, or it can send real purchases to production Forj.

| | |
|---|---|
| Option key | `wicket_forj_settings['environment']` (`prod` or `stage`) |
| Default | `stage` |

## Sending

Turns sending on or off. While it is off, new orders are not queued, and jobs that are already queued fail with "Sending to Forj is turned off". Use this switch to configure and test before go-live.

Default: off.

| | |
|---|---|
| Option key | `wicket_forj_settings['enabled']` |
| Default | `false` |

## Forj Production / Forj Staging

Each section holds one credential set.

- **Base URL**: the Forj API address. Must start with `https://`. An empty or invalid value falls back to the default.
- **API key** and **API secret**: write-only. The page never shows a saved value. Leave a field blank to keep the saved value; type a new value to replace it. Values are encrypted in the database with a key derived from the site's auth salt. If the salts change, re-enter both values.

| | |
|---|---|
| Option keys | `wicket_forj_settings['prod']`, `wicket_forj_settings['stage']` (`base_url`, `api_key`, `api_secret`) |
| Default base URL | `https://api.mobilize.io/v1.1` |

## Line-item statuses

Each Forj line item on an order shows a status under the item name.

| Status | Meaning | Action |
|---|---|---|
| sent | Forj received the purchase. A fulfilment check is scheduled. | None |
| fulfilled | Forj granted access. | None |
| pending | Forj has not finished after about 30 minutes, often because the course is unpublished or enrollment is off. Forj keeps retrying on its side. | Check the course in Forj, then use **Send to Forj Learn** to check again |
| failed | The purchase could not be recorded or fulfilled. The reason shows under the status and in an order note. | Fix the cause, then retry |
| cancelling | A cancellation was sent. A check is scheduled. | None |
| cancelled | Forj removed access. | None |

Common failure reasons:

- **No Wicket person UUID**: the customer did not log in with a Wicket account. Link the order to the correct Wicket user, then retry.
- **Product reference resolves to nothing purchasable** (or similar): the Forj course does not have this product's external ID. See [Link a Course Product to Forj](../guides/link-a-course-product.md).
- **HTTP 401 or 403**: the credentials are wrong or lack access. Check them, then retry.

## Retrying

- **Send to Forj Learn** (order screen, Order actions): queues whatever each Forj line item on that order still needs. Failed items are sent again; sent and pending items are checked again. On a cancelled or refunded order, a failed item is cancelled instead.
- **Retry all failed** (WooCommerce → Forj Learn): does the same for every failed line item, up to 200 at a time.

A line item is never recorded twice. If Forj already has it, the plugin reads the existing purchase back and marks the item sent.

## Refunds and cancellations

- Cancelling or fully refunding an order cancels every Forj purchase on it.
- Refunding a whole line item cancels that purchase.
- A partial refund adds an order note and leaves access unchanged.
- After Forj cancels a purchase, the same line item cannot be sent again. Place a new order instead.

## Volume and timing

The plugin sends at most 80 requests per minute, below Forj's limit of 100. Each purchase needs at least two requests (record, then check). In a launch spike, purchases queue and are processed in order. About 2,000 purchases take roughly 50 minutes. Rate limits and server errors are retried with backoff (1, 2, 4, 8 and 16 minutes) before the item fails.

## Logs

WooCommerce → Status → Logs, source `wicket-forj`. The settings page links there.

## Go-live checklist

1. Enter Production credentials. Keep the environment on Staging until cutover.
2. Flag each course product and link it in Forj. See [Link a Course Product to Forj](../guides/link-a-course-product.md).
3. At cutover, switch the environment to Production, confirm **CONNECTED**, and turn on sending.
4. Turn off any webhooks that sent the same orders to the previous LMS (for NCSEA, the Path LMS webhooks in WooCommerce → Settings → Advanced → Webhooks).
5. Place a test order and confirm the line item reaches **fulfilled**.
