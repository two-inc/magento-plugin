<?php
/**
 * Copyright © Two.inc All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Two\Gateway\Model\Config;

use Magento\Framework\App\Config\Initial;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Tax\Model\Calculation as TaxCalculation;
use Psr\Log\LoggerInterface;
use Two\Gateway\Api\BrandRegistryInterface;
use Two\Gateway\Api\Config\RepositoryInterface;
use Two\Gateway\Api\Log\RepositoryInterface as LogRepository;
use Two\Gateway\Model\Config\Backend\CustomHeaders as CustomHeadersBackend;
use Two\Gateway\Model\Config\Backend\TaxCodeMap as TaxCodeMapBackend;
use Two\Gateway\Model\Config\Source\PaymentTermsType;
use Two\Gateway\Model\Config\Source\SurchargeTaxClass as SurchargeTaxClassSource;
use Two\Gateway\Model\Config\Source\SurchargeType as SurchargeTypeSource;
use Two\Gateway\Model\Provenance;
use Two\Gateway\Service\Merchant\SettingsProvider;

/**
 * Config Repository
 */
class Repository implements RepositoryInterface
{
    /**
     * Module whose deployed commit stamps the reported `client_v`. The
     * base gateway runtime is what the API cares about; brand overlays
     * ship on top of it and are surfaced per-module in the admin panel.
     */
    private const PROVENANCE_MODULE = 'Two_Gateway';

    // Only reached when the shipped config.xml default cannot be read.
    private const SURCHARGE_LINE_DESCRIPTION_DEFAULT = 'Payment terms fee - %1 days';

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @var Initial|null
     */
    private $initialConfig;

    /**
     * @var string|null
     */
    private $shippedSurchargeLineDescription;

    /**
     * @var EncryptorInterface
     */
    private $encryptor;
    /**
     * @var UrlInterface
     */
    private $urlBuilder;
    /**
     * @var ProductMetadataInterface
     */
    private $productMetadata;

    /**
     * @var TaxCalculation
     */
    private $taxCalculation;

    /** @var BrandRegistryInterface */
    private $brandRegistry;

    /**
     * @var SettingsProvider Injected via \Proxy in di.xml — this
     *                       Repository owns the API key that the
     *                       provider resolves the merchant record with,
     *                       so a direct binding would be a construction
     *                       cycle. The proxy defers instantiation until
     *                       getDefaultPaymentTerm() first calls it.
     */
    private $settingsProvider;

    /**
     * @var Provenance Resolves the commit the deployed module was built
     *                 from, so outbound telemetry (`client_v`) identifies
     *                 the exact code running, not just the release line.
     *                 Shared with the admin Version panel.
     */
    private $provenance;

    /**
     * \Proxy in di.xml — a direct binding is a construction cycle, as $settingsProvider.
     *
     * @var LogRepository
     */
    private $logRepository;

    /**
     * @var bool whether this request has reported an unreadable tax code map
     */
    private $taxCodeMapReported = false;

    /**
     * Keyed by scoped path and value, so one request reports one bad method once.
     *
     * @var array<string,bool>
     */
    private $reportedSurchargeTypes = [];

    /**
     * Same shape as above, for the product-page button's opt-in switch.
     *
     * @var array<string,bool>
     */
    private $reportedProductButtonValues = [];

    /**
     * @var string|null Optional explicit override. Null = resolve
     *                  lazily from BrandRegistryInterface::getCode().
     *                  Kept as a ctor arg for unit-test injection and
     *                  the rare caller that explicitly targets a
     *                  non-active brand's CCD subtree.
     */
    private $code;

    private $logger;

    /**
     * @param ?string $code Payment-method code. Null (the shipped
     *                      default) defers to the brand registry —
     *                      every `payment/<code>/<key>` path is
     *                      built against the active brand resolved
     *                      from brand.xml at request time. Existing and
     *                      future overlays no longer need a virtualType
     *                      of this Repository.
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        EncryptorInterface $encryptor,
        UrlInterface $urlBuilder,
        ProductMetadataInterface $productMetadata,
        TaxCalculation $taxCalculation,
        BrandRegistryInterface $brandRegistry,
        SettingsProvider $settingsProvider,
        Provenance $provenance,
        LogRepository $logRepository,
        ?string $code = null,
        ?LoggerInterface $logger = null,
        ?Initial $initialConfig = null
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->encryptor = $encryptor;
        $this->urlBuilder = $urlBuilder;
        $this->productMetadata = $productMetadata;
        $this->taxCalculation = $taxCalculation;
        $this->brandRegistry = $brandRegistry;
        $this->settingsProvider = $settingsProvider;
        $this->provenance = $provenance;
        $this->logRepository = $logRepository;
        $this->code = $code;
        $this->logger = $logger;
        $this->initialConfig = $initialConfig;
    }

    /**
     * Active payment-method code. Lazily resolved from the brand
     * registry so swapping the brand (single-overlay invariant) is
     * enough — no virtualType-per-brand needed.
     */
    private function code(): string
    {
        return $this->code ?? $this->brandRegistry->getCode();
    }

