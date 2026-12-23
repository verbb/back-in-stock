<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\records\Log as LogRecord;

use Symfony\Component\Mailer\Transport;

use yii\i18n\MessageSource;
use yii\i18n\MissingTranslationEvent;
use yii\mail\BaseMailer;
use yii\mail\MailEvent;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * Sends the subject with the bundled template from both send methods, and returns each email's subject and body.
 */
function sendWithSubject(object $subscription, string $subject): array
{
    $mailer = Craft::$app->getMailer();
    $mailer->setTransport(Transport::fromDsn('null://null'));
    $service = BackInStock::$plugin->getService();
    $template = 'craft-commerce-back-in-stock/emails/notification';
    $sent = [];
    $capture = function(MailEvent $event) use (&$sent): void {
        $sent[] = [$event->message->getSubject(), (string)$event->message->getSymfonyEmail()->getHtmlBody()];
    };
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $capture);

    try {
        expect($service->sendSubscriptionMessage($subscription, 'back_in_stock_available', $template, $subject)['status'])->toBe('sent')
            ->and($service->sendMail(LogRecord::findOne($subscription->id), $subject, $template))->toBeTrue();
    } finally {
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $capture);
    }

    return $sent;
}

beforeEach(function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
});

it('renders the variant in a template email subject', function(string $subject, string $expected) {
    $sent = sendWithSubject($this->createSubscription($this->createVariant(), 'subject-variant@example.test'), $subject);

    expect($sent)->toHaveCount(2);

    foreach ($sent as [$sentSubject, $body]) {
        expect($sentSubject)->toBe($expected)
            ->and($body)->toContain('<span class="preheader">' . $expected . '</span>');
    }
})->with([
    'Twig without spaces' => ['{{variant}} is back in stock', 'Test variant is back in stock'],
    'Twig with spaces' => ['{{ variant }} is back in stock', 'Test variant is back in stock'],
    'placeholder' => ['{variant} is back in stock', 'Test variant is back in stock'],
    'both' => ['{variant} and {{variant}}', 'Test variant and Test variant'],
    'property without spaces' => ['{{variant.title}} is back in stock', 'Test variant is back in stock'],
]);

it('renders Twig without spaces in a translated subject', function() {
    $subscription = $this->createSubscription($this->createVariant(), 'subject-variant-de@example.test');
    $subscription->locale = 'de-DE';
    $subscription->save(false);

    // Stands in for a site translation file, whose key is the subject exactly as it was saved.
    $source = Craft::$app->getI18n()->getMessageSource('craft-commerce-back-in-stock');
    $translator = function(MissingTranslationEvent $event): void {
        if ($event->language === 'de-DE' && $event->message === '{{variant}} is back in stock') {
            $event->translatedMessage = '{{variant}} ist wieder da, {variant}';
        }
    };
    $source->on(MessageSource::EVENT_MISSING_TRANSLATION, $translator);

    try {
        $sent = sendWithSubject($subscription, '{{variant}} is back in stock');
    } finally {
        $source->off(MessageSource::EVENT_MISSING_TRANSLATION, $translator);
    }

    expect(array_column($sent, 0))->toBe(array_fill(0, 2, 'Test variant ist wieder da, Test variant'));
});
