<?php
namespace verbb\backinstock\models;

use verbb\backinstock\BackInStock;
use verbb\backinstock\records\Log as LogRecord;

use Craft;
use craft\base\Model;
use craft\helpers\App;
use craft\helpers\Json;

use DateTime;
use JsonException;

use yii\validators\InlineValidator;

use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\Plugin as Commerce;

/**
 * @deprecated in 4.2.0. Use [[Subscription]] and [[\verbb\backinstock\records\Subscription]] instead.
 */
class Log extends Model
{
    // Static Methods
    // =========================================================================

    public static function normalizeRecipient(?string $email): string
    {
        $email = trim($email ?? '');

        if ($email === '' || !mb_check_encoding($email, 'UTF-8')) {
            return '';
        }

        $separatorPosition = strrpos($email, '@');

        if ($separatorPosition === false) {
            return strtolower($email);
        }

        $localPart = strtolower(substr($email, 0, $separatorPosition));
        $domain = substr($email, $separatorPosition + 1);

        if (function_exists('idn_to_ascii')) {
            // The same form that validation and the mailer ask for. IDNA_DEFAULT depends on the server, and before ICU 76 it
            // counts straße.de and strasse.de as one domain.
            $asciiDomain = idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);

            if ($asciiDomain === false) {
                return '';
            }

            $domain = $asciiDomain;
        } elseif (preg_match('/[^\x20-\x7E]/', $domain)) {
            return '';
        }

