<?php
declare(strict_types=1);

namespace Two\Gateway\Test\Unit\Service\Api;

use Magento\Framework\App\ProductMetadataInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Two\Gateway\Api\ClientMetadataContributorInterface;
use Two\Gateway\Api\Config\RepositoryInterface as ConfigRepository;
use Two\Gateway\Model\Config\Repository;
use Two\Gateway\Service\Api\ClientMetadata;

/**
 * ABN-649: the X-Two-Client-Metadata header names the plugin, Magento and PHP
 * versions, plus whatever a storefront contributor adds, and never carries a
 * value the API would refuse the whole call for.
 */
class ClientMetadataTest extends TestCase
{
    /**
     * Given a stock install; When the header is built; Then it names the
     * plugin as today's `client` value, Magento's edition and version, and PHP.
     */
    public function testTheHeaderNamesThePluginMagentoAndPhp(): void
    {
        $this->assertSame(
            [
                'plugin_name' => 'Magento',
                'plugin_version' => '4.2.0+abc1234',
                'platform_name' => 'Magento Community',
                'platform_version' => '2.4.7-p3',
                'runtime_name' => 'PHP',
                'runtime_version' => PHP_VERSION,
            ],
            $this->metadata()->fields()
        );
    }

    /**
     * Given the header; Then it is compact JSON, as the API documents it.
     */
    public function testTheHeaderIsCompactJson(): void
    {
        $value = (string)$this->metadata()->value();

        $this->assertStringStartsWith('{"plugin_name":"Magento","plugin_version":"4.2.0+abc1234"', $value);
        $this->assertStringNotContainsString(' "', $value);
    }

    /**
     * Given a contributor such as the Hyvä extension; Then its fields are
     * added after the core ones.
     */
    public function testAContributorAddsItsFields(): void
    {
        $fields = $this->metadata([], [$this->contributor([
            'theme_name' => 'Hyva',
            'theme_version' => '1.3.10',
            'checkout_name' => 'Hyva Checkout',
            'checkout_version' => '1.2.0',
        ])])->fields();

        $this->assertSame('Magento', $fields['plugin_name']);
        $this->assertSame('1.3.10', $fields['theme_version']);
        $this->assertSame('1.2.0', $fields['checkout_version']);
    }

    /**
     * Given a contributor with the method but not the interface, as a module
     * that must also run on an older core release provides; Then its fields
     * are added too, and an object with neither adds nothing.
     */
    public function testAContributorNeedNotImplementTheInterface(): void
    {
        $withMethod = new class {
            /** @return array<string, string> */
            public function getClientMetadata(): array
            {
                return ['theme_name' => 'Hyva'];
            }
        };
        $without = new class {
        };

        $fields = $this->metadata([], [$withMethod, $without])->fields();

        $this->assertSame('Hyva', $fields['theme_name']);
    }

    /**
     * Given a contributor that names a core field; Then the core value stands.
     */
    public function testAContributorCannotReplaceACoreField(): void
    {
        $fields = $this->metadata([], [$this->contributor([
            'plugin_name' => 'hijacked',
            'runtime_version' => '0.0',
        ])])->fields();

        $this->assertSame('Magento', $fields['plugin_name']);
        $this->assertSame(PHP_VERSION, $fields['runtime_version']);
    }

