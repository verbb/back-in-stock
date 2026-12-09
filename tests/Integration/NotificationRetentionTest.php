<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\controllers\DashboardController;
use verbb\backinstock\models\Settings;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;
use verbb\backinstock\records\Subscription;

use craft\commerce\Plugin as Commerce;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\web\View;

use Symfony\Component\Mailer\Transport;

uses(verbb\backinstock\tests\Integration\TestCase::class);

function deliverAcceptedForRetention(int $attemptId): void
{
    $mailer = Craft::$app->getMailer();
    $mailer->setTransport(Transport::fromDsn('null://null'));
    BackInStock::$plugin->getDelivery()->deliver($attemptId);
}

/**
 * Renders a notification's page with the variables DashboardController::actionActivityDetail() passes, inside a bare
 * parent layout, because the console harness has no control panel request to render Craft's own layout.
 */
function renderRetainedNotificationPage(RestockRun $run): string
{
    $controller = new DashboardController('dashboard', BackInStock::$plugin);
    $attempts = DeliveryAttempt::find()
        ->where(['runId' => $run->id])
        ->orderBy(['subscriptionId' => SORT_ASC, 'attemptNumber' => SORT_ASC])
        ->all();
    $view = Craft::$app->getView();

    return $view->renderTemplate('craft-commerce-back-in-stock/activity-detail', [
        'parentLayout' => $view->getTwig()->createTemplate('{% block content %}{% endblock %}'),
        'bareContent' => true,
        'run' => (new ReflectionMethod($controller, '_decorateRuns'))->invoke($controller, [$run])[0],
        'attempts' => $attempts,
        'attemptTotal' => count($attempts),
        'attemptPageInfo' => null,
        'attemptDates' => array_map(fn(DeliveryAttempt $attempt) => DateTimeHelper::toDateTime($attempt->completedAt ?: $attempt->dueAt), array_column($attempts, null, 'id')),
        'hasRetries' => false,
        'isStockMatched' => false,
        'observedStock' => $run->observedStock,
        'selectionLimit' => null,
        'subscriptions' => Subscription::find()->where(['id' => array_column($attempts, 'subscriptionId')])->indexBy('id')->all(),
        'canManageNotifications' => false,
        'retryableCount' => 0,
        'needsReview' => false,
        'removedCount' => (new ReflectionMethod($controller, '_removedRecipientCount'))->invoke($controller, $run),
    ], View::TEMPLATE_MODE_CP);
}

it('explains delivery details removed by completed history retention instead of calling them not created yet', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_ALL;
    $settings->batchDelay = 0;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $settings->historyRetention = 7;
    $variant = $this->createVariant();
    $subscriptions = [
        $this->createSubscription($variant, 'retention-1@example.test'),
        $this->createSubscription($variant, 'retention-2@example.test'),
        $this->createSubscription($variant, 'retention-3@example.test'),
    ];
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 3);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);

    foreach (DeliveryAttempt::find()->where(['runId' => $run->id])->all() as $attempt) {
        deliverAcceptedForRetention((int)$attempt->id);
    }

    $run->refresh();
    $page = renderRetainedNotificationPage($run);

    expect($run->selectedCount)->toBe(3)
        ->and($run->sentCount)->toBe(3)
        ->and($page)->toContain('3 delivery attempts for 3 selected subscribers.')
        ->and($page)->not->toContain('were removed');

    // Retention keeps history while its restock is open, so the variant sells out first.
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 0);
    BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);

    // Retention removes two of the notified subscriptions, and their attempts with them, then the third.
    $old = Db::prepareDateForDb((new DateTime())->modify('-8 days'));
    Subscription::updateAll(['dateUpdated' => $old], ['id' => [$subscriptions[0]->id, $subscriptions[1]->id]]);
    $partlyPurged = BackInStock::$plugin->getSubscriptions()->purgeHistory();
    $run->refresh();
    $partlyPurgedPage = renderRetainedNotificationPage($run);

    Subscription::updateAll(['dateUpdated' => $old], ['id' => $subscriptions[2]->id]);
    $fullyPurged = BackInStock::$plugin->getSubscriptions()->purgeHistory();
    $run->refresh();
    $fullyPurgedPage = renderRetainedNotificationPage($run);

    // The notification keeps its counts, so its page must explain why the recipients are gone.
    expect($partlyPurged)->toBe(2)
        ->and($fullyPurged)->toBe(1)
        ->and($run->selectedCount)->toBe(3)
        ->and($run->sentCount)->toBe(3)
        ->and($fullyPurgedPage)->not->toContain('have not been created')
        ->and($fullyPurgedPage)->not->toContain('0 delivery attempts')
        ->and($fullyPurgedPage)->toContain('Delivery details for 3 selected subscribers were removed with their subscriptions.')
        ->and($fullyPurgedPage)->toContain('Completed History Retention removes delivery details along with notified, cancelled and expired subscriptions.')
        ->and($partlyPurgedPage)->toContain('retention-3@example.test')
        ->and($partlyPurgedPage)->not->toContain('retention-1@example.test')
        ->and($partlyPurgedPage)->toContain('1 delivery attempt for 3 selected subscribers. Delivery details for 2 selected subscribers were removed with their subscriptions.');
});
