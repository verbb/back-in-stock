<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\queue\jobs\SendEmailNotification;
use verbb\backinstock\records\Log as LogRecord;

use craft\mail\Mailer;

uses(verbb\backinstock\tests\Integration\TestCase::class);

it('logs the recipient when the legacy mail path is rejected by the mailer', function() {
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'rejected@example.test');

    $logs = sendLegacyMailWith(new class extends Mailer {
        public function send($message): bool
        {
            return false;
        }
    }, LogRecord::findOne($subscription->id));

    expect($logs)->toContain('Back In Stock email “rejected@example.test” could not be sent');
});

it('logs the error when the legacy mail path throws', function() {
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'thrown@example.test');

    $logs = sendLegacyMailWith(new class extends Mailer {
        public function send($message): bool
        {
            throw new RuntimeException('Transport unavailable');
        }
    }, LogRecord::findOne($subscription->id));

    expect(implode("\n", $logs))->toMatch('/Back In Stock email could not be sent\. Error: Transport unavailable \S+:\d+/');
});

it('sends the bundled notification when 4.1 code passes an empty email template setting', function() {
    // 4.1's getters fell back to the bundled templates, so modules passed their result straight through.
    $settings = BackInStock::$plugin->getSettings();
    $settings->emailTemplate = null;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'default-template@example.test');
    $mailer = new class extends Mailer {
        public array $sent = [];

        public function send($message): bool
        {
            $this->sent[] = $message;

            return true;
        }
    };
    $originalMailer = Craft::$app->getMailer();
    Craft::$app->set('mailer', $mailer);

    try {
        $wasSent = BackInStock::$plugin->getService()->sendMail(LogRecord::findOne($subscription->id), $settings->emailSubject, $settings->getEmailTemplate());

        $job = new SendEmailNotification([
            'logId' => $subscription->id,
            'confirmation' => false,
            'subject' => $settings->emailSubject,
            'template' => $settings->getEmailTemplate(),
        ]);
        $job->execute(Craft::$app->getQueue());
    } finally {
        Craft::$app->set('mailer', $originalMailer);
    }

    expect($wasSent)->toBeTrue()
        ->and($mailer->sent)->toHaveCount(2)
        ->and((string)$mailer->sent[0]->getSymfonyEmail()->getHtmlBody())->toContain('<strong>' . $variant->title . '</strong> is now back in stock')
        ->and((bool)LogRecord::findOne($subscription->id)->isNotified)->toBeTrue();
});

function sendLegacyMailWith(Mailer $mailer, LogRecord $log): array
{
    $originalMailer = Craft::$app->getMailer();
    $logger = Craft::getLogger();
    $offset = count($logger->messages);
    Craft::$app->set('mailer', $mailer);

    try {
        expect(BackInStock::$plugin->getService()->sendMail($log, 'Back in stock', 'craft-commerce-back-in-stock/emails/notification'))->toBeFalse();
    } finally {
        Craft::$app->set('mailer', $originalMailer);
    }

    return array_map('strval', array_column(array_slice($logger->messages, $offset), 0));
}
