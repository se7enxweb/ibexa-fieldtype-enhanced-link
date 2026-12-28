<?php

declare(strict_types=1);

namespace Netgen\IbexaFieldTypeEnhancedLink\Tests\Unit\FieldType\UrlStorage;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Netgen\IbexaFieldTypeEnhancedLink\FieldType\UrlStorage\Gateway\DoctrineStorage;
use PHPUnit\Framework\TestCase;

use function getenv;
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
        $this->connection->insert('ibexa_content', ['id' => 7]);
    }

    protected function tearDown(): void
    {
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
     * @dataProvider provideVersions
     */
    public function testGetPreviousLinkToMissingContent(array $versions, ?array $expected): void
    {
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
}
