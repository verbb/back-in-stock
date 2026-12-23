<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\records\Log as LogRecord;
use verbb\backinstock\records\Subscription;

use craft\commerce\elements\Variant;
use craft\helpers\FileHelper;
use craft\models\Site;
use craft\web\View;

use Symfony\Component\Mailer\Transport;

use Twig\Error\LoaderError;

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

function renderedTemplateBodies(Subscription $subscription, string $template = 'craft-commerce-back-in-stock/emails/notification'): array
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

        expect($service->sendSubscriptionMessage($subscription, 'back_in_stock_available', $template, 'Back at {{ siteName }}')['status'])->toBe('sent')
            ->and($service->sendMail(LogRecord::findOne($subscription->id), 'Back at {{ siteName }}', $template))->toBeTrue();
    } finally {
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $handler);
    }

    return $bodies;
}

/**
 * Adds a site template for the duration of the callback, which gets its path.
 */
function withSiteTemplate(string $contents, callable $callback): void
{
    $folder = 'bis-site-context-' . bin2hex(random_bytes(4));
    $path = Craft::$app->getPath()->getSiteTemplatesPath() . "/$folder";
    FileHelper::writeToFile("$path/email.twig", $contents);

    try {
        $callback("$folder/email");
    } finally {
        FileHelper::removeDirectory($path);
    }
}

/**
 * Everything an email changes in Craft while it renders. The other site's name shows whether the shared Twig
 * environments kept the globals they had.
 */
function sharedRenderState(): array
{
    $view = Craft::$app->getView();
    $templateMode = $view->getTemplateMode();
    $state = [$templateMode, Craft::$app->getSites()->getCurrentSite()->id, Craft::$app->language];

    foreach ([View::TEMPLATE_MODE_CP, View::TEMPLATE_MODE_SITE] as $mode) {
        $view->setTemplateMode($mode);
        $state[] = spl_object_id($view->getTwig());
        $state[] = $view->renderString('{{ siteName }}', [], $mode);
    }

    $view->setTemplateMode($templateMode);

    return $state;
}

dataset('email templates', [
    'bundled' => null,
    'custom' => '<title>{{ currentSite.name }}</title><a href="{{ siteUrl }}">{{ siteName }}</a> {{ subject }}',
]);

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

it('renders template emails for the current site after another site filled the shared Twig globals', function(?string $contents) {
    $settings = BackInStock::$plugin->getSettings();
    $settings->sendConfirmation = false;
    $settings->requireVerification = false;
    $subscription = $this->createSubscription($this->createVariant(), 'current-site@example.test');
    $site = Craft::$app->getSites()->getPrimarySite();

    $send = function(string $template) use ($subscription, $site): void {
        withOtherCurrentSite(function() use ($template, $subscription, $site): void {
            // Fills both environments while the other site is current, as an earlier email can.
            expect(sharedRenderState())->toContain('Other Shop');

            Craft::$app->getSites()->setCurrentSite($site);
            $state = sharedRenderState();
            $bodies = renderedTemplateBodies($subscription, $template);

            expect($bodies)->toHaveCount(2)
                ->and(sharedRenderState())->toBe($state);

            foreach ($bodies as $body) {
                expect($body)->toContain('<title>' . $site->getName() . '</title>')
                    ->toContain('href="' . $site->getBaseUrl() . '"')
                    ->not->toContain('Other Shop');
            }
        });
    };

    $contents ? withSiteTemplate($contents, $send) : $send('craft-commerce-back-in-stock/emails/notification');
})->with('email templates');

