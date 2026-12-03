---
title: "Forj Learn Settings and Support"
audience: [implementer, support]
wp_admin_path: "WooCommerce → Forj Learn"
php_class: Wicket\Forj\Services\Settings
db_option_prefix: wicket_forj_settings
source_files: ["src/Services/Settings.php", "src/Services/Admin.php", "src/Services/PurchaseSync.php", "views/settings-page.php"]
---

# Forj Learn Settings and Support

When an order reaches Processing or Completed, the plugin records each Forj Learn line item as a purchase in Forj. Forj then grants course access to the buyer. Refunds and cancellations remove that access. For the big picture, read [How Forj Learn Works](how-it-works.md) first.

## Requirements

- PHP 8.3+, WordPress 6.5+, WooCommerce
- WooCommerce Subscriptions, only for subscription course products
- A Forj API key and secret for each environment (Forj admin: community settings > Integrations > generate API keys). Keys belong to one Forj community, and course products must be linked in that same community.
- Buyers must log in with their Wicket account. The plugin identifies them by their Wicket person UUID.
- A working cron. Sending runs on Action Scheduler, which WP-Cron or a server cron triggers. If the site sets `DISABLE_WP_CRON`, a server cron must run every minute, or purchases wait until someone loads the admin.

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

Turns sending on or off. While it is off:

- Paid orders are not sent, and turning sending back on does not send them. To send one, open the order and choose **Send to Forj Learn** under Order actions. **Retry all failed** does not find these orders, because they never failed.
- Jobs that were already queued fail with "Sending to Forj is turned off". **Retry all failed** picks these up.
- Products can still be marked **Forj Learn product**.

Use this switch to configure and test before go-live. Orders paid before go-live stay unsent, which is what you want when the previous LMS already handled them.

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

Order notes record each step. "Queued for sending" appears when the order is paid. Sending runs in the background, so "recorded" follows a minute or so later. Its Forj purchase ID is Forj's own reference for the purchase: quote it to Forj support. For every status, message and note in order, with the waits between them, see [Order Timelines](order-timelines.md).

| Status | Meaning | Action |
|---|---|---|
| sent | Forj recorded the purchase and is granting course access on its side. A check is scheduled. | None |
| fulfilled | Forj granted access. | None |
| pending | Forj has not finished after about 30 minutes, often because the course is unpublished or enrollment is off. Forj keeps retrying on its side. | Check the course in Forj, then use **Send to Forj Learn** to check again |
| failed | The purchase could not be recorded or fulfilled. The reason shows under the status and in an order note. | Fix the cause, then retry |
| cancelling | A cancellation was sent. A check is scheduled. | None |
| cancelled | Forj removed access. | None |

Common failure reasons:

- **No Wicket person UUID**: the customer did not log in with a Wicket account. Link the order to the correct Wicket user, then retry.
- **Product reference resolves to nothing purchasable** (or similar): the Forj course does not have this product's external ID. See [Link a Course Product to Forj](../guides/link-a-course-product.md).
- **HTTP 401 or 403**: the credentials are wrong or lack access. Check them, then retry.
- **A message about the user or an identifier already in use**: the buyer's Wicket person UUID is already linked to a different Forj account, often a duplicate. Resolve the accounts in Forj, then retry. See [Who gets the course](how-it-works.md#who-gets-the-course).
- **Forj already has a purchase for a different person or product under this line item ID**: line item IDs are unique within one site's database only. Another copy of the site (usually a staging copy of production, still set to Production) or a database restore has already sent this ID to Forj. Retrying fails the same way. Grant access in Forj by hand, and switch any staging copy to Staging before placing orders on it.

## Retrying

- **Send to Forj Learn** (order screen, Order actions): queues whatever each Forj line item on that order still needs. Failed items are sent again; sent and pending items are checked again. On a cancelled or refunded order, a failed item is cancelled instead.
  - A check on a sent or pending item does not resend anything. The status changes only when Forj's answer changes. The plugin keeps asking for about 30 minutes, so a pending item can look unchanged for that long. Fix the cause in Forj first, for example by publishing the course.
- **Retry all failed** (WooCommerce → Forj Learn): does the same for every failed line item, up to 200 at a time.

A line item is never recorded twice. If Forj already has it, the plugin reads the existing purchase back and marks the item sent. If that purchase is for a different person or product, the item fails instead (see below).

## Subscriptions

- The first order and each paid renewal order are sent as separate purchases.
- Each purchase gives access from its payment date until the subscription's next payment date. If a renewal is not paid, access ends on that date.
- Cancelling the subscription itself does not remove access early. Access runs to the end of the paid period. Refunding or cancelling an order removes that order's access.
- One-off (non-subscription) purchases never expire.

## Refunds and cancellations

- Cancelling or fully refunding an order cancels every Forj purchase on it.
- Refunding a whole line item cancels that purchase.
- A partial refund adds an order note and leaves access unchanged.
- After Forj cancels a purchase, the same line item cannot be sent again. Place a new order instead.

## Volume and timing

The plugin sends at most 80 requests per minute, below Forj's limit of 100. Each purchase needs at least two requests (record, then check). In a launch spike, purchases queue and are processed in order. About 2,000 purchases take roughly 50 minutes. Rate limits and server errors are retried with backoff (1, 2, 4, 8 and 16 minutes) before the item fails.

## Logs

WooCommerce → Status → Logs, source `wicket-forj`. The settings page links there.

An entry is written each time a line item changes status and each time a request is retried. Each entry names the order, the line item and the item name:

`Order #1770, item 14 ("Wood Design Webinar"): failed. Product reference resolves to nothing purchasable`

The item number is the order's line item ID, not a product ID. The order's notes show the main events too.

Expand **Additional context** under an entry for the details:

| Field | Meaning |
|---|---|
| `order_id`, `item_id`, `product_id` | WooCommerce IDs |
| `purchase_id` | Forj's purchase ID, once Forj has recorded the purchase |
| `environment` | `prod` or `stage` |
| `job`, `attempt` | `wicket_forj_send`, `wicket_forj_check` or `wicket_forj_cancel`, and its retry number (0 is the first try). Matches WooCommerce → Status → Scheduled Actions, group `wicket-forj` |
| `forj_requests` | Each request the job sent: method and URL, the body sent, and Forj's response code and body |

Forj's response is often the quickest way to see what went wrong. For example, `product.name` in a successful response shows which Forj course or bundle the product is linked to.

Request and response bodies contain the buyer's name, email and Wicket person UUID. API keys and secrets are never logged. WooCommerce deletes old logs after the retention period on the **Settings** tab of the Logs page.

## Go-live checklist

1. Enter Production credentials. Keep the environment on Staging until cutover.
2. Flag each course product and link it in the production Forj community, the one the Production keys belong to. Links made in the sandbox community do not carry over. See [Link a Course Product to Forj](../guides/link-a-course-product.md).
3. Confirm cron runs: WooCommerce → Status → Scheduled Actions should show no past-due actions.
4. At cutover, switch the environment to Production, confirm **CONNECTED**, and turn on sending.
5. Turn off any webhooks that sent the same orders to the previous LMS (for NCSEA, the Path LMS webhooks in WooCommerce → Settings → Advanced → Webhooks).
6. Place a test order and confirm the line item reaches **fulfilled**.
