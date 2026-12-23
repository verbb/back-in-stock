<?php
namespace verbb\backinstock\tests\Unit;

use verbb\backinstock\models\Log;
use verbb\backinstock\models\Subscription;

use PHPUnit\Framework\TestCase;

// What IDNA_DEFAULT means on servers with ICU 75 or older. PHP looks for the constant in the models' namespace first, so
// an identity that relies on the server's default fails these tests on every server.
define('verbb\backinstock\models\IDNA_DEFAULT', 0);

class SubscriptionTest extends TestCase
{
    // Public Methods
    // =========================================================================

    public function testRecipientIdentityIsCaseInsensitive(): void
    {
        self::assertSame(
            Subscription::createRecipientKey('CUSTOMER@EXAMPLE.COM'),
            Subscription::createRecipientKey('customer@example.com'),
        );
    }

    public function testRecipientIdentityKeepsSeparateDomainsApart(): void
    {
        self::assertNotSame(
            Subscription::createRecipientKey('customer@straße.example'),
            Subscription::createRecipientKey('customer@strasse.example'),
        );
        self::assertNotSame(
            Subscription::createRecipientKey('customer@βόλος.example'),
            Subscription::createRecipientKey('customer@βόλοσ.example'),
        );
        self::assertSame('customer@xn--strae-oqa.example', Log::normalizeRecipient('customer@straße.example'));
    }

    public function testRecipientIdentityJoinsSpellingsOfOneDomain(): void
    {
        foreach (['customer@xn--bcher-kva.example', 'customer@BÜCHER.example', 'customer@bücher。example', "customer@bu\u{308}cher.example"] as $email) {
            self::assertSame(Subscription::createRecipientKey('customer@bücher.example'), Subscription::createRecipientKey($email));
        }
    }

    public function testActiveIdentityNormalizesEmailAndKeepsDeliveryContext(): void
    {
        self::assertSame(
            Subscription::createActiveKey('customer@example.com', 42, 1, 3, 'en-US'),
            Subscription::createActiveKey('CUSTOMER@example.com', 42, 1, 3, 'en-US'),
        );
        self::assertNotSame(
            Subscription::createActiveKey('customer@example.com', 42, 1, 3, 'en-US'),
            Subscription::createActiveKey('customer@example.com', 42, 2, 3, 'en-US'),
        );
        self::assertNotSame(
            Subscription::createActiveKey('customer@example.com', 42, 1, 3, 'en-US'),
            Subscription::createActiveKey('customer@example.com', 42, 1, 4, 'en-US'),
        );
        self::assertNotSame(
            Subscription::createActiveKey('customer@example.com', 42, 1, 3, 'en-US'),
            Subscription::createActiveKey('customer@example.com', 42, 1, 3, 'fr-FR'),
        );
    }

    public function testLegacyPendingIdentityRemainsLocaleAware(): void
    {
        self::assertNotSame(
            Log::createPendingKey('customer@example.com', 42, 1, 'en-US'),
            Log::createPendingKey('customer@example.com', 42, 1, 'fr-FR'),
        );
    }
}
