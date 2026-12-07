---
title: "Order Timelines: What You See and When"
audience: [implementer, support]
source_files: ["src/Services/PurchaseSync.php", "src/Services/Admin.php"]
---

# Order Timelines: What You See and When

Nothing between WooCommerce and Forj is instant. Every step runs as a background job, and Forj does its own part (granting or removing access) in the background too. This page shows what the order screen says at each step, and how long the wait is before the next one.

Three rules explain every wait:

- **Background run**: a queued job runs on the site's next background run, usually within a minute. It depends on cron. See [Requirements](settings-forj-learn.md#requirements).
- **Two-minute check**: after sending a purchase or a cancellation, the plugin waits 2 minutes before asking Forj how it went.
- **Growing re-checks**: if Forj is not done, the plugin asks again after 1, 2, 4, 8 and 16 minutes, then stops. Nothing changes on the order between checks.

The order screen does not refresh itself. Reload it to see changes. "Status" below is the **Forj Learn:** line under the line item.

## Buying a course

| Step | What the order shows | Then |
|---|---|---|
| 1. Order is paid (Processing or Completed) | No status yet. Note: `Forj Learn: queued "Course" for sending.` | Wait for the next background run |
| 2. Purchase sent to Forj, and Forj accepts it | Status **sent**: "Sent to Forj. Waiting for Forj to grant course access." Note: `Forj Learn: sent "Course" to Forj (Forj purchase ID …).` | Wait 2 minutes |
| 3. Forj has granted access | Status **fulfilled**: "Forj granted access." Note: `Forj Learn: access granted for "Course".` | Done |

Forj usually grants access within those 2 minutes. The buyer can often see the course in Forj before the order says **fulfilled**.

If Forj has not granted access at step 3:

| Step | What the order shows | Then |
|---|---|---|
| 3a. Forj not done yet | No change | Re-checks after 1, 2, 4, 8 and 16 minutes |
| 3b. Still not done at the last check, about 33 minutes after step 2 | Status **pending**: 'Forj status is still "pending_availability". …' No note. | The plugin stops checking. Forj keeps retrying and grants access once the course is available, for example when it is published. The order keeps saying **pending** until someone uses **Send to Forj Learn** to check again |

Subscription renewals follow the same timeline. Each paid renewal order is its own purchase.

## When buying goes wrong

| Problem | When it shows | What the order shows |
|---|---|---|
| Buyer has no Wicket person UUID (not logged in with Wicket) | Step 2, nothing is sent | Status **failed**. Note: `Forj Learn: "Course" failed. The customer has no Wicket person UUID, so the purchase was not sent.` |
| Forj rejects the purchase, for example the course is not linked, or the person is linked to another Forj account | Step 2 | Status **failed** with Forj's reason. Note: `Forj Learn: "Course" failed. <reason>` |
| Forj is busy or unreachable (rate limit, server error, timeout) | Step 2 is retried after 1, 2, 4, 8 and 16 minutes. The order does not change meanwhile; the log shows a warning per retry | After the last retry, about 31 minutes later: status **failed**, for example "Forj answered HTTP 429." |
| Forj fails to grant access | At a check | Status **failed**: "Forj could not fulfil the purchase (fulfillment_status: error)." |
| Sending is turned off | At payment | Nothing is queued and no note is added. A job that was already queued fails with "Sending to Forj is turned off in WooCommerce > Forj Learn." |

Fix the cause, then retry. See [Retrying](settings-forj-learn.md#retrying).

## Refunding or cancelling

This applies when an order is cancelled or fully refunded, or when one line is refunded in full.

| Step | What the order shows | Then |
|---|---|---|
| 1. Refund or cancellation in WooCommerce | Note: `Forj Learn: queued cancellation of "Course".` The Forj status does not change yet (for example, still **fulfilled**) | Wait for the next background run |
| 2. Forj accepts the cancellation | Status **cancelling**: "Cancellation requested." Note: `Forj Learn: cancellation requested for "Course".` | Wait 2 minutes. Forj removes access in the background |
| 3. Forj has removed access | Status **cancelled**: "Forj status: cancelled." Note: `Forj Learn: access to "Course" is cancelled.` | Done. This line cannot be sent again; place a new order instead |

If Forj has not confirmed at step 3, the plugin re-checks after 1, 2, 4, 8 and 16 minutes. After about 33 minutes the status stays **cancelling** with "Forj has not confirmed the cancellation yet." Use **Send to Forj Learn** to check again later.

Other cases:

- **Partial refund**: straight away, a note `Forj Learn: partial refund on "Course". Course access is unchanged.` Nothing is sent to Forj.
- **Cancelled before it was sent**: if the order is cancelled before step 2 of buying, the queued job sends nothing.
- **Forj never had the purchase**: status **cancelled**: "Not found in Forj, so there was nothing to cancel." No note.
- **Forj's Learners tab** can still list the person after step 3, even though Forj reports their access removed.

## Send to Forj Learn (order action)

Straight away, a note `Forj Learn: queued N line item(s).` What happens next depends on each line's status:

| Status before | What it does |
|---|---|
| none, or **failed** | Sends the purchase again: the buying timeline from step 2 |
| **failed** on a cancelled or refunded order | Sends the cancellation again: the cancelling timeline from step 2 |
| **sent** or **pending** | Checks again. The status changes only when Forj's answer changes, so it can look unchanged for up to 33 minutes |
| **cancelling** | Checks again: the cancelling timeline from step 3 |
| **fulfilled** or **cancelled** | Nothing |

**Retry all failed** on the settings page does the same for every failed line item.
