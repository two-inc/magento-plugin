<?php
/**
 * PHPUnit bootstrap — provides a PSR-4 autoloader for the plugin
 * namespace and minimal stubs for Magento classes that are referenced
 * by the plugin but unavailable outside the full Magento framework.
 *
 * No vendor/autoload.php or composer install required.
 */
declare(strict_types=1);

// PSR-4 autoloader for Two\Gateway\ → project root
spl_autoload_register(function ($class) {
    $prefix = 'Two\\Gateway\\';
    if (strncmp($prefix, $class, strlen($prefix)) === 0) {
        $relative = substr($class, strlen($prefix));
        $file = __DIR__ . '/../' . str_replace('\\', '/', $relative) . '.php';
        if (file_exists($file)) {
            require $file;
        }
    }
});

// Explicit stubs — classes that need constants or methods
if (!class_exists(\Magento\Framework\Phrase::class)) {
    require_once __DIR__ . '/Stubs/Phrase.php';
}
if (!class_exists(\Magento\Framework\App\State::class)) {
    require_once __DIR__ . '/Stubs/State.php';
}
if (!interface_exists(\Magento\Store\Model\ScopeInterface::class)) {
    require_once __DIR__ . '/Stubs/ScopeInterface.php';
}
if (!interface_exists(\Magento\Framework\App\Config\ScopeConfigInterface::class)) {
    require_once __DIR__ . '/Stubs/ScopeConfigInterface.php';
}
if (!interface_exists(\Magento\Framework\App\ProductMetadataInterface::class)) {
    require_once __DIR__ . '/Stubs/ProductMetadataInterface.php';
}
if (!class_exists(\Magento\Framework\App\Config\Initial::class)) {
    require_once __DIR__ . '/Stubs/InitialConfig.php';
}

if (!class_exists(\Magento\Framework\DataObject::class)) {
    require_once __DIR__ . '/Stubs/DataObject.php';
}
if (!class_exists(\Magento\Framework\App\ResourceConnection::class)) {
    require_once __DIR__ . '/Stubs/ResourceConnection.php';
}
// Payment Information block surface (Area constants + a faithful
// Payment\Block\Info) — needed so Block/Payment/Info's admin-only row
// injection runs against real getSpecificInformation() accumulation
// rather than an empty catch-all class.
if (!class_exists(\Magento\Payment\Block\Info::class, false)) {
    require_once __DIR__ . '/Stubs/PaymentInfo.php';
}
// Storefront block surface, so Block/Product/PromoMessage can be built in a
// unit test without the real view layer.
if (!class_exists(\Magento\Framework\View\Element\Template::class, false)) {
    require_once __DIR__ . '/Stubs/ViewElementTemplate.php';
}
if (!class_exists(\Magento\Tax\Model\Calculation::class)) {
    require_once __DIR__ . '/Stubs/TaxCalculationInterface.php';
}
if (!interface_exists(\Magento\Framework\App\Config\Storage\WriterInterface::class)) {
    require_once __DIR__ . '/Stubs/WriterInterface.php';
}
if (!class_exists(\Magento\Framework\HTTP\Client\Curl::class)) {
    require_once __DIR__ . '/Stubs/Curl.php';
    require_once __DIR__ . '/Stubs/ComponentRegistrar.php';
}
if (!class_exists(\Magento\Framework\HTTP\Client\CurlFactory::class)) {
    require_once __DIR__ . '/Stubs/CurlFactory.php';
}
if (!class_exists(\Magento\Framework\Exception\LocalizedException::class)) {
    require_once __DIR__ . '/Stubs/LocalizedException.php';
}
// Catalog product + registry, for Block/Product/ExpressButton's saleability gate.
if (!class_exists(\Magento\Catalog\Model\Product::class, false)) {
    require_once __DIR__ . '/Stubs/CatalogProduct.php';
}
if (!class_exists(\Magento\Bundle\Model\Product\Price::class)) {
    require_once __DIR__ . '/Stubs/BundlePrice.php';
}
if (!class_exists(\Magento\Catalog\Model\Product\Type::class)) {
    require_once __DIR__ . '/Stubs/ProductType.php';
}
// Sales models (Invoice, Creditmemo, Order) with faithful DataObject
// semantics — required before the catch-all below so the surcharge Total
// collectors operate on real data bags, not empty method-less stubs.
if (!class_exists(\Magento\Sales\Model\Order\Invoice::class, false)) {
    require_once __DIR__ . '/Stubs/SalesModels.php';
}
// Admin scope-resolution collaborators for config source models
// (request params, store manager, Product Tax Class option source).
// Loads BEFORE QuoteModels, whose Store stub implements the StoreInterface
// declared here — a later declaration would lose the collision and strip
// the interface's methods. Per-symbol guards live inside the stub file.
require_once __DIR__ . '/Stubs/AdminScope.php';

