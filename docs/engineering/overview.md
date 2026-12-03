---
title: "Engineering Overview"
audience: [developer, agent]
php_class: Wicket\Forj\Services\PurchaseSync
source_files: ["wicket-wp-forj.php", "src/Plugin.php", "src/Services/Settings.php", "src/Services/ForjClient.php", "src/Services/PurchasePayload.php", "src/Services/PurchaseSync.php", "src/Services/Admin.php"]
---

# Engineering Overview

For what the plugin does and why, read [How Forj Learn Works](../product/how-it-works.md) first.

## Shape

The plugin follows the atlas plugin-initialization convention. The main file only guards, loads the Composer autoloader and boots `Plugin` on `plugins_loaded`. `Plugin` builds the services and registers every hook. Services never call `add_action` or `add_filter`.

| Class | Role |
|---|---|
| `Plugin` | Builds services, registers hooks, declares HPOS compatibility |
| `Services\Settings` | `wicket_forj_settings` option: environment, enable flag, prod/stage credential sets; sodium encryption; namespaces |
| `Services\ForjClient` | `wp_remote_request` wrapper with Basic auth, a per-minute request budget and a record of requests for log context |
| `Services\PurchasePayload` | Builds the `POST /commerce/purchases` body for one line item |
| `Services\PurchaseSync` | Order triggers, Action Scheduler jobs, line-item status |
| `Services\Admin` | Settings page, product checkbox, line-item status display, order action |

The plugin has no dependency on any Wicket base plugin. It needs WooCommerce, and WooCommerce Subscriptions for subscription entitlements.

## Flow

```
order -> processing/completed      queueOrder(): schedule wicket_forj_send for flagged items with no status, plus a "queued" order note
wicket_forj_send   [item, attempt] POST /commerce/purchases
                                     201 -> status sent, store purchase id, schedule check (+2 min)
                                     422 -> GET purchase: 200, same person and product -> sent (already recorded)
                                            200, other person or product, or 404 -> failed
                                     429 / 5xx / transport -> retry with backoff, then failed
                                     other 4xx -> failed
wicket_forj_check  [item, attempt] GET /commerce/purchases/woocommerce-order-item:{item}
                                     fulfilled -> fulfilled; error -> failed; cancelled/rescinded -> cancelled
                                     received/pending_availability -> re-check with backoff, then pending
order -> cancelled/refunded        cancelOrder(): schedule wicket_forj_cancel for recorded items, plus a "queued cancellation" note
woocommerce_order_refunded         handleRefund(): full line-item refund -> cancel (same note); partial -> order note
                                   A full refund fires both hooks; dedupe leaves one job and one note.
wicket_forj_cancel [item, attempt] POST .../cancel -> 202: cancelling + check; 404: cancelled
```

Backoff: 60 × 2^attempt seconds (1, 2, 4, 8, 16 minutes), then `failed`. When the request budget for the current minute is spent, a job reschedules itself 60 seconds later without using an attempt.

Every job re-reads the line-item status first, so a duplicate or late job does nothing. Order-event scheduling is deduped with `as_has_scheduled_action()`. In-job reschedules skip that check, because Action Scheduler counts the running action as scheduled.

A send job also does nothing if the order is no longer Processing or Completed. If sending is turned off, a job marks the item failed so it appears in the retry list.

## Logging

`PurchaseSync::log()` writes to the WooCommerce logger, source `wicket-forj`: `error` when an item fails, `info` for other status changes, `warning` for each retry. The message is `Order #{order number}, item {line item ID} ("{item name}"): {status}. {message}`.

Context, shown as **Additional context** in the log viewer: `order_id`, `item_id`, `product_id`, `purchase_id` (once set), `environment`, `job`, `attempt` and `forj_requests`. `ForjClient` records each request in memory as `request` (method and URL), `body` (if any), `response_code` and `response`, never headers. `PurchaseSync::begin()` clears that record when a job starts, so an entry carries only its own job's requests. Bodies include the buyer's email, name and person UUID.

## Payload

| Field | Source |
|---|---|
| `external_ids` | `woocommerce-order-item:{line item ID}` |
| `purchased_at` | Order date paid, else date created (UTC) |
| `price` | Line subtotal ÷ quantity |
| `discount` | (Line subtotal − line total) ÷ quantity |
| `currency_code` | Order currency |
| `entitlement` | Subscription line: date paid → subscription `next_payment`, else `end`. One-off: `null`/`null` (no expiry) |
| `product.external_ids` | `woocommerce-product-id:{product ID}` |
| `user` | `wicket-person-uuid:{user_login}` plus email and names from the WP user, falling back to billing |

The person UUID is the customer's `user_login`, validated as a UUID and sent unchanged. Forj matches external IDs case-sensitively. With no UUID, the item fails and nothing is sent. Forj's purchase API has no pricing-tier field; the tier belongs to the Forj user.

## Storage

