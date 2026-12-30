<?php

declare(strict_types=1);

namespace Netgen\IbexaFieldTypeEnhancedLink\Tests\Unit\FieldType\UrlStorage;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Ibexa\Bundle\Core\IbexaCoreBundle;
use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Contracts\Core\Persistence\Content\FieldValue;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\DoctrineSchema\Importer\SchemaImporter;
use Netgen\IbexaFieldTypeEnhancedLink\FieldType\Type;
use Netgen\IbexaFieldTypeEnhancedLink\FieldType\UrlStorage;
use Netgen\IbexaFieldTypeEnhancedLink\FieldType\UrlStorage\Gateway\DoctrineStorage;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

use function array_reverse;
use function dirname;
use function getenv;
use function md5;

/**
 * Stores links to URLs in the tables of the core, on the database in DATABASE_URL or on SQLite in memory.
 */
final class StoredUrlTest extends TestCase
{
    private const array TABLES = ['ibexa_content_field', 'ibexa_url', 'ibexa_url_content_link'];

    private Connection $connection;

    /** @var string[] */
    private array $createdTables = [];

    protected function setUp(): void
    {
        $url = getenv('DATABASE_URL');
        $this->connection = DriverManager::getConnection(
            $url
                ? (new DsnParser(['mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql']))->parse($url)
                : ['driver' => 'pdo_sqlite', 'memory' => true],
        );

        $core = dirname((string) (new ReflectionClass(IbexaCoreBundle::class))->getFileName());
        $schema = (new SchemaImporter())->importFromFile($core . '/Resources/config/storage/legacy/schema.yaml');

        // Fails where a table exists, so that the tables of a site are never touched
        foreach (self::TABLES as $table) {
            $this->connection->createSchemaManager()->createTable($schema->getTable($table));
            $this->createdTables[] = $table;
        }
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->createdTables) as $table) {
            $this->connection->executeStatement('DROP TABLE ' . $table);
        }
        $this->connection->close();
    }

    public function testStoresANewUrl(): void
    {
        $id = $this->store('https://example.com/new', 1);

        self::assertGreaterThan(0, $id);
        $row = $this->connection->fetchAssociative('SELECT * FROM ibexa_url WHERE id = ' . $id);
        self::assertIsArray($row);
        self::assertSame('https://example.com/new', $row['url']);
        self::assertSame(md5('https://example.com/new'), $row['original_url_md5']);
        self::assertGreaterThan(0, (int) $row['created']);
        self::assertSame((int) $row['created'], (int) $row['modified']);
        self::assertEquals([[$id, 10, 1]], $this->fetchLinks());

        $field = new Field(['id' => 10, 'value' => new FieldValue(['data' => ['id' => $id, 'type' => Type::LINK_TYPE_EXTERNAL]])]);
        $this->createStorage()->getFieldData(new VersionInfo(['versionNo' => 1]), $field);
        self::assertSame('https://example.com/new', $field->value->externalData);
    }

    public function testLinksTheNextVersionToTheStoredUrl(): void
    {
        $id = $this->store('https://example.com/', 1);

        self::assertSame($id, $this->store('https://example.com/', 2));
        self::assertEquals([[$id, 10, 1], [$id, 10, 2]], $this->fetchLinks());
        self::assertEquals(1, $this->connection->fetchOne('SELECT COUNT(*) FROM ibexa_url'));
    }

    public function testReplacesTheUrlOfAVersion(): void
    {
        $this->store('https://example.com/before', 1);
        $id = $this->store('https://example.com/after', 1);

        self::assertEquals([[$id, 10, 1]], $this->fetchLinks());
        self::assertEquals(['https://example.com/after'], $this->connection->fetchFirstColumn('SELECT url FROM ibexa_url'));
    }

    private function store(string $url, int $versionNo): int
    {
        $field = new Field([
            'id' => 10,
            'value' => new FieldValue(['data' => ['id' => null, 'type' => Type::LINK_TYPE_EXTERNAL], 'externalData' => $url]),
        ]);

        self::assertTrue($this->createStorage()->storeFieldData(new VersionInfo(['versionNo' => $versionNo]), $field));

        return $field->value->data['id'];
    }

    private function createStorage(): UrlStorage
    {
        return new UrlStorage(new DoctrineStorage($this->connection));
    }

    /**
     * @return list<list<mixed>>
     */
    private function fetchLinks(): array
    {
        return $this->connection->fetchAllNumeric(
            'SELECT url_id, contentobject_attribute_id, contentobject_attribute_version FROM ibexa_url_content_link'
            . ' ORDER BY contentobject_attribute_version, url_id',
        );
    }
}