// Quote model with the CartInterface relationship intact - required so
// type hints against CartInterface accept Quote mocks.
if (!class_exists(\Magento\Quote\Model\Quote::class, false)) {
    require_once __DIR__ . '/Stubs/QuoteModels.php';
}
// Cache interface with real method signatures (mock targets) and a
// faithful Json serializer (instantiated directly, not mocked) for
// MinimumOrderProvider tests.
if (!interface_exists(\Magento\Framework\App\CacheInterface::class, false)) {
    require_once __DIR__ . '/Stubs/CacheInterface.php';
}
if (!class_exists(\Magento\Framework\Serialize\Serializer\Json::class, false)) {
    require_once __DIR__ . '/Stubs/JsonSerializer.php';
}
// Tax rules engine API surface (TaxCalculationInterface, QuoteDetails*
// data objects and their factories) with real signatures — required so
// SurchargeTaxCalculator tests get functioning factories/data bags
// instead of empty catch-all stubs. NoSuchEntityException must extend
// LocalizedException/\Exception to be throwable, so this loads after
// the LocalizedException stub above.
if (!interface_exists(\Magento\Tax\Api\TaxCalculationInterface::class, false)) {
    require_once __DIR__ . '/Stubs/LocalizedException.php';
    require_once __DIR__ . '/Stubs/TaxEngine.php';
}
// Quote total-collection surface (AbstractTotal with typed collect()
// signature, Total data bag, checkout Session magic bag) — required so
// Model\Total\Surcharge can be instantiated and collected in tests.
if (!class_exists(\Magento\Quote\Model\Quote\Address\Total::class, false)) {
    require_once __DIR__ . '/Stubs/QuoteTotals.php';
}
// Creditmemo total-collection surface (AbstractTotal descending from
// DataObject) — loads after the DataObject stub it extends.
require_once __DIR__ . '/Stubs/SalesTotals.php';
// Config backend-model base class (Model/Config/Backend/* beforeSave
// validation) — extends the DataObject stub, so loads after it.
if (!class_exists(\Magento\Framework\App\Config\Value::class, false)) {
    require_once __DIR__ . '/Stubs/ConfigValue.php';
}

// Admin AJAX controller surface (backend action + JSON result/factory) and
// the encrypted config backend base class, which extends the Value stub
// above; per-symbol guards live inside the stub file.
require_once __DIR__ . '/Stubs/AdminAjaxController.php';

// Admin system-config field renderer surface, so Block/Adminhtml/System/
// Config/Field/* can be constructed and their real _getElementHtml() bodies
// exercised. Loads after the DataObject stub, which the element extends.
require_once __DIR__ . '/Stubs/AdminConfigField.php';

// Dynamic-row variant of the same surface, for the custom-header table.
// Loads after AdminConfigField.php, whose Field class it extends.
require_once __DIR__ . '/Stubs/AdminFieldArray.php';

// Admin order view block and its button list, for the toolbar plugin's
// Check status button (TWO-26300). Loads after AdminFieldArray.php, whose
// AbstractBlock the view extends; per-symbol guards live inside.
require_once __DIR__ . '/Stubs/OrderViewToolbar.php';

