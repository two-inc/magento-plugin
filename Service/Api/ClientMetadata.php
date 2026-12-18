<?php
/**
 * Copyright © Two.inc All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Two\Gateway\Service\Api;

use Magento\Framework\App\ProductMetadataInterface;
use Throwable;
use Two\Gateway\Api\ClientMetadataContributorInterface;
use Two\Gateway\Api\Config\RepositoryInterface as ConfigRepository;

/**
 * The X-Two-Client-Metadata header: which plugin, Magento and PHP versions
 * the shop runs, plus any storefront a contributor adds, such as Hyvä
 * (TWO-27240, ABN-649). It replaces the `client` and `client_v` query params,
 * which name the plugin alone.
 *
 * Sent only on server-side calls, never from the browser, so the shop's
 * Magento and PHP versions are not published to buyers.
 *
 * The API answers a header that breaks its rules with a 400 on every
 * endpoint, so every value is checked here first: a value that does not fit
 * is left out, and when a required field does not fit there is no header at
 * all, and the adapter falls back to the query params.
 */
class ClientMetadata
{
    /**
     * Lower case: header names are case-insensitive, and the debrand guard
     * reads a capitalised brand in a string as copy an overlay cannot change.
     */
    public const HEADER = 'x-two-client-metadata';

    /** The API's limit on the header. */
    private const MAX_BYTES = 1024;

    /**
     * The API's rule for every value: 1 to 64 printable ASCII characters,
     * with no space at either end. `\z`, not `$`, which would let a trailing
     * newline through.
     */
    private const VALUE_PATTERN = '/^[\x21-\x7E](?:[\x20-\x7E]{0,62}[\x21-\x7E])?\z/';

    /** A contributed field name: lower-case snake case, like the API's own. */
    private const NAME_PATTERN = '/^[a-z][a-z0-9_]{0,31}\z/';

    /** Fields the core plugin owns; a contributor cannot set them. */
    private const CORE_FIELDS = [
        'plugin_name',
        'plugin_version',
        'platform_name',
        'platform_version',
        'runtime_name',
        'runtime_version',
    ];

    /**
     * Today's `client` value, kept as the plugin name so the API's
     * client_name, and the reports built on it, stay the same.
     */
    private const PLUGIN_NAME = 'Magento';

    /** @var ProductMetadataInterface */
    private $productMetadata;

    /** @var ConfigRepository */
    private $configRepository;

    /** @var array<ClientMetadataContributorInterface|object> */
    private $contributors;

    /** @var string|false|null the header once built: false means none */
    private $built = null;

    /**
     * @param array<ClientMetadataContributorInterface|object> $contributors each implements the
     *        interface or at least has its public getClientMetadata() method
     */
    public function __construct(
        ProductMetadataInterface $productMetadata,
        ConfigRepository $configRepository,
        array $contributors = []
    ) {
        $this->productMetadata = $productMetadata;
        $this->configRepository = $configRepository;
        $this->contributors = $contributors;
    }

    /**
     * The header value, or null when it cannot be built. Built once per
     * process: none of the versions change while it runs.
     */
    public function value(): ?string
    {
        if ($this->built === null) {
            // Never fails a call: a version lookup that throws (Magento reads
            // its own from cache and Composer) means no header, and the call
            // carries the query params instead.
            try {
                $this->built = $this->build() ?? false;
            } catch (Throwable $e) {
                $this->built = false;
            }
        }
        return $this->built === false ? null : $this->built;
    }

    /**
     * The header's fields as sent, for tests and diagnostics.
     *
     * @return array<string, string>
     */
    public function fields(): array
    {
        $value = $this->value();
        return $value === null ? [] : (array)json_decode($value, true);
    }

    private function build(): ?string
    {
        $core = $this->keepSendable([
            'plugin_name' => self::PLUGIN_NAME,
            'plugin_version' => $this->pluginVersion(),
            'platform_name' => $this->platformName(),
            'platform_version' => $this->productMetadata->getVersion(),
            'runtime_name' => 'PHP',
            'runtime_version' => PHP_VERSION,
        ]);
        if (!isset($core['platform_name'], $core['platform_version'])) {
            return null;
        }

        $extra = $this->keepSendable($this->contributed());
        foreach ([$core + $extra, $core] as $fields) {
            $encoded = json_encode($fields, JSON_UNESCAPED_SLASHES);
            if ($encoded !== false && strlen($encoded) <= self::MAX_BYTES) {
                return $encoded;
            }
        }
        return null;
    }

    /**
     * The version the `client_v` param reports, deployed commit included.
     * Read from the concrete repository, not the interface, so adding it did
     * not change an interface other modules may implement.
     */
    private function pluginVersion(): ?string
    {
        if (method_exists($this->configRepository, 'getReportedExtensionVersion')) {
            return $this->configRepository->getReportedExtensionVersion();
        }
        return $this->configRepository->getExtensionDBVersion();
    }

    /**
     * "Magento Community", or "Magento Enterprise" for Adobe Commerce.
     */
    private function platformName(): string
    {
        return trim($this->productMetadata->getName() . ' ' . $this->productMetadata->getEdition());
    }

    /**
     * @return array<string, mixed>
     */
    private function contributed(): array
    {
        $fields = [];
        foreach ($this->contributors as $contributor) {
            // Implementing the interface is optional: a module that must also
            // run on a core release without it, such as the Hyvä extension,
            // provides the method alone.
            if (!$contributor instanceof ClientMetadataContributorInterface
                && !(is_object($contributor) && method_exists($contributor, 'getClientMetadata'))
            ) {
                continue;
            }
            try {
                $added = $contributor->getClientMetadata();
            } catch (Throwable $e) {
                continue;
            }
            if (!is_array($added)) {
                continue;
            }
            foreach ($added as $name => $value) {
                if (is_string($name)
                    && preg_match(self::NAME_PATTERN, $name) === 1
                    && !in_array($name, self::CORE_FIELDS, true)
                ) {
                    $fields[$name] = $value;
                }
            }
        }
        return $fields;
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, string>
     */
    private function keepSendable(array $fields): array
    {
        $kept = [];
        foreach ($fields as $name => $value) {
            if (is_string($value) && preg_match(self::VALUE_PATTERN, $value) === 1) {
                $kept[$name] = $value;
            }
        }
        return $kept;
    }
}
