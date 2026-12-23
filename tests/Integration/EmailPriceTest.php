<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\events\SubscriptionMessageEvent;
use verbb\backinstock\records\Log as LogRecord;
use verbb\backinstock\services\Service;

use craft\commerce\elements\conditions\customers\CatalogPricingRuleCustomerCondition;
use craft\commerce\models\CatalogPricingRule;
use craft\commerce\Plugin as Commerce;
use craft\commerce\services\CatalogPricingRules;
use craft\elements\conditions\users\UsernameConditionRule;
use craft\elements\User;
use craft\helpers\FileHelper;
use craft\helpers\Json;
use craft\helpers\StringHelper;

use Symfony\Component\Mailer\Transport;

use yii\mail\BaseMailer;
use yii\mail\MailEvent;

uses(verbb\backinstock\tests\Integration\TestCase::class);

it('shows the general price in emails when the user running the queue has their own', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $commerce = Commerce::getInstance();
    $service = BackInStock::$plugin->getService();
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'general-price@example.test');
    $admin = User::find()->admin()->status(null)->one();

    // The general price is 25, and the admin has a catalog pricing rule of their own.
    $condition = Craft::$app->getConditions()->createCondition(CatalogPricingRuleCustomerCondition::class);
    $condition->addConditionRule(Craft::$app->getConditions()->createConditionRule(['class' => UsernameConditionRule::class, 'operator' => '=', 'value' => $admin->username]));
    $rule = new CatalogPricingRule([
        'name' => 'Staff price',
        'storeId' => $variant->getStore()->id,
        'enabled' => true,
        'apply' => 'toFlat',
        'applyAmount' => -11,
        'applyPriceType' => 'price',
        'isPromotionalPrice' => false,
    ]);
    $rule->setCustomerCondition($condition);

    $folder = 'bis-price-' . StringHelper::randomString(6);
    $templatesPath = Craft::$app->getPath()->getSiteTemplatesPath();
    $mailer = Craft::$app->getMailer();
    $mailer->setTransport(Transport::fromDsn('null://null'));
    $user = Craft::$app->getUser();
    $identity = $user->getIdentity();
    $bodies = [];
    $messagePrices = [];
    $mailHandler = function(MailEvent $event) use (&$bodies): void {
        $bodies[] = (string)$event->message->getSymfonyEmail()->getHtmlBody();
    };
    $messageHandler = function(SubscriptionMessageEvent $event) use (&$messagePrices): void {
        $messagePrices[$event->message->key ?? 'template'] = $event->variant->getPrice();
    };

    FileHelper::writeToFile("$templatesPath/$folder/email.twig", 'Price {{ variant.price|number_format(2) }}, sale {{ variant.salePrice|number_format(2) }}.');
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $mailHandler);
    $service->on(Service::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE, $messageHandler);

    try {
        expect($commerce->getCatalogPricingRules()->saveCatalogPricingRule($rule))->toBeTrue(Json::encode($rule->getErrors()));
        $commerce->getCatalogPricing()->generateCatalogPrices([$variant->id]);
        $user->setIdentity($admin);

        // Outside an email, the variant still has the signed-in user's price.
        expect($service->getLiveVariant($variant->id, $variant->siteId)->getPrice())->toEqual(11)
            ->and($service->sendSubscriptionMessage($subscription, 'back_in_stock_available', "$folder/email", 'Back in stock')['status'])->toBe('sent')
            ->and($service->sendMail(LogRecord::findOne($subscription->id), 'Back in stock', "$folder/email"))->toBeTrue()
            ->and($service->sendSubscriptionMessage($subscription, 'back_in_stock_available')['status'])->toBe('sent');
    } finally {
        $service->off(Service::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE, $messageHandler);
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $mailHandler);
        $user->setIdentity($identity);
        FileHelper::removeDirectory("$templatesPath/$folder");

        // The rule is rolled back with the test, but Commerce remembers that one exists.
        $commerce->set('catalogPricingRules', CatalogPricingRules::class);
    }

    expect($bodies)->toHaveCount(3)
        ->and($bodies[0])->toContain('Price 25.00, sale 25.00.')
        ->and($bodies[1])->toContain('Price 25.00, sale 25.00.')
        ->and($messagePrices)->toEqual(['template' => 25, 'back_in_stock_available' => 25]);
});
