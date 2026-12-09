<?php

use verbb\backinstock\BackInStock;

use Symfony\Component\Mailer\Transport;

use yii\i18n\MissingTranslationEvent;
use yii\i18n\MessageSource;
use yii\mail\BaseMailer;
use yii\mail\MailEvent;

uses(verbb\backinstock\tests\Integration\TestCase::class);

it('translates template email subjects into the subscriber’s language', function(string $setting, string $messageKey, string $translation) {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'subject-de@example.test');
    $subscription->locale = 'de-DE';
    $subscription->save(false);

    // Stands in for a site translation file, which is how 4.1 documented translating subjects.
    $source = Craft::$app->getI18n()->getMessageSource('craft-commerce-back-in-stock');
    $translator = function(MissingTranslationEvent $event) use ($settings, $setting, $translation): void {
        if ($event->language === 'de-DE' && $event->message === $settings->$setting) {
            $event->translatedMessage = $translation;
        }
    };
    $source->on(MessageSource::EVENT_MISSING_TRANSLATION, $translator);

    $mailer = Craft::$app->getMailer();
    $mailer->setTransport(Transport::fromDsn('null://null'));
    $sent = [];
    $capture = function(MailEvent $event) use (&$sent): void {
        $sent[] = $event->message;
    };
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $capture);

    try {
        $template = $messageKey === 'back_in_stock_confirmation' ? 'craft-commerce-back-in-stock/emails/confirmation' : 'craft-commerce-back-in-stock/emails/notification';
        $result = BackInStock::$plugin->getService()->sendSubscriptionMessage($subscription, $messageKey, $template, $settings->$setting);
    } finally {
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $capture);
        $source->off(MessageSource::EVENT_MISSING_TRANSLATION, $translator);
    }

    $expected = str_replace('{{ variant.title }}', $variant->title, $translation);

    expect($result['status'])->toBe('sent')
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]->getSubject())->toBe($expected)
        ->and((string)$sent[0]->getSymfonyEmail()->getHtmlBody())->toContain('<span class="preheader">' . $expected . '</span>');
})->with([
    'availability' => ['emailSubject', 'back_in_stock_available', 'Jetzt bestellen, {{ variant.title }} ist wieder auf Lager'],
    'confirmation' => ['confirmationEmailSubject', 'back_in_stock_confirmation', 'Bestätigung für {{ variant.title }}'],
]);

it('keeps untranslated template email subjects as saved', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'subject-en@example.test');
    $mailer = Craft::$app->getMailer();
    $mailer->setTransport(Transport::fromDsn('null://null'));
    $sent = [];
    $capture = function(MailEvent $event) use (&$sent): void {
        $sent[] = $event->message;
    };
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $capture);

    try {
        BackInStock::$plugin->getService()->sendSubscriptionMessage($subscription, 'back_in_stock_available', 'craft-commerce-back-in-stock/emails/notification', 'Order today, {{ variant.title }} is now in stock');
    } finally {
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $capture);
    }

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->getSubject())->toBe("Order today, {$variant->title} is now in stock");
});
