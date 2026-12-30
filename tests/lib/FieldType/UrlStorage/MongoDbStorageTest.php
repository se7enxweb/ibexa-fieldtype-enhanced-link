<?php

declare(strict_types=1);

namespace Netgen\IbexaFieldTypeEnhancedLink\Tests\Unit\FieldType\UrlStorage;

use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Contracts\Core\Persistence\Content\FieldValue;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;
use Ibexa\DoctrineSchema\MongoDb\SchemaInstaller;
use Netgen\IbexaFieldTypeEnhancedLink\FieldType\Type;
use Netgen\IbexaFieldTypeEnhancedLink\FieldType\UrlStorage;
use Netgen\IbexaFieldTypeEnhancedLink\FieldType\UrlStorage\Gateway\DoctrineStorage;
use Netgen\IbexaFieldTypeEnhancedLink\FieldType\UrlStorage\Gateway\MongoDbStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;

use function getenv;
use function json_encode;

/**
 * Runs on the server in MONGODB_URL.
 */
#[CoversClass(MongoDbStorage::class)]
final class MongoDbStorageTest extends TestCase
{
    private Storage $storage;

    private MongoDbStorage $gateway;

    protected function setUp(): void
    {
        $url = (string) getenv('MONGODB_URL');

        if ($url === '') {
            self::markTestSkipped('The environment variable MONGODB_URL names no server');
        }

        $connection = new Connection(ConnectionSettings::fromUrl($url));
        $connection->runOutsideTransaction(['dropDatabase' => 1]);
        $definitions = new CollectionDefinitions();
        self::assertSame([], (new SchemaInstaller($connection, $definitions))->install());
        $this->storage = new Storage($connection, $definitions, new IdGenerator($connection), new ExponentialNames());
        $this->gateway = new MongoDbStorage($this->storage);
    }

    public function testUrlsAreStoredAndFound(): void
    {
        $id = $this->gateway->insertUrl('https://example.com/one');

        self::assertSame(['https://example.com/one' => $id], $this->gateway->getUrlIdMap(['https://example.com/one', '/two']));
        self::assertSame([$id => 'https://example.com/one'], $this->gateway->getIdUrlMap([$id, $id + 1]));
    }

    public function testLinkUrlAddsEachLinkOnce(): void
    {
        $this->gateway->linkUrl(12, 10, 1);
        $this->gateway->linkUrl(12, 10, 1);
        $this->gateway->linkUrl(13, 10, 1);
        $this->gateway->linkUrl(12, 10, 2);
        $this->gateway->linkUrl(12, 11, 1);

        self::assertSame(4, $this->storage->count(DoctrineStorage::URL_LINK_TABLE));
    }

    public function testUnlinkUrlRemovesUrlsWithoutLink(): void
    {
        $keptId = $this->gateway->insertUrl('/kept');
        $removedId = $this->gateway->insertUrl('/removed');
        $elsewhereId = $this->gateway->insertUrl('/elsewhere');

        foreach ([$keptId, $removedId, $elsewhereId] as $id) {
            $this->gateway->linkUrl($id, 10, 1);
        }

        $this->gateway->linkUrl($elsewhereId, 11, 1);
        $this->gateway->unlinkUrl(10, 1, [$keptId]);

        self::assertEqualsCanonicalizing(
            [$keptId, $elsewhereId],
            $this->storage->findColumn(DoctrineStorage::URL_LINK_TABLE, 'url_id'),
        );
        self::assertEqualsCanonicalizing(
            [$keptId, $elsewhereId],
            $this->storage->findColumn(DoctrineStorage::URL_TABLE, 'id'),
        );
    }

    public function testStoredLinksComeNewestFirst(): void
    {
        $this->storeVersions([1 => ['id' => 1], 3 => ['id' => 3], 2 => null]);
        self::assertSame([], $this->gateway->getStoredLinks(5));

        $this->storeSiteData('ezpublish-version', 'ezpublish-release');
        self::assertSame([['id' => 3], ['id' => 1]], $this->gateway->getStoredLinks(5));
    }

    /**
     * The same cases as on SQL.
     */
    #[DataProviderExternal(DoctrineStorageTest::class, 'provideDatabasesWithLinkToMissingContent')]
    public function testEmptiedFieldKeepsLinkToMissingContentInDatabaseOfExponentialOnly(?array $names, bool $isKept): void
    {
        $this->storeSiteData(...$names ?? []);
        $link = ['id' => 8, 'type' => Type::LINK_TYPE_INTERNAL];
        $this->storeVersions([1 => $link]);
        $field = new Field(['id' => 5, 'value' => new FieldValue(['data' => []])]);

        $isChanged = (new UrlStorage($this->gateway))->storeFieldData(new VersionInfo(['versionNo' => 2]), $field);

        self::assertSame($isKept, $isChanged);
        self::assertSame($isKept ? $link : [], $field->value->data);
    }