| Key | Where | Value |
|---|---|---|
| `wicket_forj_settings` | Option, autoload off | `environment`, `enabled`, `prod` and `stage` arrays with `base_url`, `api_key`, `api_secret` (encrypted) |
| `_wicket_forj_enabled` | Product meta | `yes` / `no` |
| `_wicket_forj_status` | Line-item meta | `sent`, `fulfilled`, `pending`, `failed`, `cancelling`, `cancelled` |
| `_wicket_forj_purchase_id` | Line-item meta | Forj purchase UUID |
| `_wicket_forj_message` | Line-item meta | Last result or error |
| `wicket_forj_rate_{minute}` | Transient | Requests used in that minute |

Secrets use `sodium_crypto_secretbox` with a key derived from `wp_salt('auth')`. They are never rendered; a blank submit keeps the stored value. `uninstall.php` deletes the option and keeps line-item meta as an audit trail.

## Hooks

Registered by `Plugin` (priority 10):

| Hook | Callback |
|---|---|
| `woocommerce_order_status_processing`, `woocommerce_order_status_completed` | `PurchaseSync::queueOrder` |
| `woocommerce_order_status_cancelled`, `woocommerce_order_status_refunded` | `PurchaseSync::cancelOrder` |
| `woocommerce_order_refunded` (2 args) | `PurchaseSync::handleRefund` |
| `wicket_forj_send`, `wicket_forj_check`, `wicket_forj_cancel` (2 args, group `wicket-forj`) | `PurchaseSync::send`, `check`, `cancel` |
| `admin_menu`, `admin_post_wicket_forj_save`, `admin_post_wicket_forj_retry` | `Admin` |
| `woocommerce_product_options_general_product_data`, `woocommerce_admin_process_product_object` | `Admin` product checkbox |
| `woocommerce_after_order_itemmeta` (2 args) | `Admin::renderItemStatus` |
| `woocommerce_hidden_order_itemmeta` (filter) | `Admin::hideItemMeta`: hides the raw `_wicket_forj_*` rows that `renderItemStatus` replaces |
| `woocommerce_order_actions`, `woocommerce_order_action_wicket_forj_send` | `Admin` order action |
| `before_woocommerce_init` | `Plugin::declareHposCompatibility` |

Filters the plugin applies:

| Filter | Args | Use |
|---|---|---|
| `wicket_forj_namespaces` | `array{person, product, order_item}` | Override external-ID namespaces. The person namespace must match Forj's SSO mapping and the MDP setting. Values containing `:` or `/` are ignored. |
| `wicket_forj_purchase_payload` | `array $payload, WC_Order $order, WC_Order_Item_Product $item` | Change the purchase body, for example to add data Forj supports later |

## Forj API

Reference: https://mobilize.readme.io/reference/getting-started. Implementation notes from MDP engineering: Confluence WME "Forj Learn - Development Implementation Notes".

- Basic auth (key:secret). 100 requests per minute per IP; 429 has an empty body.
- 422 covers duplicate purchase IDs, unresolvable products and user conflicts, with undocumented messages. The plugin tells them apart by reading the purchase back.
- `woocommerce-order-item` is the plugin's own namespace; Forj leaves purchase namespaces to the caller. Line item IDs are unique only within one database: a staging copy or a restored backup issues them again. So `PurchaseSync::isSamePurchase()` accepts a read-back only when a person external ID (or, failing that, the email) and a product external ID match what was sent.
- `GET /membership_tiers` backs the connected flag.
- User resolution (create-purchase reference): Forj tries `user.id`, then each `user.external_ids` entry, then `email`. No match plus an email creates a user. `first_name`/`last_name` are used only on create. External IDs the user lacks are added; one already linked to another resource returns 422.
- Cancel is asynchronous: 202 returns before Forj revokes access, so the plugin confirms with a later GET. `rescinded` means Forj ended the purchase because its external IDs changed; the plugin treats it like `cancelled`.

## Tests

Unit tests live in Wicket Warden (`qa/tests/Unit/Forj/`), not in this repo. Run them from the wicket-dev stack:

```
docker compose exec php sh -c 'cd /var/www/qa && composer test:unit:forj'
```

The package has `development` status, so the full Unit suite skips it until promotion.

## Running jobs by hand

Jobs are ordinary Action Scheduler actions in group `wicket-forj`. Run one from WooCommerce → Status → Scheduled Actions (**Run**), or with WP-CLI:

```
wp action-scheduler action run <action ID>
```

- On sites whose Action Scheduler migration from the posts store has not finished (HybridStore), `wp action-scheduler run --group=wicket-forj` fails with "group does not exist". Run actions by ID instead. `wp action-scheduler run` without `--group` runs every due action on the site, not only Forj's.
- `wp eval 'do_action("wicket_forj_check", <item ID>, 5);'` runs one final check now. It records whatever Forj answers (an item Forj has not finished becomes pending) and writes a log entry, which an ordinary check skips while Forj's answer is unchanged.

## Known limits

- One purchase per line item, for the buyer only. Event Tickets Plus attendees and seat purchases are not provisioned.
- Variable products are not supported.
- No "go to your course" link: Forj's API documents no learner URL.
