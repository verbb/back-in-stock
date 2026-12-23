<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\records\Subscription;

use craft\helpers\Db;

uses(verbb\backinstock\tests\Integration\TestCase::class);

beforeEach(function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
});

/**
 * Gives a request the identity 4.3.1 saved on a server with ICU 75 or older, where `ß` counted as `ss` and joiners were
 * ignored.
 */
function useOlderIdentity(Subscription $subscription, string $identity = 'ann@strasse.example'): void
{
    Db::update(Subscription::tableName(), ['recipientKey' => hash('sha256', $identity)], ['id' => $subscription->id]);
}

it('erases a person’s requests from before and after their identity changed', function(string $selected) {
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $requests = [
        'finished' => $this->createSubscription($this->createVariant(), 'ann@straße.example'),
        'waiting' => $this->createSubscription($this->createVariant(), 'ann@straße.example'),
        'new' => $this->createSubscription($this->createVariant(), 'ann@straße.example'),
    ];
    $subscriptions->markNotified($requests['finished']);
    useOlderIdentity($requests['finished']);
    useOlderIdentity($requests['waiting']);

    expect($subscriptions->eraseRecipient(Subscription::findOne($requests[$selected]->id)))->toBe(3);

    foreach ($requests as $name => $request) {
        $request->refresh();

        expect($request->email)->toBe('')
            ->and($request->state)->toBe($name === 'finished' ? SubscriptionModel::STATE_NOTIFIED : SubscriptionModel::STATE_CANCELLED);
    }
})->with(['finished', 'waiting', 'new']);

it('erases only the selected person’s requests when another person shares their older identity', function(string $selected, array $erased) {
    // MySQL's usual collations count these two addresses as equal, so this also covers how the address is compared there.
    $requests = [
        'older' => $this->createSubscription($this->createVariant(), 'ann@straße.example'),
        'new' => $this->createSubscription($this->createVariant(), 'ann@straße.example'),
        'other' => $this->createSubscription($this->createVariant(), 'ann@strasse.example'),
    ];
    useOlderIdentity($requests['older']);

    expect(BackInStock::$plugin->getSubscriptions()->eraseRecipient(Subscription::findOne($requests[$selected]->id)))->toBe(count($erased));

    foreach ($requests as $name => $request) {
        $email = $request->email;
        $request->refresh();

        expect($request->email)->toBe(in_array($name, $erased, true) ? '' : $email)
            ->and($request->state)->toBe(in_array($name, $erased, true) ? SubscriptionModel::STATE_CANCELLED : SubscriptionModel::STATE_ACTIVE);
    }
})->with([
    'their older request' => ['older', ['older', 'new']],
    'their new request' => ['new', ['older', 'new']],
    'the other person’s request' => ['other', ['other']],
]);

it('erases an older request whose address has a stray joiner', function() {
    $older = $this->createSubscription($this->createVariant(), "ann@exam\u{200D}ple.test");
    $new = $this->createSubscription($this->createVariant(), 'ann@example.test');
    useOlderIdentity($older, 'ann@example.test');

    expect(BackInStock::$plugin->getSubscriptions()->eraseRecipient($new))->toBe(2);
});

it('leaves another person’s requests when only a joiner separates the domains', function() {
    // MySQL's usual collations ignore the joiner, but these are two domains in Persian.
    $selected = $this->createSubscription($this->createVariant(), "ann@نامه\u{200C}ای.example");
    $other = $this->createSubscription($this->createVariant(), 'ann@نامهای.example');

    expect(BackInStock::$plugin->getSubscriptions()->eraseRecipient($selected))->toBe(1);

    $other->refresh();

    expect($other->state)->toBe(SubscriptionModel::STATE_ACTIVE);
});

it('erases only the selected request when it has no address', function() {
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $first = $this->createSubscription($this->createVariant(), 'first@example.test');
    $second = $this->createSubscription($this->createVariant(), 'second@example.test');
    $waiting = $this->createSubscription($this->createVariant(), 'waiting@example.test');
    $subscriptions->eraseRecipient($first);
    $subscriptions->eraseRecipient($second);

    // An address removed by other code leaves its key behind, which must not lead to every request without an address.
    Db::update(Subscription::tableName(), ['email' => ''], ['id' => $waiting->id]);

    expect($subscriptions->eraseRecipient(Subscription::findOne($first->id)))->toBe(1)
        ->and($subscriptions->eraseRecipient(Subscription::findOne($waiting->id)))->toBe(1);
});

it('erases by identity alone when one of a person’s requests has no address', function(string $selected) {
    $requests = [
        'without' => $this->createSubscription($this->createVariant(), 'ann@example.test'),
        'with' => $this->createSubscription($this->createVariant(), 'ann@example.test'),
    ];
    Db::update(Subscription::tableName(), ['email' => ''], ['id' => $requests['without']->id]);

    expect(BackInStock::$plugin->getSubscriptions()->eraseRecipient(Subscription::findOne($requests[$selected]->id)))->toBe(2);
})->with(['without', 'with']);
