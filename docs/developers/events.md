# Events

Back in Stock provides events for extending its functionality. Modules and plugins can register event listeners, typically in their `init()` methods, to change Back in Stock’s behaviour.

The events cover subscriptions and the notifications sent to subscribers.

## Subscription Events

### The `beforeCreateSubscription` Event

The event that is triggered after a new subscription has been prepared and before it is saved. Set `$event->isValid` to `false` to stop the subscription from being created. The `afterCreateSubscription` event doesn’t run for that request.

```php
use verbb\backinstock\events\SubscriptionEvent;
use verbb\backinstock\services\Subscriptions;
use yii\base\Event;

Event::on(
    Subscriptions::class,
    Subscriptions::EVENT_BEFORE_CREATE_SUBSCRIPTION,
    function(SubscriptionEvent $event) {
        $subscription = $event->subscription;
    },
);
```

### The `afterCreateSubscription` Event

The event that is triggered after a new subscription has been saved.

```php
use verbb\backinstock\events\SubscriptionEvent;
use verbb\backinstock\services\Subscriptions;
use yii\base\Event;

Event::on(
    Subscriptions::class,
    Subscriptions::EVENT_AFTER_CREATE_SUBSCRIPTION,
    function(SubscriptionEvent $event) {
        $subscription = $event->subscription;
    },
);
```

### The `afterChangeSubscriptionState` Event

The event that is triggered after an existing subscription is verified, activated by a repeat submission, cancelled, expired, or notified. The event contains the previous and new states. Its `source` is `verification`, `resubmission`, `delivery`, `reconciliation`, or the source supplied when the subscription was cancelled. A cancellation’s source is `recipient` when the customer used their cancellation link, and `operator` when someone cancelled the request or erased the subscriber’s data in the control panel. A `resubmission` source means a request that was waiting for verification became active because the customer submitted the form again after **Require Email Verification** was turned off.

```php
use verbb\backinstock\events\SubscriptionStateEvent;
use verbb\backinstock\services\Subscriptions;
use yii\base\Event;

Event::on(
    Subscriptions::class,
    Subscriptions::EVENT_AFTER_CHANGE_SUBSCRIPTION_STATE,
    function(SubscriptionStateEvent $event) {
        $subscription = $event->subscription;
        $previousState = $event->previousState;
        $newState = $event->newState;
        $source = $event->source;
    },
);
```

## Notification Events

### The `afterSelectNotificationRecipients` Event

The event that is triggered after subscribers have been selected for a restock notification. It contains the notification run, Commerce variant, and subscriptions added during that selection.

```php
use verbb\backinstock\events\RecipientSelectionEvent;
use verbb\backinstock\services\Availability;
use yii\base\Event;

Event::on(
    Availability::class,
    Availability::EVENT_AFTER_SELECT_NOTIFICATION_RECIPIENTS,
    function(RecipientSelectionEvent $event) {
        $run = $event->run;
        $variant = $event->variant;
        $subscriptions = $event->subscriptions;
    },
);
```

This event reports the completed selection. Changing its `subscriptions` array does not alter the queued deliveries.

### The `beforeSendSubscriptionMessage` Event

The event that is triggered immediately before a confirmation, verification, or availability message is handed to Craft’s mailer. Listeners can modify the Craft message or set `$event->isValid` to `false` to cancel delivery. Cancelling the event does not cancel or delete the subscription.

Messages sent from a System Message, which includes every verification message, aren’t rendered yet when this event is triggered. Craft renders the System Message’s subject and body as the mailer sends it, so a subject or body set here is replaced, while changes to the recipients, sender, reply-to address and `$event->message->variables` are kept. To change the wording, edit the message in **Utilities → System Messages**, where it can use any variables a listener adds, or use a custom email template as described in [Editing Message Content](docs:feature-tour/email-messages#editing-message-content). Messages from a custom template arrive with their subject and body already rendered, and changes to them are sent as they are.

```php
use verbb\backinstock\events\SubscriptionMessageEvent;
use verbb\backinstock\services\Service;
use yii\base\Event;

Event::on(
    Service::class,
    Service::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE,
    function(SubscriptionMessageEvent $event) {
        $message = $event->message;
        $subscription = $event->subscription;
        $variant = $event->variant;
        $messageKey = $event->messageKey;

        $message->setReplyTo('support@example.com');
    },
);
```

### The `afterCompleteDeliveryAttempt` Event

The event that is triggered after an availability delivery attempt has been processed and its notification totals have been refreshed. Read the attempt’s `status`, `errorCode`, and `errorMessage` for the recorded outcome. The `status` is `sent`, `failed`, `cancelled` or `unknown`, which the control panel shows as **Unconfirmed**.

When a delivery finds the variant sold out, the notification closes and its other unsent attempts are cancelled together. The event is triggered once, for the attempt being delivered, and the notification’s refreshed totals include every attempt cancelled with it. Attempts cancelled when an availability check finds the variant sold out don’t trigger the event.

```php
use verbb\backinstock\events\DeliveryAttemptEvent;
use verbb\backinstock\services\Delivery;
use yii\base\Event;

Event::on(
    Delivery::class,
    Delivery::EVENT_AFTER_COMPLETE_DELIVERY_ATTEMPT,
    function(DeliveryAttemptEvent $event) {
        $attempt = $event->attempt;
        $run = $event->run;
        $subscription = $event->subscription;
    },
);
```
