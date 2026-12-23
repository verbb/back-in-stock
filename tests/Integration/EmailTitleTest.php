<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\records\Subscription;

use Symfony\Component\Mailer\Transport;
use yii\mail\BaseMailer;
use yii\mail\MailEvent;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * Sends one of the plugin's System Messages, and returns its subject, text part and the first block of its HTML.
 */
function sendTitleMessage(Subscription $subscription, string $key): array
{
    $mailer = Craft::$app->getMailer();
    $mailer->setTransport(Transport::fromDsn('null://null'));
    $sent = null;
    $handler = function(MailEvent $event) use (&$sent): void {
        $sent = $event->message;
    };
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $handler);

    try {
        $result = BackInStock::$plugin->getService()->sendSubscriptionMessage($subscription, $key, variables: ['verifyUrl' => 'https://example.test/verify']);
    } finally {
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $handler);
    }

    expect($result['status'])->toBe('sent');
    $email = $sent->getSymfonyEmail();
    preg_match('/<(p|h\d|ul|ol)\b.*?<\/\1>/s', $email->getHtmlBody(), $block);

    return [$email->getSubject(), $email->getTextBody(), $block[0]];
}

it('shows the variant title as it was entered in the default System Messages', function(string $title) {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $variant->title = $title;
    expect(Craft::$app->getElements()->saveElement($variant))->toBeTrue();
    $subscription = $this->createSubscription($variant, 'title@example.test');

    $expected = [
        'back_in_stock_confirmation' => ["You’re on the list for $title", "Thanks for your interest in $title. We’ll let you know when it is available again."],
        'back_in_stock_verification' => ["Confirm your notification for $title", "Confirm that you want to hear when $title is available again."],
        'back_in_stock_available' => ["$title is back in stock", "$title is available again."],
    ];

    foreach ($expected as $key => [$expectedSubject, $expectedLine]) {
        [$subject, $text, $html] = sendTitleMessage($subscription, $key);

        expect($subject)->toBe($expectedSubject)
            ->and(strtok($text, "\n"))->toBe($expectedLine)
            // Any formatting would add tags, or change the characters.
            ->and(html_entity_decode($html, ENT_QUOTES | ENT_HTML5))->toBe("<p>$expectedLine</p>")
            ->and($html)->not->toContain('<XL>');
    }
})->with([
    'two dimensions' => 'Poster 50*70 / 60*90 cm',
    'number first' => '10. Jubiläum T-Shirt',
    'heading' => '# Hashtag Tee',
    'bullet' => '+ Size',
    'underscores' => 'Mug __Limited__ ed.',
    'strikethrough' => 'Rope ~~10~~ 12 mm',
    'HTML' => 'Tom & Jerry <XL> "A&B" &amp;',
    'plain' => 'Größe M, blau',
]);

it('keeps printing `variant.title` in a customised System Message', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $variant->title = 'Bolt M8*20';
    expect(Craft::$app->getElements()->saveElement($variant))->toBeTrue();
    $subscription = $this->createSubscription($variant, 'customised@example.test');
    $messages = Craft::$app->getSystemMessages();
    $message = $messages->getMessage('back_in_stock_available');
    $message->subject = '{{ variant.title }} and {{ variantTitle }}';
    $message->body = '{{ variant.title|upper }} **is** back, {{ variantTitle }}';
    expect($messages->saveMessage($message, Craft::$app->language))->toBeTrue();

    [$subject, $text, $html] = sendTitleMessage($subscription, 'back_in_stock_available');

    expect($subject)->toBe('Bolt M8*20 and Bolt M8*20')
        ->and($text)->toBe('BOLT M8*20 **is** back, Bolt M8*20')
        ->and(html_entity_decode($html))->toBe('<p>BOLT M8*20 <strong>is</strong> back, Bolt M8*20</p>');
});