it('renders template emails with the subscriber’s site after a System Message for another site', function(?string $contents, string $templateMode) {
    $settings = BackInStock::$plugin->getSettings();
    $settings->sendConfirmation = false;
    $settings->requireVerification = false;
    $sites = Craft::$app->getSites();
    $site = $sites->getPrimarySite();
    $otherSite = new Site([
        'groupId' => $site->groupId,
        'name' => 'Other Shop',
        'handle' => 'otherShop' . bin2hex(random_bytes(4)),
        'language' => $site->language,
        'hasUrls' => true,
        'baseUrl' => 'https://other.example.test/',
        'primary' => false,
        'enabled' => true,
    ]);
    expect($sites->saveSite($otherSite))->toBeTrue();

    try {
        // Craft only checks once per process whether there's more than one site.
        Craft::$app->getIsMultiSite(true, true);

        $variant = $this->createVariant(0, null, [$otherSite->id]);
        $otherVariant = Variant::find()->id($variant->id)->siteId($otherSite->id)->status(null)->one();
        $subscription = $this->createSubscription($variant, 'after-system-message@example.test');
        $otherSubscription = $this->createSubscription($otherVariant, 'system-message@example.test');

        $send = function(string $template) use ($templateMode, $sites, $site, $subscription, $otherSubscription): void {
            withOtherCurrentSite(function() use ($template, $templateMode, $sites, $site, $subscription, $otherSubscription): void {
                // A queue run starts in the control panel or the front end's template mode, with the primary site current.
                $sites->setCurrentSite($site);
                Craft::$app->getView()->setTemplateMode($templateMode);
                Craft::$app->getMailer()->setTransport(Transport::fromDsn('null://null'));

                expect(BackInStock::$plugin->getService()->sendSubscriptionMessage($otherSubscription, 'back_in_stock_confirmation')['status'])->toBe('sent');

                foreach (renderedTemplateBodies($subscription, $template) as $body) {
                    expect($body)->toContain('<title>' . $site->getName() . '</title>')
                        ->toContain('href="' . $site->getBaseUrl() . '"')
                        ->not->toContain('Other Shop');
                }
            });
        };

        $contents ? withSiteTemplate($contents, $send) : $send('craft-commerce-back-in-stock/emails/notification');
    } finally {
        // Keeps the in-memory site list in step with the database once the test transaction rolls back.
        $sites->deleteSite($otherSite);
        Craft::$app->getIsMultiSite(true, true);
    }
})->with('email templates')->with([
    'control panel' => View::TEMPLATE_MODE_CP,
    'front end' => View::TEMPLATE_MODE_SITE,
]);

it('keeps what a module added to the shared Twig environment when it already belongs to the subscriber’s site', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->sendConfirmation = false;
    $settings->requireVerification = false;
    $subscription = $this->createSubscription($this->createVariant(), 'module-global@example.test');
    $site = Craft::$app->getSites()->getPrimarySite();

    withSiteTemplate('{{ siteName }}, phone {{ shopPhone }}', function(string $template) use ($subscription, $site): void {
        withOtherCurrentSite(function() use ($template, $subscription, $site): void {
            Craft::$app->getSites()->setCurrentSite($site);
            $view = Craft::$app->getView();
            $view->setTemplateMode(View::TEMPLATE_MODE_SITE);
            $view->getTwig()->addGlobal('shopPhone', '555 0100');

            // Twice, because the first send is what fills the environment's globals.
            foreach ([...renderedTemplateBodies($subscription, $template), ...renderedTemplateBodies($subscription, $template)] as $body) {
                expect($body)->toContain($site->getName() . ', phone 555 0100');
            }
        });
    });
});

it('leaves Craft’s rendering state as it was when an email template throws', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->sendConfirmation = false;
    $settings->requireVerification = false;
    $subscription = $this->createSubscription($this->createVariant(), 'throws@example.test');
    $site = Craft::$app->getSites()->getPrimarySite();

    withSiteTemplate("{{ siteName }}{% include 'bis-missing-template' %}", function(string $template) use ($subscription, $site): void {
        withOtherCurrentSite(function() use ($template, $subscription, $site): void {
            sharedRenderState();
            Craft::$app->getSites()->setCurrentSite($site);
            $state = sharedRenderState();
            $service = BackInStock::$plugin->getService();

            expect($service->sendSubscriptionMessage($subscription, 'back_in_stock_available', $template, 'Back in stock')['code'])->toBe('render-failed')
                ->and(fn() => $service->sendMail(LogRecord::findOne($subscription->id), 'Back in stock', $template))->toThrow(LoaderError::class)
                ->and(sharedRenderState())->toBe($state);
        });
    });
});