    /**
     * The same cases as on SQL.
     */
    #[DataProviderExternal(DoctrineStorageTest::class, 'provideDatabasesWithRelAttribute')]
    public function testClearedRelAttributeComesBackInDatabaseOfExponentialOnly(array $names, ?string $expected): void
    {
        $this->storeSiteData(...$names);
        $link = ['type' => Type::LINK_TYPE_INTERNAL, 'id' => 7, 'rel_attribute' => 'nofollow'];
        $this->storeVersions([1 => $link]);
        $field = new Field(['id' => 5, 'value' => new FieldValue(['data' => ['rel_attribute' => null] + $link])]);

        (new UrlStorage($this->gateway))->storeFieldData(new VersionInfo(['versionNo' => 2]), $field);

        self::assertSame($expected, $field->value->data['rel_attribute']);
    }

    public function testStoresANewUrl(): void
    {
        $id = $this->storeUrl('https://example.com/new', 1);

        self::assertGreaterThan(0, $id);
        self::assertSame([[$id, 10, 1]], $this->findLinks());
        $field = new Field(['id' => 10, 'value' => new FieldValue(['data' => ['id' => $id, 'type' => Type::LINK_TYPE_EXTERNAL]])]);
        (new UrlStorage($this->gateway))->getFieldData(new VersionInfo(['versionNo' => 1]), $field);
        self::assertSame('https://example.com/new', $field->value->externalData);
    }

    public function testLinksTheNextVersionToTheStoredUrl(): void
    {
        $id = $this->storeUrl('https://example.com/', 1);

        self::assertSame($id, $this->storeUrl('https://example.com/', 2));
        self::assertSame([[$id, 10, 1], [$id, 10, 2]], $this->findLinks());
        self::assertSame(1, $this->storage->count(DoctrineStorage::URL_TABLE));
    }

    public function testReplacesTheUrlOfAVersion(): void
    {
        $this->storeUrl('https://example.com/before', 1);
        $id = $this->storeUrl('https://example.com/after', 1);

        self::assertSame([[$id, 10, 1]], $this->findLinks());
        self::assertSame(['https://example.com/after'], $this->storage->findColumn(DoctrineStorage::URL_TABLE, 'url'));
    }

    /**
     * The same cases as on SQL.
     */
    #[DataProviderExternal(DoctrineStorageTest::class, 'provideVersions')]
    public function testGetPreviousLinkToMissingContent(array $versions, ?array $expected): void
    {
        $this->storeSiteData('ezpublish-version', 'ezpublish-release');
        $this->storage->insertAll(ContentGateway::CONTENT_ITEM_TABLE, [['id' => 7, 'remote_id' => 'seven']]);
        $this->storeVersions($versions);

        self::assertSame($expected, $this->gateway->getPreviousLinkToMissingContent(5, 3));
    }

    private function storeUrl(string $url, int $versionNo): int
    {
        $field = new Field([
            'id' => 10,
            'value' => new FieldValue(['data' => ['id' => null, 'type' => Type::LINK_TYPE_EXTERNAL], 'externalData' => $url]),
        ]);

        self::assertTrue((new UrlStorage($this->gateway))->storeFieldData(new VersionInfo(['versionNo' => $versionNo]), $field));

        return $field->value->data['id'];
    }

    /**
     * @return list<array{int, int, int}>
     */
    private function findLinks(): array
    {
        $links = [];
        $columns = ['url_id', 'contentobject_attribute_id', 'contentobject_attribute_version'];
        $order = ['contentobject_attribute_version' => 1, 'url_id' => 1];

        foreach ($this->storage->findColumns(DoctrineStorage::URL_LINK_TABLE, $columns, [], $order) as $row) {
            $links[] = [(int) $row['url_id'], (int) $row['contentobject_attribute_id'], (int) $row['contentobject_attribute_version']];
        }

        return $links;
    }

    private function storeSiteData(string ...$names): void
    {
        foreach ($names as $name) {
            $this->storage->insertAll('ibexa_site_data', [['name' => $name, 'value' => '1']]);
        }
    }

    private function storeVersions(array $versions): void
    {
        foreach ($versions as $versionNo => $data) {
            $this->storage->insertAll(ContentGateway::CONTENT_FIELD_TABLE, [[
                'id' => 5,
                'version' => $versionNo,
                'data_text' => $data === null ? null : json_encode($data),
            ]]);
        }
    }
}
