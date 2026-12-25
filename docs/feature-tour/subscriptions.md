# Subscriptions

A subscription represents one email address waiting for one exact Commerce variant. It also records the site, store, and language needed to send the correct message.

## Subscription States

A subscription can move through these states:

- **Pending verification** means email verification is required and the customer has not yet used their signed verification link.
- **Active** means the customer is waiting and eligible for a future restock notification.
- **Notified** means an availability message was successfully handed to Craft’s mailer.
- **Cancelled** means the customer or a store manager ended the request before notification.
- **Expired** means the request exceeded its configured lifetime without being notified or verified.

Only active subscriptions can be selected when a variant becomes available, and only they count as customers waiting in [Product Demand](product-demand.md). A successfully notified, cancelled, or expired customer can subscribe again later.

## Duplicate Requests

Repeated submissions for the same email address, variant, site, store, and language resolve to the existing request. The public response remains neutral, so a storefront does not reveal whether that address was already subscribed. A repeat submission restarts a waiting request’s expiry, activates a request still waiting for verification if verification is no longer required, and sends a new verification link if the last one has expired.

Requests belong to the Commerce store their site used when they were made. If a site moves to another store, its existing requests aren’t notified from the new store’s stock and expire as usual, and a customer who subscribes again gets a new request in the new store.

Optional `options` data can pass a small amount of extra storefront information to an email template, such as the label shown by a custom variant selector. Changing those details does not create another subscription for the same email address and variant.

## Email Verification

When **Require Email Verification** is enabled, a new request waits for the customer to follow the signed link in its verification email. The verification window controls how long that link remains usable, while the pending expiry setting controls how long an unverified record is retained.

Opening the link again within the verification window shows that the request is already confirmed, so a link an email security scanner opened first still works for the customer.

Requests created in PHP with `Logs::saveLog()` are stored without sending a verification or confirmation email. A new active request also queues an availability check if the variant is already in stock. When verification is required, a new request waits for verification, so queue the verification email after saving it:

```php
use verbb\backinstock\BackInStock;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\records\Subscription;

$isNew = !$log->id;

if (BackInStock::$plugin->getLogs()->saveLog($log) && $isNew) {
    $subscription = Subscription::findOne($log->id);

    if ($subscription?->state === SubscriptionModel::STATE_PENDING_VERIFICATION) {
        BackInStock::$plugin->getSubscriptions()->queueVerification($subscription);
    }
}
```

Verification is useful when a store wants stronger evidence that the recipient controls the submitted email address. When it is disabled, new subscriptions become active immediately and can optionally receive a confirmation message.

## Cancellation and Expiry

Confirmation emails include a signed cancellation URL, so recipients can leave a waiting list without signing in. The link opens a short confirmation page, so an email security scanner that follows it cannot cancel the request. Custom confirmation templates receive the same `cancelUrl` value. Cancelling one variant does not affect subscriptions for other variants.

Active subscriptions can also expire after a configured period without a successful notification. Expiry stops an old request from remaining on the waiting list indefinitely and allows that customer to subscribe again. **Completed History Retention** separately controls how long notified, cancelled, and expired records remain available when answering customer questions or investigating a problem.

When a product is deleted and Craft’s garbage collection later removes it permanently, its requests, notifications and delivery history are removed with it, including customers who were still waiting. When a site is deleted, the requests made on it and their delivery history are also removed once garbage collection removes the site permanently. The notifications they were part of stay in Activity with their counts.

Stores upgraded from 4.1 with **Purge Notification Requests** turned on keep removing each customer’s email address after their notification is sent. The setting is no longer shown in the control panel. To turn it off, set `'purgeRequests' => false` in `config/craft-commerce-back-in-stock.php`.

## Checking Whether a Customer Is Waiting

When a customer asks whether they're still on a waiting list, search for their email address in **Products**. The list narrows to the variants that address has subscribed to, and opening one shows that variant's subscriptions already searched for the address, in every state, so you can see whether the request is active, was notified or has ended.

Each variant's **Subscriptions** tab lists its active requests by default. Use the **State** menu beside the search box to see another state, or **All states** to see every request that's still kept, and search by email address to trace one person.

![The Subscriptions tab for an exact variant, with state filtering and email search.](../../screenshots/product-subscriptions.png)

## Managing Subscriptions

Admins, and users with the **Cancel subscriptions and erase subscriber data** permission, can act on a subscription from its row in the **Subscriptions** tab. Both actions ask for confirmation first.

- **Cancel subscription** ends an active or pending request for that variant, as if the customer had used their cancellation link. They can still subscribe again later.
- **Erase subscriber data** handles a request to remove someone’s data. It cancels everything that email address is waiting for, then removes the address, any linked user and any `options` from all of their subscriptions, on every variant and site. It also clears any delivery error text for those subscriptions, as mail servers often include the address in their errors. This can’t be undone.

Erased subscriptions stay in the list without an email address, so notification history and counts remain accurate, until **Completed History Retention** removes them.

Erasing doesn’t reach anything outside these records. Check Craft’s log files, database backups, your mail provider and any integration listening to Back in Stock’s events, as these can also hold the address. An email already being sent at that moment can still go out, and if it fails, its error text can still be recorded.