    /**
     * Given values the API would refuse; Then each is left out, never sent,
     * because one bad field fails the whole call with a 400.
     *
     * @dataProvider unsendableValues
     *
     * @param mixed $value
     */
    public function testAValueTheApiWouldRefuseIsLeftOut($value, string $description): void
    {
        $fields = $this->metadata([], [$this->contributor(['theme_version' => $value])])->fields();

        $this->assertArrayNotHasKey('theme_version', $fields, $description);
        $this->assertSame('Magento', $fields['plugin_name'], $description);
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function unsendableValues(): array
    {
        return [
            'empty' => ['', 'an empty string'],
            'null' => [null, 'null'],
            'too long' => [str_repeat('9', 65), '65 characters'],
            'non-ASCII' => ['Hyvä', 'a non-ASCII character'],
            'leading space' => [' 1.3', 'a leading space'],
            'trailing space' => ['1.3 ', 'a trailing space'],
            'trailing newline' => ["1.3\n", 'a trailing newline'],
            'control character' => ["1.\x7f3", 'a DEL character'],
            'not a string' => [13, 'an integer'],
        ];
    }

    /**
     * Given 64 characters, the API's limit; Then the value is kept.
     */
    public function testSixtyFourCharactersAreKept(): void
    {
        $fields = $this->metadata([], [$this->contributor(['theme_version' => str_repeat('9', 64)])])->fields();

        $this->assertSame(str_repeat('9', 64), $fields['theme_version']);
    }

    /**
     * Given a contributed field name that is not snake case; Then it is left out.
     */
    public function testAnOddFieldNameIsLeftOut(): void
    {
        $fields = $this->metadata([], [$this->contributor(['Theme Name' => 'Hyva', 'theme_name' => 'Hyva'])])->fields();

        $this->assertArrayNotHasKey('Theme Name', $fields);
        $this->assertSame('Hyva', $fields['theme_name']);
    }

    /**
     * Given a contributor that throws; Then the header is built without it.
     */
    public function testAContributorThatThrowsAddsNothing(): void
    {
        $broken = $this->createMock(ClientMetadataContributorInterface::class);
        $broken->method('getClientMetadata')->willThrowException(new RuntimeException('no composer'));

        $fields = $this->metadata([], [$broken, $this->contributor(['theme_name' => 'Hyva'])])->fields();

        $this->assertSame('Magento', $fields['plugin_name']);
        $this->assertSame('Hyva', $fields['theme_name']);
    }

    /**
     * Given a Magento version the API would refuse; Then there is no header,
     * because the platform fields are required, and the adapter falls back to
     * the query params.
     */
    public function testNoHeaderWithoutAUsablePlatformVersion(): void
    {
        $this->assertNull($this->metadata(['version' => ''])->value());
    }

    /**
     * Given no plugin version; Then the header is still sent without it.
     */
    public function testAMissingPluginVersionIsLeftOut(): void
    {
        $fields = $this->metadata(['pluginVersion' => null])->fields();

        $this->assertArrayNotHasKey('plugin_version', $fields);
        $this->assertSame('2.4.7-p3', $fields['platform_version']);
    }

    /**
     * Given contributed fields that push the header over the API's 1 KB
     * limit; Then they are dropped and the core header is sent.
     */
    public function testOversizeContributedFieldsAreDropped(): void
    {
        $many = [];
        for ($i = 0; $i < 20; $i++) {
            $many['field_' . $i] = str_repeat('x', 64);
        }

        $metadata = $this->metadata([], [$this->contributor($many)]);

        $this->assertLessThanOrEqual(1024, strlen((string)$metadata->value()));
        $this->assertArrayNotHasKey('field_0', $metadata->fields());
        $this->assertSame('Magento', $metadata->fields()['plugin_name']);
    }

    /**
     * Given a repository implementation without the reported-version method;
     * Then the plugin version comes from the interface's version instead.
     */
    public function testAnyRepositoryImplementationGivesAPluginVersion(): void
    {
        $configRepository = $this->createMock(ConfigRepository::class);
        $configRepository->method('getExtensionDBVersion')->willReturn('4.2.0');

        $fields = (new ClientMetadata($this->productMetadata('2.4.7-p3'), $configRepository))->fields();

        $this->assertSame('4.2.0', $fields['plugin_version']);
    }

    /**
     * Given a version lookup that throws; Then there is no header rather than
     * an exception, so the call still goes out, with the query params.
     */
    public function testAThrowingVersionLookupMeansNoHeader(): void
    {
        $productMetadata = $this->createMock(ProductMetadataInterface::class);
        $productMetadata->method('getVersion')->willThrowException(new RuntimeException('cache down'));

        $metadata = new ClientMetadata($productMetadata, $this->configRepository('4.2.0'));

        $this->assertNull($metadata->value());
        $this->assertSame([], $metadata->fields());
    }

    /**
     * Given a contributor that returns something other than an array; Then it
     * adds nothing and the others still count.
     */
    public function testAContributorReturningANonArrayAddsNothing(): void
    {
        $odd = new class {
            /** @return null */
            public function getClientMetadata()
            {
                return null;
            }
        };

        $fields = $this->metadata([], [$odd, $this->contributor(['theme_name' => 'Hyva'])])->fields();

        $this->assertSame('Hyva', $fields['theme_name']);
        $this->assertSame('Magento', $fields['plugin_name']);
    }

    /**
     * Given repeated calls; Then the header is built once.
     */
    public function testTheHeaderIsBuiltOnce(): void
    {
        $productMetadata = $this->productMetadata('2.4.7-p3');
        $productMetadata->expects($this->once())->method('getVersion');

        $metadata = new ClientMetadata($productMetadata, $this->configRepository('4.2.0+abc1234'));
        $metadata->value();
        $metadata->value();
    }

    /**
     * @param array{version?: string, pluginVersion?: string|null} $overrides
     * @param ClientMetadataContributorInterface[] $contributors
     */
    private function metadata(array $overrides = [], array $contributors = []): ClientMetadata
    {
        $pluginVersion = array_key_exists('pluginVersion', $overrides) ? $overrides['pluginVersion'] : '4.2.0+abc1234';

        return new ClientMetadata(
            $this->productMetadata($overrides['version'] ?? '2.4.7-p3'),
            $this->configRepository($pluginVersion),
            $contributors
        );
    }

    /**
     * @return ProductMetadataInterface&\PHPUnit\Framework\MockObject\MockObject
     */
    private function productMetadata(string $version)
    {
        $productMetadata = $this->createMock(ProductMetadataInterface::class);
        $productMetadata->method('getName')->willReturn('Magento');
        $productMetadata->method('getEdition')->willReturn('Community');
        $productMetadata->method('getVersion')->willReturn($version);
        return $productMetadata;
    }

    private function configRepository(?string $pluginVersion): ConfigRepository
    {
        $configRepository = $this->createMock(Repository::class);
        $configRepository->method('getReportedExtensionVersion')->willReturn($pluginVersion);
        return $configRepository;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function contributor(array $fields): ClientMetadataContributorInterface
    {
        $contributor = $this->createMock(ClientMetadataContributorInterface::class);
        $contributor->method('getClientMetadata')->willReturn($fields);
        return $contributor;
    }
}