        return $localPart . '@' . strtolower($domain);
    }

    public static function createPendingKey(?string $email, ?int $variantId, ?int $siteId, ?string $locale): ?string
    {
        $email = self::normalizeRecipient($email);

        if ($email === '' || !$variantId || !$siteId) {
            return null;
        }

        // Options provide template context but must not create unbounded subscription identities.
        return hash('sha256', Json::encode([
            'email' => $email,
            'variantId' => $variantId,
            'siteId' => $siteId,
            'locale' => $locale,
        ]));
    }

    /**
     * Removes invisible characters from the domain, which can come along when an address is copied. Domain names ignore
     * them, so the address passes validation and shares its identity with the plain one, but the mailer refuses it.
     */
    public static function cleanEmail(?string $email): ?string
    {
        $domain = strrchr($email ?? '', '@');

        if ($domain === false) {
            return $email;
        }

        // Soft hyphen, zero-width space, word joiner, byte order mark and similar. Null means it isn't valid UTF-8.
        $cleanDomain = preg_replace('/[\x{AD}\x{180E}\x{200B}\x{2060}-\x{2064}\x{206A}-\x{206F}\x{FEFF}]/u', '', $domain) ?? $domain;

        // Zero-width joiners are part of some Persian and Indic domains, so they're only strays in an ASCII one.
        $asciiDomain = str_replace(["\u{200C}", "\u{200D}"], '', $cleanDomain);

        if (!preg_match('/[^\x00-\x7F]/', $asciiDomain)) {
            $cleanDomain = $asciiDomain;
        }

        return substr($email, 0, -strlen($domain)) . $cleanDomain;
    }


    // Constants
    // =========================================================================

    public const MAX_OPTIONS_BYTES = 8192;
    public const MAX_OPTIONS_DEPTH = 8;


    // Properties
    // =========================================================================

    public ?string $id = null;
    public ?int $variantId = null;
    public ?int $siteId = null;
    public ?string $locale = null;
    public array $options = [];
    public bool $isNotified = false;
    public ?string $pendingKey = null;
    public ?DateTime $dateCreated = null;
    public ?DateTime $dateUpdated = null;
    public ?string $uid = null;

    private ?string $_email = null;
    private ?Variant $_variant = null;
    private ?string $_optionsError = null;
    private bool $_hasDuplicateError = false;
    private ?int $_duplicateId = null;


    // Public Methods
    // =========================================================================

    public function beforeValidate(): bool
    {
        $this->_hasDuplicateError = false;
        $this->_duplicateId = null;

        return parent::beforeValidate();
    }

    public function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['email', 'variantId'], 'required'];
        $rules[] = [['email'], 'email', 'enableIDN' => App::supportsIdn(), 'enableLocalIDN' => false];
        $rules[] = [['variantId', 'siteId'], 'number', 'integerOnly' => true];
        $rules[] = [['variantId'], 'validateVariant'];
        $rules[] = [['variantId'], 'validateLog'];
        $rules[] = [['options'], 'validateOptions', 'skipOnEmpty' => false];

        return $rules;
    }

    public function getEmail(): ?string
    {
        return $this->_email;
    }

    public function setEmail(?string $email): void
    {
        $this->_email = trim(self::cleanEmail(strtolower($email ?? '')));
    }

    public function setOptionsFromRequest(mixed $options): void
    {
        $this->_optionsError = null;
        $this->options = [];

        if ($options === null || $options === '') {
            return;
        }

        // Templates pass `options | json_encode`, which gives `[]` for an empty hash and `null` for a missing value.
        if (is_string($options) && in_array(trim($options), ['[]', 'null'], true)) {
            return;
        }

        if (!is_string($options) || strlen($options) > self::MAX_OPTIONS_BYTES || !str_starts_with(ltrim($options), '{')) {
            $this->_optionsError = Craft::t('craft-commerce-back-in-stock', 'Options must be a valid JSON object no larger than 8 KB.');

            return;
        }

        try {
            $decoded = json_decode($options, true, self::MAX_OPTIONS_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->_optionsError = Craft::t('craft-commerce-back-in-stock', 'Options must be a valid JSON object no larger than 8 KB.');

            return;
        }

        if (!is_array($decoded)) {
            $this->_optionsError = Craft::t('craft-commerce-back-in-stock', 'Options must be a valid JSON object no larger than 8 KB.');

            return;
        }

        $this->options = $decoded;
    }

    public function getPendingIdentityKey(): ?string
    {
        if ($this->isNotified) {
            return null;
        }

        return self::createPendingKey($this->getEmail(), $this->variantId, $this->siteId, $this->locale);
    }

    public function getHasOnlyDuplicateError(): bool
    {
        return $this->_hasDuplicateError && count($this->getErrors()) === 1 && count($this->getErrors('variantId')) === 1;
    }

    /**
     * The ID of the existing request found while saving, once a listener had made its changes. A duplicate of what was
     * posted is found earlier, by validation, and doesn't set it.
     */
    public function getDuplicateId(): ?int
    {
        return $this->_duplicateId;
    }

    public function markAsDuplicate(?int $duplicateId = null): void
    {
        $this->_duplicateId = $duplicateId;

        if (!$this->_hasDuplicateError) {
            $this->_hasDuplicateError = true;
            $this->addError('variantId', Craft::t('craft-commerce-back-in-stock', 'Your email is already subscribed to receive updates for this product.'));
        }
    }

    public function getVariant(): ?Variant
    {
        if ($this->variantId) {
            $this->siteId ??= Craft::$app->getSites()->getCurrentSite()->id;

            // Reuse the live variant that passed validation for the immediate response. Email delivery revalidates it independently.
            if (!$this->_variant || $this->_variant->id !== $this->variantId || $this->_variant->siteId !== $this->siteId) {
                $this->_variant = BackInStock::$plugin->getService()->getLiveVariant($this->variantId, $this->siteId);
            }

            return $this->_variant;
        }

        return null;
    }

    public function getProduct(): ?Product
    {
        if ($variant = $this->getVariant()) {
            return $variant->getProduct();
        }

        return null;
    }

    public function validateVariant(string $attribute, ?array $params, InlineValidator $validator): void
    {
        $variant = $this->getVariant();

        if (!$variant) {
            $validator->addError($this, $attribute, Craft::t('craft-commerce-back-in-stock', 'Unable to find variant.'), $params);
        }

        if ($variant && BackInStock::$plugin->getService()->isVariantInStock($variant)) {
            $validator->addError($this, $attribute, Craft::t('craft-commerce-back-in-stock', 'Variant is in stock.'), $params);
        }
    }

    public function validateLog(string $attribute, ?array $params, InlineValidator $validator): void
    {
        $pendingKey = $this->getPendingIdentityKey();

        if (!$pendingKey) {
            return;
        }

        $duplicateQuery = LogRecord::find()->where(['pendingKey' => $pendingKey]);

        // A request made before its site moved to another store can't be notified in the new one, so it isn't a duplicate.
        if ($store = Commerce::getInstance()->getStores()->getStoreBySiteId($this->siteId)) {
            $duplicateQuery->andWhere(['storeId' => $store->id]);
        }

        if ($this->id) {
            $duplicateQuery->andWhere(['not', ['id' => $this->id]]);
        }

        if ($duplicateQuery->exists()) {
            $this->markAsDuplicate();
        }
    }

    public function validateOptions(string $attribute, ?array $params, InlineValidator $validator): void
    {
        if ($this->_optionsError || strlen(Json::encode($this->options)) > self::MAX_OPTIONS_BYTES || $this->_optionsDepth($this->options) > self::MAX_OPTIONS_DEPTH) {
            $validator->addError($this, $attribute, $this->_optionsError ?? Craft::t('craft-commerce-back-in-stock', 'Options must be a valid JSON object no larger than 8 KB.'), $params);
        }
    }


    // Private Methods
    // =========================================================================

    private function _optionsDepth(array $options, int $depth = 1): int
    {
        $maximumDepth = $depth;

        foreach ($options as $value) {
            if (is_array($value)) {
                $maximumDepth = max($maximumDepth, $this->_optionsDepth($value, $depth + 1));
            }
        }

        return $maximumDepth;
    }

}
