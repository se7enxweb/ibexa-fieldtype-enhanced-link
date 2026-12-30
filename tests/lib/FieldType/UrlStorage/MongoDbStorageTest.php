<?php

declare(strict_types=1);

namespace Netgen\IbexaFieldTypeEnhancedLink\Tests\Unit\FieldType\UrlStorage;

use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;
use Ibexa\DoctrineSchema\MongoDb\SchemaInstaller;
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

        self::assertSame([['id' => 3], ['id' => 1]], $this->gateway->getStoredLinks(5));
    }

    /**
     * The same cases as on SQL.
     */
    #[DataProviderExternal(DoctrineStorageTest::class, 'provideVersions')]
    public function testGetPreviousLinkToMissingContent(array $versions, ?array $expected): void
    {
        $this->storage->insertAll(ContentGateway::CONTENT_ITEM_TABLE, [['id' => 7, 'remote_id' => 'seven']]);
        $this->storeVersions($versions);

        self::assertSame($expected, $this->gateway->getPreviousLinkToMissingContent(5, 3));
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
