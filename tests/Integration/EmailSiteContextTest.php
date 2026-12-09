<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\records\Log as LogRecord;
use verbb\backinstock\records\Subscription;

use craft\models\Site;
use craft\web\View;

use Symfony\Component\Mailer\Transport;

use yii\mail\BaseMailer;
use yii\mail\MailEvent;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * Stands in for another site handled earlier or later in the same queue process. Twig caches its globals per
 * environment, so a render for one site must not see, or leave behind, another site's `currentSite` and `siteUrl`.
 */
function withOtherCurrentSite(callable $callback): void
{
    $sites = Craft::$app->getSites();
    $view = Craft::$app->getView();
    $originalSite = $sites->getCurrentSite();
    $originalTemplateMode = $view->getTemplateMode();
    $otherSite = new Site($sites->getPrimarySite()->getAttributes());
    $otherSite->id = 99999;
    $otherSite->uid = 'other-site-uid';
    $otherSite->primary = false;
    $otherSite->name = 'Other Shop';
    $otherSite->setBaseUrl('https://other.example.test/');

    // Start each environment clean so the result doesn't depend on earlier tests.
    $view->setTemplateMode(View::TEMPLATE_MODE_CP);
    $originalCpTwig = $view->getTwig();
    $view->setTwig($view->createTwig());
    $view->setTemplateMode(View::TEMPLATE_MODE_SITE);
    $originalSiteTwig = $view->getTwig();
    $view->setTwig($view->createTwig());

    $sites->setCurrentSite($otherSite);

    try {
        $callback();
    } finally {
        $sites->setCurrentSite($originalSite);
        $view->setTemplateMode(View::TEMPLATE_MODE_SITE);
        $view->setTwig($originalSiteTwig);
        $view->setTemplateMode(View::TEMPLATE_MODE_CP);
        $view->setTwig($originalCpTwig);
        $view->setTemplateMode($originalTemplateMode);
    }
}

function renderedTemplateBodies(Subscription $subscription): array
{
    $mailer = Craft::$app->getMailer();
    $mailer->setTransport(Transport::fromDsn('null://null'));
    $bodies = [];
    $handler = function(MailEvent $event) use (&$bodies): void {
        $bodies[] = (string)$event->message->getSymfonyEmail()->getHtmlBody();
    };
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $handler);

    try {
        $service = BackInStock::$plugin->getService();

        expect($service->sendSubscriptionMessage($subscription, 'back_in_stock_available', 'craft-commerce-back-in-stock/emails/notification', 'Back in stock')['status'])->toBe('sent')
            ->and($service->sendMail(LogRecord::findOne($subscription->id), 'Back in stock', 'craft-commerce-back-in-stock/emails/notification'))->toBeTrue();
    } finally {
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $handler);
    }

    return $bodies;
}

it('renders template emails with the subscriber’s site even after another site filled Twig’s globals', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->sendConfirmation = false;
    $settings->requireVerification = false;
    $subscription = $this->createSubscription($this->createVariant(), 'site-context@example.test');
    $site = Craft::$app->getSites()->getPrimarySite();
    $bodies = [];

    withOtherCurrentSite(function() use ($subscription, &$bodies): void {
        // An email for the other site rendered first in this process.
        expect(Craft::$app->getView()->renderString('{{ currentSite.name }}', [], View::TEMPLATE_MODE_CP))->toBe('Other Shop');

        $bodies = renderedTemplateBodies($subscription);
    });

    expect($bodies)->toHaveCount(2);

    foreach ($bodies as $body) {
        expect($body)->toContain('<title>' . $site->getName() . '</title>')
            ->toContain('href="' . $site->getBaseUrl() . '"')
            ->not->toContain('Other Shop');
    }
});

it('leaves no site globals behind for the next email rendered in the same process', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->sendConfirmation = false;
    $settings->requireVerification = false;
    $subscription = $this->createSubscription($this->createVariant(), 'site-leak@example.test');
    $after = null;

    withOtherCurrentSite(function() use ($subscription, &$after): void {
        renderedTemplateBodies($subscription);

        // The next email in this process belongs to the other site.
        $after = Craft::$app->getView()->renderString('{{ currentSite.name }} {{ siteUrl }}', [], View::TEMPLATE_MODE_CP);
    });

    expect($after)->toBe('Other Shop https://other.example.test/');
});
