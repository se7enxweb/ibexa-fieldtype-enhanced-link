<?php

declare(strict_types=1);

namespace Netgen\IbexaFieldTypeEnhancedLink\FieldType;

use Ibexa\Contracts\Core\FieldType\GatewayBasedStorage;
use Ibexa\Contracts\Core\FieldType\StorageGatewayInterface;
use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Netgen\IbexaFieldTypeEnhancedLink\FieldType\UrlStorage\Gateway;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function in_array;

class UrlStorage extends GatewayBasedStorage
{
    /** What the form offers; an editor who sees one of these can remove it */
    private const array OFFERED_REL_ATTRIBUTES = ['noopener', 'noreferrer', 'noopener noreferrer'];

    /** @param \Netgen\IbexaFieldTypeEnhancedLink\FieldType\UrlStorage\Gateway $gateway */
    public function __construct(
        protected StorageGatewayInterface $gateway,
        protected ?LoggerInterface $logger = null,
    ) {
        parent::__construct($gateway);
        $this->logger ??= new NullLogger();
    }

    public function storeFieldData(VersionInfo $versionInfo, Field $field): bool
    {
        if ($this->keepLinkToMissingContent($versionInfo, $field)) {
            return true;
        }

        $hasRelAttribute = $this->keepRelAttribute($field);
        $url = (string) $field->value->externalData;

        if (empty($url)) {
            return $hasRelAttribute;
        }

        $map = $this->gateway->getUrlIdMap([$url]);
        $urlId = $map[$url] ?? $this->gateway->insertUrl($url);
        $this->gateway->linkUrl($urlId, $field->id, $versionInfo->versionNo);

        $this->gateway->unlinkUrl(
            $field->id,
            $versionInfo->versionNo,
            [$urlId],
        );

        $field->value->data['id'] = $urlId;

        if (isset($field->value->data['url'])) {
            $field->value->data['url'] = $url;
        }

        return true;
    }

    public function getFieldData(VersionInfo $versionInfo, Field $field): void
    {
        if ($field->value->data === null) {
            return;
        }

        $id = $field->value->data['id'] ?? null;
        $type = $field->value->data['type'] ?? null;

        if ($type !== Type::LINK_TYPE_EXTERNAL) {
            return;
        }

        // Exponential stores the URL itself, next to or in place of an ID, and reads it first
        $url = $field->value->data['url'] ?? null;

        if (!empty($url) || empty($id)) {
            $field->value->externalData = $url;

            return;
        }

        $map = $this->gateway->getIdUrlMap([$id]);

        if (!isset($map[$id])) {
            $this->logger->error("URL with ID '{$id}' not found");
        }

        $field->value->externalData = $map[$id] ?? null;
    }

    public function deleteFieldData(VersionInfo $versionInfo, array $fieldIds): void
    {
        foreach ($fieldIds as $fieldId) {
            $this->gateway->unlinkUrl($fieldId, $versionInfo->versionNo);
        }
    }

    public function hasFieldData(): bool
    {
        return true;
    }

    public function getIndexData(VersionInfo $versionInfo, Field $field, array $context): void {}

    /**
     * A link to content that does not exist is loaded as an empty value, so nobody saw it. In a database of
     * Exponential an empty value in the next version is no reason to delete it: Exponential still has it, and the
     * content can come back. Elsewhere, an emptied field stays empty.
     */
    private function keepLinkToMissingContent(VersionInfo $versionInfo, Field $field): bool
    {
        if (!$this->gateway instanceof Gateway || !empty($field->value->data) || !empty($field->value->externalData)) {
            return false;
        }

        $link = $this->gateway->getPreviousLinkToMissingContent((int) $field->id, (int) $versionInfo->versionNo);

        if ($link === null) {
            return false;
        }

        $field->value->data = $link;
        $field->value->sortKey = (string) $link['id'];

        return true;
    }

    /**
     * Exponential can store a rel attribute that the form does not offer, so an editor does not see it. Keeps it for
     * an unchanged target.
     */
    private function keepRelAttribute(Field $field): bool
    {
        $data = $field->value->data;

        if (!$this->gateway instanceof Gateway || empty($data['type']) || isset($data['rel_attribute'])) {
            return false;
        }

        foreach ($this->gateway->getStoredLinks((int) $field->id) as $link) {
            if (empty($link['rel_attribute']) || ($link['type'] ?? null) !== $data['type']) {
                continue;
            }

            $isSameTarget = $data['type'] === Type::LINK_TYPE_EXTERNAL
                ? ($link['url'] ?? null) === $field->value->externalData
                : ($link['id'] ?? null) === $data['id'];

            if ($isSameTarget && in_array($link['rel_attribute'], self::OFFERED_REL_ATTRIBUTES, true)) {
                return false;
            }

            if ($isSameTarget) {
                $field->value->data['rel_attribute'] = $link['rel_attribute'];

                return true;
            }
        }

        return false;
    }
}
