<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\records\Log as LogRecord;
use verbb\backinstock\records\Subscription;
use verbb\backinstock\services\Service;

use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use craft\web\Request;

use Symfony\Component\Mailer\Transport;

use Twig\Error\Error as TwigError;

use yii\mail\BaseMailer;
use yii\mail\MailEvent;

uses(verbb\backinstock\tests\Integration\TestCase::class);

const FORMATTED_VALUES = "{{ 1234.5|currency('EUR') }} / {{ 12345.678|number(2) }} / {{ '2026-12-05 12:00:00'|date('long') }}";
const GERMAN_VALUES = "1.234,50\u{A0}€ / 12.345,68 / 5. Dezember 2026";

/**
 * Sends the subscription a site template email from both send methods, from a service that hasn't sent anything yet, and
 * returns the bodies.
 */
function sendTemplateEmails(Subscription $subscription, string $template, int $times = 1): array
{
    $folder = 'bis-locale-' . StringHelper::randomString(6);
    $templatesPath = Craft::$app->getPath()->getSiteTemplatesPath();
    $mailer = Craft::$app->getMailer();
    $mailer->setTransport(Transport::fromDsn('null://null'));
    $service = new Service();
    $bodies = [];
    $handler = function(MailEvent $event) use (&$bodies): void {
        $bodies[] = trim((string)$event->message->getSymfonyEmail()->getHtmlBody());
    };

    FileHelper::writeToFile("$templatesPath/$folder/email.twig", $template);
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $handler);

    try {
        foreach (range(1, $times) as $ignored) {
            expect($service->sendSubscriptionMessage($subscription, 'back_in_stock_available', "$folder/email", 'Back in stock')['status'])->toBe('sent')
                ->and($service->sendMail(LogRecord::findOne($subscription->id), 'Back in stock', "$folder/email"))->toBeTrue();
        }
    } finally {
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $handler);
        FileHelper::removeDirectory("$templatesPath/$folder");
    }

    return $bodies;
}

/**
 * Runs the callback with its own locale components, and puts the suite's back afterwards.
 */
function withLocaleComponents(array $definitions, callable $callback): void
{
    $ids = ['locale', 'formattingLocale', 'formatter'];
    $app = Craft::$app;
    $originals = [];

    foreach ($ids as $id) {
        $originals[$id] = $app->has($id, true) ? $app->get($id) : $app->getComponents()[$id];
    }

    $app->setComponents($definitions + [
        'locale' => fn() => Craft::$app->getI18n()->getLocaleById(Craft::$app->language),
        'formattingLocale' => fn() => Craft::$app->getLocale(),
        'formatter' => fn() => Craft::$app->getFormattingLocale()->getFormatter(),
    ]);

    try {
        $callback();
    } finally {
        $app->setComponents($originals);
    }
}

function inGerman(Subscription $subscription): Subscription
{
    $subscription->locale = 'de';
    $subscription->save(false);

    return $subscription;
}

beforeEach(function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
});

it('formats values in the subscriber’s language after the process has formatted another language’s', function() {
    $subscription = inGerman($this->createSubscription($this->createVariant(), 'locale-de@example.test'));

    withLocaleComponents([], function() use ($subscription): void {
        $app = Craft::$app;
        $language = $app->language;

        // An earlier English email in the same queue request created all three components.
        $created = [$app->getLocale(), $app->getFormattingLocale(), $app->getFormatter()];
        expect($app->getFormatter()->asDecimal(12345.678, 2))->toBe('12,345.68')
            ->and(sendTemplateEmails($subscription, FORMATTED_VALUES, 2))->toBe(array_fill(0, 4, GERMAN_VALUES))
            ->and($app->language)->toBe($language)
            ->and([$app->getLocale(), $app->getFormattingLocale(), $app->getFormatter()])->toBe($created);
    });
});

it('ignores the signed-in user’s formatting locale when the control panel runs the queue', function() {
    $subscription = inGerman($this->createSubscription($this->createVariant(), 'locale-cp@example.test'));

    // Stands in for `App::createFormattingLocale()`, which reads the user's preference from their session.
    withLocaleComponents(['formattingLocale' => fn() => Craft::$app->getI18n()->getLocaleById('en-US')], function() use ($subscription): void {
        $app = Craft::$app;
        $consoleRequest = $app->getRequest();
        $app->set('request', Craft::createObject(['class' => Request::class, 'isCpRequest' => true]));

        try {
            $bodies = sendTemplateEmails($subscription, FORMATTED_VALUES);
        } finally {
            $app->set('request', $consoleRequest);
        }

        expect($bodies)->toBe([GERMAN_VALUES, GERMAN_VALUES])
            ->and($app->getFormattingLocale()->id)->toBe('en-US');
    });
});

it('keeps a project’s own formatter and formatting locale in a console worker', function() {
    $subscription = inGerman($this->createSubscription($this->createVariant(), 'locale-config@example.test'));
    $definitions = [
        'formattingLocale' => fn() => Craft::$app->getI18n()->getLocaleById('en-GB'),
        'formatter' => function() {
            $formatter = Craft::$app->getFormattingLocale()->getFormatter();
            $formatter->thousandSeparator = '_';

            return $formatter;
        },
    ];

    withLocaleComponents($definitions, function() use ($subscription): void {
        // Already created, so putting it back must not lose the project's definition for the next email.
        Craft::$app->getFormatter();

        expect(sendTemplateEmails($subscription, "{{ 12345.678|number(2) }} / {{ '2026-12-05 12:00:00'|date('long') }}", 2))
            ->toBe(array_fill(0, 4, '12_345.68 / 5 December 2026'));
    });
});

it('puts the locale components back when an email template fails to render', function() {
    $subscription = inGerman($this->createSubscription($this->createVariant(), 'locale-throws@example.test'));
    $folder = 'bis-locale-' . StringHelper::randomString(6);
    $templatesPath = Craft::$app->getPath()->getSiteTemplatesPath();
    // Fails while rendering, after the values are formatted. A compile error would stop before anything needed a formatter.
    FileHelper::writeToFile("$templatesPath/$folder/email.twig", FORMATTED_VALUES . '{{ missingVariable }}');

    try {
        withLocaleComponents([], function() use ($subscription, $folder): void {
            $app = Craft::$app;
            $service = new Service();
            $language = $app->language;
            $locale = $app->getLocale();
            $formatterDefinition = $app->getComponents()['formatter'];

            expect($service->sendSubscriptionMessage($subscription, 'back_in_stock_available', "$folder/email", 'Back in stock')['code'])->toBe('render-failed')
                ->and(fn() => $service->sendMail(LogRecord::findOne($subscription->id), 'Back in stock', "$folder/email"))->toThrow(TwigError::class)
                ->and($app->language)->toBe($language)
                ->and($app->getLocale())->toBe($locale)
                // Nothing had needed the formatter yet, so it's still waiting to be created.
                ->and($app->has('formatter', true))->toBeFalse()
                ->and($app->getComponents()['formatter'])->toBe($formatterDefinition);
        });
    } finally {
        FileHelper::removeDirectory("$templatesPath/$folder");
    }
});
