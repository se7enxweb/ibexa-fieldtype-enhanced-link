<?php

declare(strict_types=1);

namespace Netgen\IbexaFieldTypeEnhancedLink\FieldType\UrlStorage\Gateway;

use Ibexa\Core\FieldType\Url\UrlStorage\Gateway\MongoDbStorage as CoreStorage;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;
use Netgen\IbexaFieldTypeEnhancedLink\FieldType\Type;
use Netgen\IbexaFieldTypeEnhancedLink\FieldType\UrlStorage\Gateway;

use function is_array;
use function is_int;
use function json_decode;

/**
 * The addresses and their links are the same as those of core's URL field, so core's storage keeps them.
 */
final class MongoDbStorage extends Gateway
{
    private readonly CoreStorage $urls;

    public function __construct(
        private readonly Storage $storage,
    ) {
        $this->urls = new CoreStorage($storage);
    }

    public function getIdUrlMap(array $ids): array
    {
        return $this->urls->getIdUrlMap($ids);
    }

    public function getUrlIdMap(array $urls): array
    {
        return $this->urls->getUrlIdMap($urls);
    }

    public function insertUrl(string $url): int
    {
        return $this->urls->insertUrl($url);
    }

    public function linkUrl(int $urlId, int $fieldId, int $versionNo): void
    {
        $this->urls->linkUrl($urlId, $fieldId, $versionNo);
    }

    public function unlinkUrl(int $fieldId, int $versionNo, array $excludeUrlIds = []): void
    {
        $this->urls->unlinkUrl($fieldId, $versionNo, $excludeUrlIds);
    }

    public function getStoredLinks(int $fieldId): array
    {
        $links = [];
        $rows = $this->storage->findColumns(
            ContentGateway::CONTENT_FIELD_TABLE,
            ['data_text'],
            ['id' => $fieldId],
            ['version' => -1],
        );

        foreach ($rows as $row) {
            $link = json_decode((string) $row['data_text'], true);

            if (is_array($link)) {
                $links[] = $link;
            }
        }

        // No common snapshot needed: whose database it is does not change with the links
        return $links === [] || !ExponentialDatabase::isUsedByStorage($this->storage) ? [] : $links;
    }

    public function getPreviousLinkToMissingContent(int $fieldId, int $versionNo): ?array
    {
        return $this->storage->readAtOnce(function () use ($fieldId, $versionNo): ?array {
            $row = $this->storage->findColumns(
                ContentGateway::CONTENT_FIELD_TABLE,
                ['data_text'],
                ['id' => $fieldId, 'version' => ['lt' => $versionNo]],
                ['version' => -1],
                1,
            )[0] ?? null;
            $link = json_decode((string) ($row['data_text'] ?? ''), true);

            if (!is_array($link) || ($link['type'] ?? null) !== Type::LINK_TYPE_INTERNAL || !is_int($link['id'] ?? null)) {
                return null;
            }

            if (
                $this->storage->count(ContentGateway::CONTENT_ITEM_TABLE, ['id' => $link['id']]) !== 0
                || !ExponentialDatabase::isUsedByStorage($this->storage)
            ) {
                return null;
            }

            return $link;
        });
    }
}
