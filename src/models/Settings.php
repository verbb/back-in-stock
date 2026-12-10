<?php
namespace verbb\backinstock\models;

use Craft;
use craft\base\Model;
use craft\helpers\App;
use craft\helpers\FileHelper;

class Settings extends Model
{
    // Constants
    // =========================================================================

    public const NOTIFICATION_POLICY_ALL = 'all';
    public const NOTIFICATION_POLICY_STOCK_MATCHED = 'stockMatched';
    public const DEFAULT_CONFIRMATION_EMAIL_SUBJECT = 'Back in stock notification confirmation for {{ variant.title }}';
    public const DEFAULT_EMAIL_SUBJECT = 'Order today, {{ variant.title }} is now in stock';


    // Properties
    // =========================================================================

    public string $pluginName = 'Back in Stock';
    public bool $hasCpSection = true;
    public int $stockThreshold = 0;
    public ?string $stockFieldHandle = null;
    public bool $includeAvailableForPurchase = false;
    public bool $sendConfirmation = false;
    public ?string $confirmationEmailTemplate = null;
    public string $confirmationEmailSubject = self::DEFAULT_CONFIRMATION_EMAIL_SUBJECT;
    public ?string $emailTemplate = null;
    public string $emailSubject = self::DEFAULT_EMAIL_SUBJECT;
    public bool $purgeRequests = false;
    public ?string $fromEmail = null;
    public ?string $fromName = null;
    public string $notificationPolicy = self::NOTIFICATION_POLICY_STOCK_MATCHED;
    public int $subscribersPerUnit = 1;
    public int $batchSize = 100;
    public int $batchDelay = 60;
    public int $maximumAttempts = 3;
    public bool $requireVerification = false;
    public int $verificationWindow = 48;
    public int $pendingExpiry = 7;
    public int $activeExpiry = 365;
    public int $historyRetention = 90;


    // Public Methods
    // =========================================================================

    public function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['pluginName'], 'trim'];
        $rules[] = [['pluginName'], 'required'];
        $rules[] = [['pluginName'], 'string', 'max' => 52];
        $rules[] = [['stockFieldHandle'], 'trim'];
        $rules[] = [['stockFieldHandle'], 'match', 'pattern' => '/^[a-zA-Z_][a-zA-Z0-9_]*$/'];
        $rules[] = [['stockThreshold'], 'number', 'integerOnly' => true];
        $rules[] = [['notificationPolicy'], 'in', 'range' => [self::NOTIFICATION_POLICY_ALL, self::NOTIFICATION_POLICY_STOCK_MATCHED]];
        $rules[] = [['subscribersPerUnit', 'batchSize', 'batchDelay', 'maximumAttempts', 'verificationWindow', 'pendingExpiry', 'activeExpiry', 'historyRetention'], 'number', 'integerOnly' => true, 'min' => 0];
        $rules[] = [['subscribersPerUnit', 'batchSize', 'maximumAttempts', 'verificationWindow', 'pendingExpiry', 'activeExpiry'], 'number', 'integerOnly' => true, 'min' => 1];

        return $rules;
    }

    public function getFromEmail(): ?string
    {
        $settings = Craft::$app->getProjectConfig()->get('email');

        return App::parseEnv($this->fromEmail) ?? App::parseEnv($settings['fromEmail']);
    }

    public function getFromName(): ?string
    {
        $settings = Craft::$app->getProjectConfig()->get('email');

        return App::parseEnv($this->fromName) ?? App::parseEnv($settings['fromName']);
    }

    /**
     * A cleared subject field means the default, as its placeholder shows, rather than an email with no subject.
     */
    public function getConfirmationEmailSubject(): string
    {
        return trim($this->confirmationEmailSubject) !== '' ? $this->confirmationEmailSubject : self::DEFAULT_CONFIRMATION_EMAIL_SUBJECT;
    }

    /**
     * A cleared subject field means the default, as its placeholder shows, rather than an email with no subject.
     */
    public function getEmailSubject(): string
    {
        return trim($this->emailSubject) !== '' ? $this->emailSubject : self::DEFAULT_EMAIL_SUBJECT;
    }

    public function getConfirmationEmailTemplate(): ?string
    {
        return $this->_parseTemplatePath($this->confirmationEmailTemplate);
    }

    public function getEmailTemplate(): ?string
    {
        return $this->_parseTemplatePath($this->emailTemplate);
    }


    // Private Methods
    // =========================================================================

    /**
     * The template fields suggest aliases, but aliases such as `@templates` expand to a filesystem path, and Craft's
     * view only loads templates by their name relative to the templates folder. Paths inside that folder are converted
     * to that name; anything else is returned as parsed.
     */
    private function _parseTemplatePath(?string $value): ?string
    {
        $path = App::parseEnv($value);

        if (!$path) {
            return $path;
        }

        $templatesPath = FileHelper::normalizePath(Craft::$app->getPath()->getSiteTemplatesPath(), '/') . '/';
        $normalizedPath = FileHelper::normalizePath($path, '/');

        if (str_starts_with($normalizedPath, $templatesPath)) {
            return substr($normalizedPath, strlen($templatesPath));
        }

        return $path;
    }
}
