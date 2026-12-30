<?php

declare(strict_types=1);

namespace Netgen\IbexaFieldTypeEnhancedLink\Tests\Unit\FieldType\UrlStorage;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Contracts\Core\Persistence\Content\FieldValue;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;
use Netgen\IbexaFieldTypeEnhancedLink\FieldType\UrlStorage;
use Netgen\IbexaFieldTypeEnhancedLink\FieldType\UrlStorage\Gateway\DoctrineStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function class_exists;
use function getenv;
use function in_array;
use function json_encode;

/**
 * Runs on the database in DATABASE_URL, or on SQLite in memory.
 */
final class DoctrineStorageTest extends TestCase
{
    private const array MISSING = ['type' => 'internal', 'id' => 409, 'label' => 'Jobs'];

    private Connection $connection;

    protected function setUp(): void
    {
        $url = getenv('DATABASE_URL');
        $this->connection = DriverManager::getConnection($url ? (new DsnParser(['mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql']))->parse($url) : ['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TEMPORARY TABLE ibexa_content (id INTEGER)');
        $this->connection->executeStatement('CREATE TEMPORARY TABLE ibexa_content_field (id INTEGER, version INTEGER, data_text TEXT)');
        $this->connection->executeStatement('CREATE TEMPORARY TABLE ibexa_url_content_link (contentobject_attribute_id INTEGER, contentobject_attribute_version INTEGER, url_id INTEGER)');
        $this->connection->executeStatement('CREATE TEMPORARY TABLE ibexa_url (id INTEGER, url TEXT)');
        // Not temporary: these are not among the tables of a database
        $this->connection->executeStatement('DROP TABLE IF EXISTS ezsite_data');
        $this->connection->insert('ibexa_content', ['id' => 7]);
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DROP TABLE IF EXISTS ezsite_data');
        $this->connection->close();
    }

    public function testLinkUrlAddsEachLinkOnce(): void
    {
        $storage = new DoctrineStorage($this->connection);
        $storage->linkUrl(12, 10, 1);
        $storage->linkUrl(12, 10, 1);
        // another URL, another version and another field are links of their own
        $storage->linkUrl(13, 10, 1);
        $storage->linkUrl(12, 10, 2);
        $storage->linkUrl(12, 11, 1);

        self::assertEquals(
            [[12, 10, 1], [13, 10, 1], [12, 10, 2], [12, 11, 1]],
            $this->connection->fetchAllNumeric(
                'SELECT url_id, contentobject_attribute_id, contentobject_attribute_version FROM ibexa_url_content_link'
                . ' ORDER BY contentobject_attribute_id, contentobject_attribute_version, url_id',
            ),
        );
    }

    /**
     * @param string[]|null $names
     * @param int[] $expectedUrlIds
     */
    #[DataProvider('provideSiteData')]
    public function testUnlinkUrlKeepsUrlsInDatabaseOfExponential(?array $names, array $expectedUrlIds): void
    {
        if (in_array('ezpublish-version', $names ?? [], true) && !class_exists(ExponentialDatabase::class)) {
            self::markTestSkipped('This version of the core cannot use a database of Exponential.');
        }
        if ($names !== null) {
            $this->connection->executeStatement('CREATE TABLE ezsite_data (name VARCHAR(60), value TEXT)');
        }
        foreach ($names ?? [] as $name) {
            $this->connection->insert('ezsite_data', ['name' => $name, 'value' => '1']);
        }
        $storage = new DoctrineStorage($this->connection);
        foreach ([12, 13] as $urlId) {
            $this->connection->insert('ibexa_url', ['id' => $urlId, 'url' => '/' . $urlId]);
            $storage->linkUrl($urlId, 10, 1);
        }

        $storage->unlinkUrl(10, 1, [13]);

        self::assertEquals([13], $this->connection->fetchFirstColumn('SELECT url_id FROM ibexa_url_content_link'));
        self::assertEquals($expectedUrlIds, $this->connection->fetchFirstColumn('SELECT id FROM ibexa_url ORDER BY id'));
    }

    public static function provideSiteData(): iterable
    {
        yield 'Exponential' => [['ezpublish-version', 'ezpublish-release'], [12, 13]];
        yield 'platform' => [['ibexa-release'], [13]];
        yield 'platform, upgraded from Exponential' => [['ezpublish-version', 'ibexa-release'], [13]];
        yield 'unknown' => [null, [13]];
    }

    #[DataProvider('provideVersions')]
    public function testGetPreviousLinkToMissingContent(array $versions, ?array $expected): void
    {
        $this->createSiteData('ezpublish-version', 'ezpublish-release');
        foreach ($versions as $versionNo => $data) {
            $this->connection->insert('ibexa_content_field', [
                'id' => 5,
                'version' => $versionNo,
                'data_text' => $data === null ? null : json_encode($data),
            ]);
        }
        $this->connection->insert('ibexa_content_field', ['id' => 6, 'version' => 2, 'data_text' => json_encode(self::MISSING)]);

        self::assertSame($expected, (new DoctrineStorage($this->connection))->getPreviousLinkToMissingContent(5, 3));
    }

    public static function provideVersions(): iterable
    {
        $placeholder = ['type' => 'internal', 'id' => 0, 'label' => '#'];

        yield 'missing content' => [[1 => self::MISSING, 3 => null], self::MISSING];
        yield 'placeholder of Exponential' => [[2 => $placeholder, 3 => null], $placeholder];
        yield 'existing content' => [[2 => ['type' => 'internal', 'id' => 7], 3 => null], null];
        yield 'URL' => [[2 => ['type' => 'external', 'id' => 409], 3 => null], null];
        yield 'emptied since' => [[1 => self::MISSING, 2 => null, 3 => null], null];
        yield 'changed since' => [[1 => self::MISSING, 2 => ['type' => 'internal', 'id' => 7], 3 => null], null];
        yield 'later version only' => [[4 => self::MISSING], null];
        yield 'new field' => [[], null];
    }

    #[DataProvider('provideDatabasesWithLinkToMissingContent')]
    public function testEmptiedFieldKeepsLinkToMissingContentInDatabaseOfExponentialOnly(?array $names, bool $isKept): void
    {
        if ($names !== null) {
            $this->createSiteData(...$names);
        }
        $this->connection->insert('ibexa_content_field', ['id' => 5, 'version' => 1, 'data_text' => json_encode(self::MISSING)]);
        $field = new Field(['id' => 5, 'value' => new FieldValue(['data' => []])]);

        $isChanged = (new UrlStorage(new DoctrineStorage($this->connection)))->storeFieldData(new VersionInfo(['versionNo' => 2]), $field);

        self::assertSame($isKept, $isChanged);
        self::assertSame($isKept ? self::MISSING : [], $field->value->data);
    }

    public static function provideDatabasesWithLinkToMissingContent(): iterable
    {
        yield 'Exponential' => [['ezpublish-version', 'ezpublish-release'], true];
        yield 'platform' => [['ibexa-release'], false];
        yield 'platform, upgraded from Exponential' => [['ezpublish-version', 'ibexa-release'], false];
        yield 'without site data' => [null, false];
    }

    /**
     * @param string[] $names
     */
    #[DataProvider('provideDatabasesWithRelAttribute')]
    public function testClearedRelAttributeComesBackInDatabaseOfExponentialOnly(array $names, ?string $expected): void
    {
        $this->createSiteData(...$names);
        $link = ['type' => 'internal', 'id' => 7, 'rel_attribute' => 'nofollow'];
        $this->connection->insert('ibexa_content_field', ['id' => 5, 'version' => 1, 'data_text' => json_encode($link)]);
        $field = new Field(['id' => 5, 'value' => new FieldValue(['data' => ['rel_attribute' => null] + $link])]);

        (new UrlStorage(new DoctrineStorage($this->connection)))->storeFieldData(new VersionInfo(['versionNo' => 2]), $field);

        self::assertSame($expected, $field->value->data['rel_attribute']);
    }

    public static function provideDatabasesWithRelAttribute(): iterable
    {
        yield 'Exponential' => [['ezpublish-version', 'ezpublish-release'], 'nofollow'];
        yield 'platform' => [['ibexa-release'], null];
    }

    private function createSiteData(string ...$names): void
    {
        if (in_array('ezpublish-version', $names, true) && !class_exists(ExponentialDatabase::class)) {
            self::markTestSkipped('This version of the core cannot use a database of Exponential.');
        }
        $this->connection->executeStatement('CREATE TABLE ezsite_data (name VARCHAR(60), value TEXT)');
        foreach ($names as $name) {
            $this->connection->insert('ezsite_data', ['name' => $name, 'value' => '1']);
        }
    }
}
