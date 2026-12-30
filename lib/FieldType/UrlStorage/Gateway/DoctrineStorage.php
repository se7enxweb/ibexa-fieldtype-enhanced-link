<?php

declare(strict_types=1);

namespace Netgen\IbexaFieldTypeEnhancedLink\FieldType\UrlStorage\Gateway;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ibexa\Core\Persistence\Legacy\URL\Gateway\DoctrineDatabase;
use Netgen\IbexaFieldTypeEnhancedLink\FieldType\Type;
use Netgen\IbexaFieldTypeEnhancedLink\FieldType\UrlStorage\Gateway;
use PDO;

use function is_array;
use function is_int;
use function json_decode;
use function md5;
use function time;

class DoctrineStorage extends Gateway
{
    public const URL_TABLE = DoctrineDatabase::URL_TABLE;
    public const URL_LINK_TABLE = DoctrineDatabase::URL_LINK_TABLE;

    protected Connection $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     * @throws \Doctrine\DBAL\Driver\Exception
     */
    public function getIdUrlMap(array $ids): array
    {
        $map = [];

        if (!empty($ids)) {
            $query = $this->connection->createQueryBuilder();
            $query
                ->select(
                    $this->connection->quoteIdentifier('id'),
                    $this->connection->quoteIdentifier('url'),
                )
                ->from(self::URL_TABLE)
                ->where('id IN (:ids)')
                ->setParameter(':ids', $ids, Connection::PARAM_INT_ARRAY);

            $statement = $query->execute();
            foreach ($statement->fetchAllAssociative() as $row) {
                $map[$row['id']] = $row['url'];
            }
        }

        return $map;
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     * @throws \Doctrine\DBAL\Driver\Exception
     */
    public function getUrlIdMap(array $urls): array
    {
        $map = [];

        if (!empty($urls)) {
            $query = $this->connection->createQueryBuilder();
            $query
                ->select(
                    $this->connection->quoteIdentifier('id'),
                    $this->connection->quoteIdentifier('url'),
                )
                ->from(self::URL_TABLE)
                ->where(
                    $query->expr()->in('url', ':urls'),
                )
                ->setParameter(':urls', $urls, Connection::PARAM_STR_ARRAY);

            $statement = $query->execute();

            foreach ($statement->fetchAllAssociative() as $row) {
                $map[$row['url']] = (int)$row['id'];
            }
        }

        return $map;
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     * @throws \Doctrine\DBAL\Driver\Exception
     */
    public function getStoredLinks(int $fieldId): array
    {
        $query = $this->connection->createQueryBuilder();
        $query
            ->select($this->connection->quoteIdentifier('data_text'))
            ->from('ezcontentobject_attribute')
            ->where($query->expr()->eq('id', ':id'))
            ->orderBy('version', 'DESC')
            ->setParameter(':id', $fieldId, ParameterType::INTEGER);

        $links = [];

        foreach ($query->execute()->fetchFirstColumn() as $dataText) {
            $link = json_decode((string) $dataText, true);

            if (is_array($link)) {
                $links[] = $link;
            }
        }

        return $links;
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     * @throws \Doctrine\DBAL\Driver\Exception
     */
    public function getPreviousLinkToMissingContent(int $fieldId, int $versionNo): ?array
    {
        $query = $this->connection->createQueryBuilder();
        $query
            ->select($this->connection->quoteIdentifier('data_text'))
            ->from('ezcontentobject_attribute')
            ->where($query->expr()->eq('id', ':id'), $query->expr()->lt('version', ':version'))
            ->orderBy('version', 'DESC')
            ->setMaxResults(1)
            ->setParameter(':id', $fieldId, ParameterType::INTEGER)
            ->setParameter(':version', $versionNo, ParameterType::INTEGER);

        $link = json_decode((string) $query->execute()->fetchOne(), true);

        if (!is_array($link) || ($link['type'] ?? null) !== Type::LINK_TYPE_INTERNAL || !is_int($link['id'] ?? null)) {
            return null;
        }

        $query = $this->connection->createQueryBuilder();
        $query
            ->select('id')
            ->from('ezcontentobject')
            ->where($query->expr()->eq('id', ':id'))
            ->setParameter(':id', $link['id'], ParameterType::INTEGER);

        if ($query->execute()->fetchOne() !== false || !$this->isDatabaseOfExponential()) {
            return null;
        }

        return $link;
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     */
    public function insertUrl(string $url): int
    {
        $time = time();

        $query = $this->connection->createQueryBuilder();

        $query
            ->insert($this->connection->quoteIdentifier(self::URL_TABLE))
            ->values(
                [
                    'created' => ':created',
                    'modified' => ':modified',
                    'original_url_md5' => ':original_url_md5',
                    'url' => ':url',
                ],
            )
            ->setParameter(':created', $time, PDO::PARAM_INT)
            ->setParameter(':modified', $time, PDO::PARAM_INT)
            ->setParameter(':original_url_md5', md5($url))
            ->setParameter(':url', $url)
        ;

        $query->execute();

        return (int) $this->connection->lastInsertId(
            $this->getSequenceName(self::URL_TABLE, 'id'),
        );
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     */
    public function linkUrl(int $urlId, int $fieldId, int $versionNo): void
    {
        if ($this->isUrlLinked($urlId, $fieldId, $versionNo)) {
            return;
        }

        $query = $this->connection->createQueryBuilder();

        $query
            ->insert($this->connection->quoteIdentifier(self::URL_LINK_TABLE))
            ->values(
                [
                    'contentobject_attribute_id' => ':contentobject_attribute_id',
                    'contentobject_attribute_version' => ':contentobject_attribute_version',
                    'url_id' => ':url_id',
                ],
            )
            ->setParameter(':contentobject_attribute_id', $fieldId, PDO::PARAM_INT)
            ->setParameter(':contentobject_attribute_version', $versionNo, PDO::PARAM_INT)
            ->setParameter(':url_id', $urlId, PDO::PARAM_INT)
        ;

        $query->execute();
    }

    /**
     * A version is stored several times while it is edited; a link it already has is not added again.
     *
     * @throws \Doctrine\DBAL\Exception
     * @throws \Doctrine\DBAL\Driver\Exception
     */
    private function isUrlLinked(int $urlId, int $fieldId, int $versionNo): bool
    {
        $query = $this->connection->createQueryBuilder();
        $query
            ->select('COUNT(*)')
            ->from($this->connection->quoteIdentifier(self::URL_LINK_TABLE))
            ->where($query->expr()->eq('contentobject_attribute_id', ':contentobject_attribute_id'))
            ->andWhere($query->expr()->eq('contentobject_attribute_version', ':contentobject_attribute_version'))
            ->andWhere($query->expr()->eq('url_id', ':url_id'))
            ->setParameter('contentobject_attribute_id', $fieldId, ParameterType::INTEGER)
            ->setParameter('contentobject_attribute_version', $versionNo, ParameterType::INTEGER)
            ->setParameter('url_id', $urlId, ParameterType::INTEGER);

        return (int) $query->execute()->fetchOne() > 0;
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     * @throws \Doctrine\DBAL\Driver\Exception
     */
    public function unlinkUrl(int $fieldId, int $versionNo, array $excludeUrlIds = []): void
    {
        $selectQuery = $this->connection->createQueryBuilder();
        $selectQuery
            ->select('link.url_id')
            ->from($this->connection->quoteIdentifier(self::URL_LINK_TABLE), 'link')
            ->where(
                $selectQuery->expr()->and(
                    $selectQuery->expr()->in(
                        'link.contentobject_attribute_id',
                        ':contentobject_attribute_id',
                    ),
                    $selectQuery->expr()->in(
                        'link.contentobject_attribute_version',
                        ':contentobject_attribute_version',
                    ),
                ),
            )
            ->setParameter(':contentobject_attribute_id', $fieldId, ParameterType::INTEGER)
            ->setParameter(':contentobject_attribute_version', $versionNo, ParameterType::INTEGER);

        $statement = $selectQuery->execute();
        $potentiallyOrphanedUrls = $statement->fetchFirstColumn();

        if (empty($potentiallyOrphanedUrls)) {
            return;
        }

        $deleteQuery = $this->connection->createQueryBuilder();
        $deleteQuery
            ->delete($this->connection->quoteIdentifier(self::URL_LINK_TABLE))
            ->where(
                $deleteQuery->expr()->and(
                    $deleteQuery->expr()->in(
                        'contentobject_attribute_id',
                        ':contentobject_attribute_id',
                    ),
                    $deleteQuery->expr()->in(
                        'contentobject_attribute_version',
                        ':contentobject_attribute_version',
                    ),
                ),
            )
            ->setParameter(':contentobject_attribute_id', $fieldId, ParameterType::INTEGER)
            ->setParameter(':contentobject_attribute_version', $versionNo, ParameterType::INTEGER);

        if (empty($excludeUrlIds) === false) {
            $deleteQuery
                ->andWhere(
                    $deleteQuery->expr()->notIn(
                        'url_id',
                        ':url_ids',
                    ),
                )
                ->setParameter('url_ids', $excludeUrlIds, Connection::PARAM_INT_ARRAY);
        }

        $deleteQuery->execute();

        $this->deleteOrphanedUrls($potentiallyOrphanedUrls);
    }

    /**
     * Delete potentially orphaned URLs.
     *
     * That could be avoided if the feature is implemented there.
     *
     * URL is orphaned if it is not linked to a content attribute through ezurl_object_link table. That is not known in
     * a database of Exponential: its fields can have the ID of a URL in their own data without a link, so there an
     * unused URL is kept.
     *
     * @param int[] $potentiallyOrphanedUrls
     *
     * @throws \Doctrine\DBAL\Exception
     * @throws \Doctrine\DBAL\Driver\Exception
     */
    private function deleteOrphanedUrls(array $potentiallyOrphanedUrls): void
    {
        $query = $this->connection->createQueryBuilder();
        $query
            ->select($this->connection->quoteIdentifier('url.id'))
            ->from($this->connection->quoteIdentifier(self::URL_TABLE), 'url')
            ->leftJoin(
                'url',
                $this->connection->quoteIdentifier(self::URL_LINK_TABLE),
                'link',
                'url.id = link.url_id',
            )
            ->where(
                $query->expr()->in(
                    'url.id',
                    ':url_ids',
                ),
            )
            ->andWhere($query->expr()->isNull('link.url_id'))
            ->setParameter('url_ids', $potentiallyOrphanedUrls, Connection::PARAM_INT_ARRAY)
        ;

        $statement = $query->execute();
        $ids = $statement->fetchFirstColumn();

        if (empty($ids) || $this->isDatabaseOfExponential()) {
            return;
        }

        $deleteQuery = $this->connection->createQueryBuilder();
        $deleteQuery
            ->delete($this->connection->quoteIdentifier(self::URL_TABLE))
            ->where($deleteQuery->expr()->in('id', ':ids'))
            ->setParameter(':ids', $ids, Connection::PARAM_STR_ARRAY)
        ;

        $deleteQuery->execute();
    }

    /**
     * Exponential records its version as "ezpublish-version", the platform records "ibexa-release"
     * ("ezplatform-release" before version 4). A database that was upgraded to the platform has both.
     *
     * @throws \Doctrine\DBAL\Exception
     */
    private function isDatabaseOfExponential(): bool
    {
        // A failed query would end the transaction on PostgreSQL
        if (!$this->connection->getSchemaManager()->tablesExist(['ezsite_data'])) {
            return false;
        }

        $names = $this->connection->fetchFirstColumn('SELECT name FROM ezsite_data');

        return in_array('ezpublish-version', $names, true)
            && array_intersect(['ibexa-release', 'ezplatform-release'], $names) === [];
    }
}