    /**
     * Build a brand-aware `payment/<code>/<key>` config path.
     */
    private function path(string $key): string
    {
        return 'payment/' . $this->code() . '/' . $key;
    }

    /**
     * @inheritDoc
     */
    public function isActive(?int $storeId = null): bool
    {
        return $this->isSetFlag($this->path('active'), $storeId);
    }

    /**
     * Retrieve config flag by path, storeId and scope
     *
     * @param string $path
     * @param int|null $storeId
     * @param string|null $scope
     * @return bool
     */
    private function isSetFlag(string $path, ?int $storeId = null, ?string $scope = null): bool
    {
        if (empty($scope)) {
            $scope = ScopeInterface::SCOPE_STORE;
        }

        return $this->scopeConfig->isSetFlag($path, $scope, $storeId);
    }

    /**
     * Retrieve config value
     *
     * @param string $configPath
     * @param int|null $storeId
     * @param string|null $scope
     * @return mixed
     */
    private function getConfig(string $configPath, ?int $storeId = null, ?string $scope = null)
    {
        return $this->scopeConfig->getValue(
            $configPath,
            $scope ?? ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @inheritDoc
     */
    public function getApiKey(?int $storeId = null, ?string $scope = null): string
    {
        return (string)$this->encryptor->decrypt($this->getConfig($this->path('api_key'), $storeId, $scope));
    }

    /**
     * @inheritDoc
     */
    public function isDebugMode(?int $storeId = null, ?string $scope = null): bool
    {
        $scope = $scope ?? ScopeInterface::SCOPE_STORE;
        return $this->isSetFlag(
            $this->path('debug'),
            $storeId,
            $scope
        );
    }

    /**
     * @inheritDoc
     */
    public function getFulfillTrigger(?int $storeId = null): string
    {
        return (string)$this->getConfig($this->path('fulfill_trigger'), $storeId);
    }

    /**
     * @inheritDoc
     */
    public function getFulfillOrderStatusList(?int $storeId = null): array
    {
        return explode(',', (string)$this->getConfig($this->path('fulfill_order_status'), $storeId));
    }

    /**
     * @inheritDoc
     */
    public function isCompanySearchEnabled(?int $storeId = null): bool
    {
        return $this->isSetFlag($this->path('enable_company_search'), $storeId);
    }

    /**
     * @inheritDoc
     */
    public function isOrderIntentEnabled(?int $storeId = null): bool
    {
        return $this->isSetFlag($this->path('enable_order_intent'), $storeId);
    }

    /**
     * @inheritDoc
     */
    public function isInvoiceEmailsEnabled(?int $storeId = null): bool
    {
        return $this->isSetFlag($this->path('enable_invoice_emails'), $storeId);
    }

    /**
     * @inheritDoc
     */
    public function isTaxSubtotalsEnabled(?int $storeId = null): bool
    {
        return $this->isSetFlag($this->path('enable_tax_subtotals'), $storeId);
    }

    /**
     * @inheritDoc
     */
    public function getShippingTaxClassId(?int $storeId = null): ?int
    {
        // Same int cast as core's Tax\Model\Config::getShippingTaxClass().
        $classId = (int)$this->getConfig(self::XML_PATH_SHIPPING_TAX_CLASS, $storeId);
        return $classId > 0 ? $classId : null;
    }

    /**
     * @inheritDoc
     */
    public function isShippingTaxFallbackEnabled(?int $storeId = null): bool
    {
        return $this->isSetFlag($this->path('enable_shipping_tax_fallback'), $storeId);
    }

    /**
     * @inheritDoc
     */
    public function getTaxCodeMap(?int $storeId = null): array
    {
        $map = TaxCodeMapBackend::read($this->getConfig($this->path('tax_code_map'), $storeId));
        if ($map === null) {
            // TWO-26309: an order is never built on a mapping nobody chose. Reported once per request.
            if (!$this->taxCodeMapReported) {
                $this->taxCodeMapReported = true;
                $this->logRepository->addErrorLog(
                    'TaxCodeMapUnreadable',
                    'The stored "Tax codes for 0% lines" value is not one the settings form writes; save it again, or use "Clear saved tax codes".'
                );
            }
            throw new LocalizedException(
                __('The saved tax codes for 0% lines cannot be read. Save them again, or clear them, in the payment settings.')
            );
        }

        return $map;
    }

    /**
     * @inheritDoc
     */
    public function isDepartmentEnabled(?int $storeId = null): bool
    {
        return $this->isSetFlag($this->path('enable_department'), $storeId);
    }

    /**
     * @inheritDoc
     */
    public function isProjectEnabled(?int $storeId = null): bool
    {
        return $this->isSetFlag($this->path('enable_project'), $storeId);
    }

    /**
     * @inheritDoc
     */
    public function isOrderNoteEnabled(?int $storeId = null): bool
    {
        return $this->isSetFlag($this->path('enable_order_note'), $storeId);
    }

    /**
     * @inheritDoc
     */
    public function isPONumberEnabled(?int $storeId = null): bool
    {
        return $this->isSetFlag($this->path('enable_po_number'), $storeId);
    }

    /**
     * @inheritDoc
     */
    public function getWeightUnit(?int $storeId = null): string
    {
        return $this->getConfig(self::XML_PATH_WEIGHT_UNIT, $storeId);
    }

    /**
     * @inheritDoc
     */
    public function getUrls(string $route, ?array $params = []): string
    {
        return $this->urlBuilder->getUrl($route, $params);
    }

    /**
     * @inheritDoc
     */
    public function getMode(?int $storeId = null, ?string $scope = null): string
    {
        return EnvironmentMode::normalise($this->getStoredMode($storeId, $scope));
    }

    /**
     * @inheritDoc
     */
    public function getStoredMode(?int $storeId = null, ?string $scope = null): string
    {
        $value = $this->getConfig($this->path('mode'), $storeId, $scope);
        return is_scalar($value) ? (string)$value : '';
    }

    /**
     * @inheritDoc
     */
    public function getCheckoutApiUrl(?string $mode = null): string
    {
        if ($this->isDeveloperMode()) {
            $envUrl = getenv('TWO_API_BASE_URL');
            if ($envUrl !== false && $envUrl !== '') {
                return $envUrl;
            }
        }
        $mode = EnvironmentMode::normalise($mode ?: $this->getMode());
        $prefix = $mode === 'production' ? 'api' : ('api.' . $mode);
        return sprintf($this->brandRegistry->getCheckoutUrlTemplate(), $prefix);
    }

    /**
     * @inheritDoc
     */
    public function getCheckoutPageUrl(?string $mode = null): string
    {
        if ($this->isDeveloperMode()) {
            $envUrl = getenv('TWO_CHECKOUT_BASE_URL');
            if ($envUrl !== false && $envUrl !== '') {
                return $envUrl;
            }
        }
        $mode = EnvironmentMode::normalise($mode ?: $this->getMode());
        $prefix = $mode === 'production' ? 'checkout' : ('checkout.' . $mode);
        return sprintf($this->brandRegistry->getCheckoutUrlTemplate(), $prefix);
    }

    /**
     * Check if Magento is in developer mode.
     *
     * Reads from app/etc/env.php directly to avoid State DI injection
     *. Equivalent to State::getMode() === MODE_DEVELOPER.
     *
     * @return bool
     */
    protected function isDeveloperMode(): bool
    {
        if (defined('BP')) {
            $envFile = BP . '/app/etc/env.php';
            if (file_exists($envFile)) {
                $env = include $envFile;
                return ($env['MAGE_MODE'] ?? '') === 'developer';
            }
        }
        return false;
    }

    /**
     * Get brand identifier for checkout page URL decoration.
     *
     * Returns empty in production so URLs stay clean — the checkout
     * domain itself conveys the brand there. Only emitted in non-prod
     * modes where domains are shared across brands.
     *
     * @return string
     */
    public function getBrand(): string
    {
        if ($this->getMode() === 'production') {
            return '';
        }
        // Dev-loop override: developers can route a non-prod build to a
        // specific brand sub-stack via TWO_BRAND. Sanitise — the value
        // goes straight into a query string emitted to the buyer
        // browser, so a typo like "TWO_BRAND=foo bar" must not slip
        // through.
        $envBrand = getenv("TWO_BRAND");
        if ($envBrand !== false && $envBrand !== "" && preg_match("/^[a-z0-9-]+$/i", $envBrand)) {
            return $envBrand;
        }
        return $this->brandRegistry->getBrandTag();
    }

    /**
     * Get brand version for checkout page URL decoration.
     *
     * Resolved by Makefile: 'qa' for @two.inc gcloud users, empty otherwise.
     * Overridable via TWO_BRAND_VERSION in .env. Returns empty in
     * production — see getBrand().
     *
     * @return string
     */
    public function getBrandVersion(): string
    {
        if ($this->getMode() === 'production') {
            return '';
        }
        $envVersion = getenv('TWO_BRAND_VERSION');
        if ($envVersion !== false && $envVersion !== '') {
            return $envVersion;
        }
        return '';
    }

    /**
     * @inheritDoc
     */
    public function getMagentoVersion(): string
    {
        return $this->productMetadata->getVersion();
    }

    /**
     * @inheritDoc
     */
    public function getExtensionPlatformName(): ?string
    {
        $versionData = $this->getExtensionVersionData();
        if (isset($versionData['client'])) {
            return $versionData['client'];
        }

        return null;
    }

    /**
     * Extension version as recorded in config, with no provenance suffix.
     * This is the release line only.
     *
     * Read from core's own `payment/two_payment/version`, never the brand's
     * `payment/<code>/version`: the version belongs to this module, which
     * declares it in its config.xml, and a brand overlay (ABN's
     * `abn_payment`) does not declare one. Reading the brand path left
     * every overlay shop reporting no plugin version (ABN-649).
     */
    private function getConfiguredVersion()
    {
        return $this->getConfig(self::XML_PATH_VERSION);
    }

    /**
     * Version string reported to the API: the configured release version
     * suffixed with `+<sha7>` of the commit the deployed code was built
     * from, e.g. `2.0.1+6f8534e` (TWO-25197).
     *
     * The suffix is appended ONLY when a SHA actually resolves — a bare
     * trailing `+` would be worse than no provenance at all, since it
     * reads as a truncated value rather than an absent one. An install
     * with neither Composer metadata nor a git checkout reports the bare
     * version, unchanged from before.
     *
     * `+` is not URL-safe in a query value (it decodes to a space), but
     * addVersionDataInURL() emits this through http_build_query(), which
     * percent-encodes it as `%2B`.
     */
    private function getReportedVersion(): ?string
    {
        $version = $this->getConfiguredVersion();
        if ($version === null) {
            return null;
        }
        $version = (string)$version;
        if ($version === '') {
            return '';
        }
        $commit = $this->provenance->commitForModule(self::PROVENANCE_MODULE);

        return $commit === '' ? $version : $version . '+' . $commit;
    }

    /**
     * Returns extension version Array
     *
     * @return array
     */
    private function getExtensionVersionData(): array
    {
        return [
            'client' => 'Magento',
            'client_v' => $this->getReportedVersion()
        ];
    }

    /**
     * @inheritDoc
     */
    public function getExtensionDBVersion(): ?string
    {
        // Deliberately the bare configured version, NOT the `+<sha>`
        // provenance-stamped one: this is the DB/config schema version
        // that callers compare against release numbers.
        $version = $this->getConfiguredVersion();

        return $version === null ? null : (string)$version;
    }

    /**
     * The extension version reported to the API: the release version with
     * the deployed commit appended when one resolves, e.g. `2.0.1+6f8534e`.
     * Not on the interface, so modules implementing it are unaffected.
     */
    public function getReportedExtensionVersion(): ?string
    {
        return $this->getReportedVersion();
    }

    /**
     * @inheritDoc
     */
    public function addVersionDataInURL(string $url): string
    {
        $queryString = $this->getExtensionVersionData();
        if (!empty($queryString)) {
            if (strpos($url, '?') !== false) {
                $url = sprintf('%s&%s', $url, http_build_query($queryString));
            } else {
                $url = sprintf('%s?%s', $url, http_build_query($queryString));
            }
        }

        return $url;
    }

    /**
     * @inheritDoc
     */
    public function isAddressSearchEnabled(?int $storeId = null): bool
    {
        // TWO-25503: `enable_company_search` OFF relocates company search to
        // the payment tile — it does not disable it — but it retires the
        // convenience "Autofill company address" exists for, so autofill is
        // OFF too. Gating the READ, not just the admin save
        // (AddressSearchToggle), so a row stored before this coupling
        // existed — or written by config:set/import — can never disagree
        // with what the admin form shows (matches the PrestaShop resolver).
        return $this->isCompanySearchEnabled($storeId)
            && $this->isSetFlag($this->path('enable_address_search'), $storeId);
    }

    /**
     * @inheritDoc
     */
    public function getPaymentTermsType(?int $storeId = null): string
    {
        return (string)$this->getConfig($this->path('payment_terms_type'), $storeId) ?: 'standard';
    }

    /**
     * @inheritDoc
     */
    public function getPaymentTermsDurationDays(?int $storeId = null): int
    {
        // StoredTerm, not a cast: a cast reads '1e2' as 100 where the admin reads it as no term.
        return StoredTerm::days($this->getConfig($this->path('payment_terms_duration_days'), $storeId)) ?? 0;
    }

    /**
     * @inheritDoc
     */
    public function getPaymentTerms(?int $storeId = null): array
    {
        $value = (string)$this->getConfig($this->path('payment_terms'), $storeId);
        if ($value === '') {
            return [];
        }
        return array_map('intval', explode(',', $value));
    }

    /**
     * @inheritDoc
     */
    public function getAllBuyerTerms(?int $storeId = null): array
    {
        // EOM: offered days are not filtered to the API-eligible set. TWO-25656.
        $terms = $this->getPaymentTerms($storeId);
        $custom = $this->getPaymentTermsDurationDays($storeId);
        if ($custom > 0) {
            $terms[] = $custom;
        }
        $terms = array_values(array_unique($terms));
        sort($terms);

        // config:set bypasses the fields' save-time entitlement check.
        $offered = array_map('intval', $this->settingsProvider->getAvailableTerms($storeId));
        // An unresolvable record offers nothing: no term may be offered on trust.
        if ($offered === []) {
            if ($terms !== [] && $this->logger !== null) {
                $this->logger->debug(
                    'Merchant payment terms could not be resolved - no terms offered to the buyer.'
                );
            }
            return [];
        }

        $dropped = array_values(array_diff($terms, $offered));
        if ($dropped !== [] && $this->logger !== null) {
            $this->logger->debug(sprintf(
                'Payment terms %s are configured but not offered by the merchant record (offered: %s) - not offered to the buyer.',
                implode(', ', $dropped),
                implode(', ', $offered)
            ));
        }

        return array_values(array_intersect($terms, $offered));
    }

    /**
     * @inheritDoc
     */
    public function isBuyerTermAvailable(int $termDays, ?int $storeId = null): bool
    {
        return in_array($termDays, $this->getAllBuyerTerms($storeId), true);
    }

    public function getDefaultPaymentTerm(?int $storeId = null): ?int
    {
        $terms = $this->getAllBuyerTerms($storeId);
        // An admin who has explicitly configured a default term owns that
        // choice — the merchant API must not silently override it. Honour
        // the configured value whenever it is one of the offered buyer
        // terms. (There is no config.xml fallback for this path, so a value
        // here means the admin actually saved one — see etc/config.xml.)
        $default = (int)$this->getConfig($this->path('default_payment_term'), $storeId);
        if ($default > 0 && in_array($default, $terms, true)) {
            return $default;
        }
        // No explicit admin choice: the merchant's API default (due_in_days)
        // when it is an offered term (TWO-24859).
        $apiDefault = $this->settingsProvider->getDefaultTerm($storeId);
        if ($apiDefault !== null && in_array($apiDefault, $terms, true)) {
            return $apiDefault;
        }
        if (in_array(self::PREFERRED_DEFAULT_TERM, $terms, true)) {
            return self::PREFERRED_DEFAULT_TERM;
        }
        // With nothing offered there is no default: an invented one offers a
        // term the merchant's account cannot honour.
        return $terms ? min($terms) : null;
    }

    /**
     * @inheritDoc
     */
    public function getSurchargeType(?int $storeId = null): string
    {
        $raw = $this->getConfig($this->path('surcharge_type'), $storeId);
        // '0' is falsy in PHP, so the old `?: 'none'` read a stored '0' as none.
        $stored = ($raw === null || $raw === '') ? SurchargeTypeSource::NONE : (string)$raw;
        // The choke point for every runtime read, so `config:set` and imports are guarded too.
        if (!SurchargeTypeSource::isKnown($stored)) {
            // The only place this is reported; the catchers downstream stay quiet.
            $reportKey = $this->path('surcharge_type') . '|' . (string)$storeId . '|' . $stored;
            if (!isset($this->reportedSurchargeTypes[$reportKey])) {
                $this->reportedSurchargeTypes[$reportKey] = true;
                $this->logRepository->addErrorLog('Unrecognised stored surcharge method', [
                    'path' => $this->path('surcharge_type'),
                    'store_id' => $storeId,
                    'value' => $stored,
                ]);
            }
            // Generic, because it reaches the BUYER; placement uses this wording too.
            throw new LocalizedException(
                __(
                    'Invoice purchase with %1 is not available for this order.',
                    $this->brandRegistry->getProductName()
                )
            );
        }

        return $stored;
    }

    /**
     * @inheritDoc
     */
    public function isSurchargeDifferential(?int $storeId = null): bool
    {
        return $this->isSetFlag($this->path('surcharge_differential'), $storeId);
    }

    /**
     * @inheritDoc
     */
    public function getSurchargeLineDescription(?int $storeId = null): string
    {
        $stored = (string)$this->getConfig($this->path('surcharge_line_description'), $storeId);
        if ($stored !== '' && $stored !== $this->shippedSurchargeLineDescription()) {
            return $stored;
        }

        if ($this->getPaymentTermsType($storeId) === PaymentTermsType::END_OF_MONTH) {
            $eom = (string)$this->getConfig($this->path('surcharge_line_description_eom'), $storeId);
            if ($eom !== '') {
                return $eom;
            }
        }

        return $this->shippedSurchargeLineDescription();
    }

    /** Each brand overlay ships its own wording, so a stored value equal to it is not a merchant customisation. */
    private function shippedSurchargeLineDescription(): string
    {
        if ($this->shippedSurchargeLineDescription === null) {
            $shipped = $this->initialConfig
                ? ($this->initialConfig->getData('default')['payment'][$this->code()]['surcharge_line_description']
                    ?? null)
                : null;
            $this->shippedSurchargeLineDescription = is_scalar($shipped)
                ? (string)$shipped
                : self::SURCHARGE_LINE_DESCRIPTION_DEFAULT;
        }

        return $this->shippedSurchargeLineDescription;
    }

    /**
     * @inheritDoc
     */
    public function getCustomSurchargeTaxRate(?int $storeId = null): float
    {
        // DEPRECATED FIELD: initial attempt at tax support, superseded
        // by the tax-rule-based configurable selector (surcharge_tax_class),
        // retained only for pre-existing merchants. Stored config key
        // stays `surcharge_tax_rate` on purpose — renaming the persisted
        // core_config_data path would be a data migration with zero
        // benefit; only the code-level name changed.
        $configured = $this->getConfig($this->path('surcharge_tax_rate'), $storeId);
        if ($configured !== null && $configured !== '') {
            return (float)$configured;
        }
        return $this->getDefaultTaxRate($storeId);
    }

    /**
     * @inheritDoc
     */
    public function hasCustomSurchargeTaxRate(?int $storeId = null, ?string $scope = null): bool
    {
        // Existence, not truthiness: a merchant-configured rate of 0 or
        // "0.00" is still a real value and must keep the deprecated
        // "Custom" treatment available (falsy-zero bug guard). '' is
        // excluded because etc/config.xml declares an empty
        // <surcharge_tax_rate/> initial node, so scopeConfig yields ''
        // (not null) even when no merchant ever touched the field.
        $configured = $this->getConfig($this->path('surcharge_tax_rate'), $storeId, $scope);
        return $configured !== null && $configured !== '';
    }

    /**
     * @inheritDoc
     */
    public function getSurchargeTaxClassId(?int $storeId = null): ?int
    {
        $configured = $this->getConfig($this->path('surcharge_tax_class'), $storeId);
        // Unselected ('' / unset) or the deprecated "custom" flat-rate
        // treatment means the flat-rate path — upgrading merchants who
        // never re-save the config keep their existing behaviour, and
        // "custom" is the explicit spelling of that same choice. The
        // non-numeric guard is deliberate: any unknown token must never
        // int-cast to 0, because class id 0 is a real selection ("None"
        // = never taxed).
        if ($configured === null
            || $configured === ''
            || $configured === SurchargeTaxClassSource::CUSTOM
            || !is_numeric($configured)
        ) {
            return null;
        }
        return (int)$configured;
    }

    /**
     * Look up the store's default tax rate from Magento's tax rules.
     *
     * @param int|null $storeId
     * @return float
     */
    public function getDefaultTaxRate(?int $storeId = null): float
    {
        $productTaxClassId = (int)$this->getConfig(self::XML_PATH_DEFAULT_PRODUCT_TAX_CLASS, $storeId);
        if ($productTaxClassId <= 0) {
            return 0.0;
        }
        $request = $this->taxCalculation->getRateRequest(null, null, null, $storeId);
        $request->setProductClassId($productTaxClassId);
        return (float)$this->taxCalculation->getRate($request);
    }

    /**
     * @inheritDoc
     */
    public function getSurchargeConfig(int $days, ?int $storeId = null): array
    {
        $prefix = sprintf('payment/%s/surcharge_%d_', $this->code(), $days);
        return [
            'percentage' => (float)$this->getConfig($prefix . 'percentage', $storeId),
            'fixed' => (float)$this->getConfig($prefix . 'fixed', $storeId),
            'limit' => $this->configuredLimit($this->getConfig($prefix . 'limit', $storeId)),
        ];
    }

    /**
     * The surcharge limit stored for one grid row, or null when there is none.
     *
     * Only EMPTINESS means "no limit" as far as the admin is concerned, and a
     * limit of exactly 0 is a real instruction that is relayed verbatim: a cap
     * of zero clamps the buyer fee to zero, which is a different instruction
     * from an ABSENT cap (absence is what means uncapped). So this boundary
     * must not normalise a zero away.
     *
     * Everything that is not a usable number does resolve to absent. The admin
     * grid refuses junk on save (TWO-25289), but the stored row can still be
     * written by a hand edit, `bin/magento config:set` or a config import, and
     * those are exactly the routes that justify relaying a stored zero — so
     * they have to be handled here rather than assumed away. A bare `(float)`
     * cast turned `abc` into a hard cap of 0 and suppressed the fee, and let a
     * negative through as `cap => -10.0`, which is refused upstream and
     * surfaces to the buyer as a generic failure. `1e400` casts to INF and
     * would fail the pricing request at serialisation time instead. A
     * non-scalar (an array, from the same hand-edit routes) is a warning when
     * cast to string.
     *
     * @param mixed $stored
     */
    private function configuredLimit($stored): ?float
    {
        if ($stored === null || !is_scalar($stored)) {
            return null;
        }
        $raw = trim((string)$stored);
        if ($raw === '' || !is_numeric($raw)) {
            return null;
        }
        $limit = (float)$raw;
        if (!is_finite($limit) || $limit < 0) {
            return null;
        }

        return $limit;
    }

    /**
     * @inheritDoc
     */
    public function getSurchargeFixedCurrency(?int $storeId = null): string
    {
        return (string)$this->getConfig($this->path('surcharge_fixed_currency'), $storeId);
    }

    /**
     * @inheritDoc
     */
    public function getSurchargeRoundingBasis(?int $storeId = null): string
    {
        return (string)$this->getConfig($this->path('surcharge_rounding_basis'), $storeId) ?: 'none';
    }

    /**
     * @inheritDoc
     */
    public function getSurchargeRoundingStep(?int $storeId = null): float
    {
        return (float)$this->getConfig($this->path('surcharge_rounding_step'), $storeId);
    }

    /**
     * @inheritDoc
     */
    public function getVendorSiteName(?int $storeId = null): string
    {
        return (string)$this->getConfig($this->path('vendor_site_name'), $storeId);
    }

    /**
     * @inheritDoc
     */
    public function isAboutLinkEnabled(?int $storeId = null): bool
    {
        return $this->isSetFlag($this->path('show_about_link'), $storeId);
    }

    /**
     * @inheritDoc
     */
    public function isProductMessageEnabled(?int $storeId = null): bool
    {
        return $this->isSetFlag($this->path('product_message_enabled'), $storeId);
    }

    /**
     * @inheritDoc
     */
    public function isProductButtonEnabled(?int $storeId = null): bool
    {
        $path = $this->path('product_button_enabled');
        $raw = $this->getConfig($path, $storeId);

        // Only an ABSENT row takes the field's default, which etc/config.xml
        // declares as off. An explicitly stored empty string is a value nothing
        // understands, not an absence, so it falls through to the refusal below
        // rather than quietly disabling the feature the merchant switched on.
        if ($raw === null) {
            return false;
        }

        $stored = is_scalar($raw) ? (string)$raw : gettype($raw);

        // The choke point for the runtime read, so `config:set`, a hand-edited
        // row and an import are guarded as well as the admin form. isSetFlag()
        // would read "garbage" as TRUE and put a buyer-facing control on the
        // storefront under a configuration nobody chose, which is the failure
        // this standard exists to stop.
        if ($stored !== '0' && $stored !== '1') {
            $reportKey = $path . '|' . (string)$storeId . '|' . $stored;
            if (!isset($this->reportedProductButtonValues[$reportKey])) {
                $this->reportedProductButtonValues[$reportKey] = true;
                $this->logRepository->addErrorLog('Unrecognised stored product page button setting', [
                    'path' => $path,
                    'store_id' => $storeId,
                    'value' => $stored,
                ]);
            }

            // Generic, because this wording can reach a BUYER. The caller is a
            // product-page block, which catches it and withholds the button
            // rather than letting it take the page down.
            throw new LocalizedException(
                __(
                    'Invoice purchase with %1 is not available for this order.',
                    $this->brandRegistry->getProductName()
                )
            );
        }

        return $stored === '1';
    }

    /**
     * @inheritDoc
     */
    public function getProductMessage(?int $storeId = null): string
    {
        $stored = $this->getConfig($this->path('product_message'), $storeId);

        // A config.php import or a hand-edited row can leave an array here,
        // and casting one to string is a warning Magento's error handler
        // raises as an exception — which the template engine rethrows, taking
        // the whole product page down over a promotional line. Non-scalar is
        // treated as absent, same shape as configuredLimit() above.
        return is_scalar($stored) ? (string)$stored : '';
    }

    /**
     * @inheritDoc
     */
    public function isDisplayTooltipsEnabled(?int $storeId = null): bool
    {
        return $this->isSetFlag($this->path('display_tooltips'), $storeId);
    }

    /**
     * @inheritDoc
     */
    public function isClearSettingsOnUninstallEnabled(?int $storeId = null): bool
    {
        return $this->isSetFlag($this->path('clear_settings_on_uninstall'), $storeId);
    }

    /**
     * @inheritDoc
     */
    public function getSubtitle(?int $storeId = null): string
    {
        return (string)$this->getConfig($this->path('subtitle'), $storeId);
    }

    /**
     * @inheritDoc
     */
    public function isSslVerificationDisabled(?int $storeId = null): bool
    {
        return $this->isSetFlag($this->path('disable_ssl_verify'), $storeId);
    }

    /**
     * @inheritDoc
     */
    public function getCustomHeaders(?int $storeId = null): array
    {
        return $this->customHeaders($storeId, false);
    }

    /**
     * @inheritDoc
     */
    public function getBrowserCustomHeaders(?int $storeId = null): array
    {
        return $this->customHeaders($storeId, true);
    }

    /**
     * The admin table refuses an unsendable row at entry, but a stored value
     * can still arrive from `config:set` or an import, so the same rules are
     * re-applied here rather than trusted.
     *
     * @return array<string, string>
     */
    private function customHeaders(?int $storeId, bool $browserOnly): array
    {
        $stored = (string)$this->getConfig($this->path('custom_headers'), $storeId);

        $headers = [];
        $seen = [];
        foreach (CustomHeadersBackend::decode($stored) as $rawRow) {
            $row = CustomHeadersBackend::normaliseRow($rawRow);
            if (!CustomHeadersBackend::isUsableName($row['name'])
                || !CustomHeadersBackend::isSendableValue($row['value'])
            ) {
                continue;
            }
            if ($browserOnly && $row['send_from_browser'] === '') {
                continue;
            }

            // Field names are case-insensitive, so two rows differing only in
            // case are one header; the first is kept.
            $key = strtolower($row['name']);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $headers[$row['name']] = $row['value'];
        }

        return $headers;
    }

    /**
     * @inheritDoc
     */
    public function getTrustedProxies(?int $storeId = null): array
    {
        $configured = (string)$this->getConfig($this->path('trusted_proxies'), $storeId);
        $entries = preg_split('/[\s,;]+/', $configured) ?: [];

        return array_values(array_unique(array_filter($entries, static fn($entry) => $entry !== '')));
    }

    /**
     * @inheritDoc
     */
    public function isRateLimitDisabled(?int $storeId = null): bool
    {
        return $this->isSetFlag($this->path('disable_rate_limit'), $storeId);
    }
}
