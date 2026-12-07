---
title: "How Forj Learn Works"
audience: [implementer, support, developer]
source_files: ["src/Services/PurchaseSync.php", "src/Services/PurchasePayload.php", "src/Services/ForjClient.php"]
---

# How Forj Learn Works

WooCommerce sells the course. Forj Learn delivers it. When a member pays for a course product, the plugin tells Forj "this person bought this course", and Forj gives them access. When the order is refunded or cancelled, the plugin tells Forj to remove that access. Nobody enrolls buyers by hand.

It replaces webhook hand-offs to a previous LMS (for NCSEA, Path LMS).

## What has to line up

Forj must recognise the person, the course and the purchase. Each is matched by an external ID: a label (the namespace) plus a value.

| What | External ID | Who sets it up |
|---|---|---|
| Person | `wicket-person-uuid:{Wicket person UUID}` | Nobody: it comes from the buyer's Wicket login. See [Who gets the course](#who-gets-the-course) |
| Course | `woocommerce-product-id:{WooCommerce product ID}` | You, once per course product. See [Link a Course Product to Forj](../guides/link-a-course-product.md) |
| Purchase | `woocommerce-order-item:{line item ID}` | The plugin, automatically |

The line item ID is WooCommerce's number for one line of an order. Logs show it as "item 14". Each course line on an order becomes its own Forj purchase. `woocommerce-order-item` is a label this plugin chose, so it does not appear in Forj's API docs.

## Who gets the course

The plugin does not create Forj accounts itself. Each purchase carries the buyer's Wicket person UUID, email and name, and Forj decides which account gets the course:

| The buyer in Forj | What Forj does |
|---|---|
| Has an account with the same Wicket person UUID | Gives that account the course |
| Has an account with the same email but without the UUID | Matches the email and adds the UUID to that account |
| Has no account | Creates one from the email and name, with the UUID |
| The UUID is already linked to a different Forj account | Rejects the purchase. The line item shows **failed** |

Forj looks up the UUID first and the email only if the UUID finds nobody. Names are used only when Forj creates an account; Forj never renames an existing one.

Forj's API docs do not say whether a new account gets an invitation or welcome email, or how its owner first signs in. Expect them to sign in to Forj through Wicket, which uses the same UUID, and confirm this with Forj for each client.

## What happens to an order

1. **Paid.** Each Forj product line is queued. Order note: "queued for sending".
2. **Sent.** Usually within a minute, a background job sends the purchase and Forj accepts it. Status **sent**. Order note: "sent", with the Forj purchase ID.
3. **Access granted.** Forj grants access on its side. The plugin checks 2 minutes later. Status **fulfilled**. If Forj still cannot grant access after about 30 minutes of checks, usually because the course is unpublished, the status is **pending** and Forj keeps retrying on its side.
4. **Refunded or cancelled.** A full refund or cancellation sends a cancel to Forj. Status **cancelling**, then **cancelled** about 2 minutes later. A partial refund only adds a note.

Every step waits for a background job or for Forj. [Order Timelines](order-timelines.md) shows exactly what the order says at each step, the waits in between, and what happens when something goes wrong.

## Things that surprise people

- **Nothing happens during checkout.** All Forj traffic runs in the background through Action Scheduler, so a slow Forj never slows checkout. The site needs a working cron for this. See [Requirements](settings-forj-learn.md#requirements).
- **Sent is not access.** **sent** means Forj has the purchase. **fulfilled** means the buyer has access.
- **Subscriptions renew as new purchases.** Each paid renewal order is sent as its own purchase, with access until the next payment date. A missed renewal ends access on that date. One-off purchases never expire.
- **Buying the same course again** creates another purchase. Forj accepts it.
- **The Sending switch does not catch up.** Orders paid while it is off are never sent automatically.
- **Send to Forj Learn on a sent or pending item only checks again.** The status changes only when Forj's answer changes, which can take up to 30 minutes of checks.
- **Database copies carry everything.** A copy of production keeps the Production setting, and its line item IDs repeat production's. Switch every copy to Staging before it runs.
- **API keys belong to one Forj community.** Courses must be linked in that same community. Links made in the sandbox community do not carry over to production.
- **Do not change a course's external ID after go-live.** Forj can end purchases on its own (status rescinded) when the external IDs behind them change. The plugin only finds out the next time it checks that line item, so the order can still say **fulfilled**. Ask Forj before changing a link.
- **The plugin stops checking once an item is fulfilled, pending or cancelled.** If Forj changes something later, the order does not update until someone uses **Send to Forj Learn**.
- **Buyers must be logged in with Wicket.** Guest orders fail, because there is no person to match.

## Where to look

| Question | Where |
|---|---|
| Did this order reach Forj? | The order screen: the status under each line item, and the order notes |
| Is the connection working? Is sending on? | WooCommerce → Forj Learn |
| What exactly did Forj say? | WooCommerce → Status → Logs, source `wicket-forj`. Expand **Additional context** |
| What is queued or has run? | WooCommerce → Status → Scheduled Actions, group `wicket-forj` |

## Read next

- [Order Timelines](order-timelines.md): what the order says at each step of buying, cancelling and retrying, and the waits in between
- [Forj Learn Settings and Support](settings-forj-learn.md): each setting, statuses, failure reasons, retrying, logs and the go-live checklist
- [Link a Course Product to Forj](../guides/link-a-course-product.md): the per-course setup in WooCommerce and Forj
- [Engineering Overview](../engineering/overview.md): jobs, payload, hooks and tests