// Self-invoice-upload collaborators (Status\History/HistoryFactory,
// OrderRepositoryInterface, SearchCriteriaBuilder, Pdf\Invoice) for
// Service/Invoice/UploadService.php and Cron/ProcessInvoiceUploads.php;
// per-symbol guards live inside the stub file.
require_once __DIR__ . '/Stubs/InvoiceUpload.php';

// Order cancel service and cart repository, for closing an order and
// restoring its cart (TWO-27389).
require_once __DIR__ . '/Stubs/OrderClose.php';

// Config\Structure\Converter (real convert() signature), Module\Dir (real
// getDir() + MODULE_ETC_DIR) and Psr\Log\LoggerInterface (real PSR-3
// methods) — needed so SynthesiseBrandAdminFormProviderTokenTest can mock
// specific methods; the catch-all below creates method-less stubs, which
// PHPUnit cannot configure via ->method(). Per-symbol guards live inside
// the stub file.
require_once __DIR__ . '/Stubs/ConfigStructureSynthesisFixtures.php';

// Order-tax read surface (OrderTaxManagementInterface + its data
// interfaces, CommonTaxCollector's item-type constants) with real
// signatures, so the shipping tax rate Magento declares is mockable;
// per-symbol guards live inside the stub file.
require_once __DIR__ . '/Stubs/OrderTax.php';

// URL builder with a real getUrl() (mock target) so ComposeOrder's
// merchant_urls construction is exercisable; per-symbol guard lives inside.
require_once __DIR__ . '/Stubs/FrameworkUrl.php';

// Remote-address reader and webapi exception behind Service\RateLimiter;
// per-symbol guards live inside the stub file. Loads after the Phrase stub,
// which the exception's constructor is typed against.
require_once __DIR__ . '/Stubs/WebapiRateLimiting.php';

// System-message interface (needs its SEVERITY_* constants) and the backend
// URL builder the message links with; per-symbol guards live inside.
require_once __DIR__ . '/Stubs/AdminNotification.php';

// Payment-method base class with a real isAvailable() and a declared
// $_scopeConfig, so Model\Two's availability gates are testable.
require_once __DIR__ . '/Stubs/PaymentMethod.php';

// Admin/storefront message channel with real adder signatures, so a call to
// it is mockable; per-symbol guard lives inside the stub file.
require_once __DIR__ . '/Stubs/MessageManager.php';
// The flag table, where the tax code section keeps each country's last code list.
require_once __DIR__ . '/Stubs/FlagManager.php';

// View asset repository with a real getUrl(), so the checkout tile's icon URL
// is mockable; per-symbol guard lives inside the stub file.
require_once __DIR__ . '/Stubs/AssetRepository.php';

// Sales grid price column with DataObject semantics, so the surcharge
// column's label rewrite is exercisable. Loads after the DataObject stub.
if (!class_exists(\Magento\Sales\Ui\Component\Listing\Column\Price::class, false)) {
    require_once __DIR__ . '/Stubs/SalesUiColumn.php';
}

// Interception surface for the postprocessing subscriber detection (TWO-26276).
if (!interface_exists(\Magento\Framework\Interception\PluginListInterface::class, false)) {
    require_once __DIR__ . '/Stubs/Interception.php';
}

// Storefront action base for the payment return controllers (TWO-26295);
// per-symbol guard lives inside the stub file.
require_once __DIR__ . '/Stubs/FrontendAction.php';

// Catch-all autoloader for remaining Magento classes/interfaces.
// Creates empty stubs so that type hints, extends, and implements resolve.
spl_autoload_register(function ($class) {
    if (strncmp('Magento\\', $class, 8) !== 0) {
        return;
    }
    $parts = explode('\\', $class);
    $shortName = end($parts);
    $namespace = implode('\\', array_slice($parts, 0, -1));

    if (substr($shortName, -9) === 'Interface') {
        eval("namespace $namespace; interface $shortName {}");
    } else {
        eval("namespace $namespace; class $shortName {}");
    }
});

// Stub the __() translation helper
if (!function_exists('__')) {
    function __()
    {
        $args = func_get_args();
        $text = array_shift($args);
        return new \Magento\Framework\Phrase($text, $args);
    }
}
