<?php

declare(strict_types=1);

namespace Netgen\IbexaFieldTypeEnhancedLink\Persistence\Legacy;

use Ibexa\Contracts\Core\Persistence\Content\FieldValue;
use Ibexa\Contracts\Core\Persistence\Content\Type\FieldDefinition;
use Ibexa\Core\Persistence\Legacy\Content\FieldValue\Converter;
use Ibexa\Core\Persistence\Legacy\Content\StorageFieldDefinition;
use Ibexa\Core\Persistence\Legacy\Content\StorageFieldValue;
use Netgen\IbexaFieldTypeEnhancedLink\FieldType\Type;

use function array_key_exists;
use function json_decode;
use function json_encode;
use function str_replace;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;

class FieldValueConverter implements Converter
{
    /**
     * The defaults of the settings schema of the field type.
     */
    private const DEFAULT_SETTINGS = [
        'selectionMethod' => Type::SELECTION_BROWSE,
        'selectionRoot' => null,
        'rootDefaultLocation' => false,
        'selectionContentTypes' => [],
        'allowedLinkType' => Type::LINK_TYPE_ALL,
        'allowedTargetsInternal' => [
            Type::TARGET_LINK,
            Type::TARGET_LINK_IN_NEW_TAB,
            Type::TARGET_EMBED,
            Type::TARGET_MODAL,
        ],
        'allowedTargetsExternal' => [
            Type::TARGET_LINK,
            Type::TARGET_LINK_IN_NEW_TAB,
        ],
        'enableSuffix' => true,
        'enableLabelInternal' => true,
        'enableLabelExternal' => true,
    ];

    /**
     * @throws \JsonException
     */
    public function toStorageValue(FieldValue $value, StorageFieldValue $storageFieldValue): void
    {
        // A link of Exponential can have the URL in place of an ID, and a placeholder the ID 0
        if (!isset($value->data['id']) && empty($value->data['url'])) {
            $storageFieldValue->dataText = null;
        } else {
            $storageFieldValue->dataText = json_encode($value->data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        }

        $storageFieldValue->sortKeyString = (string) $value->sortKey;
    }

    /**
     * @throws \JsonException
     */
    public function toFieldValue(StorageFieldValue $value, FieldValue $fieldValue): void
    {
        // Exponential can hold a serialized empty array for an empty link
        if ($value->dataText && $value->dataText !== 'a:0:{}') {
            $fieldValue->data = $this->decode($value->dataText);
        } else {
            $fieldValue->data = null;
        }

        $fieldValue->sortKey = $value->sortKeyString;
    }

    /**
     * @throws \JsonException
     */
    public function toStorageFieldDefinition(FieldDefinition $fieldDef, StorageFieldDefinition $storageDef): void
    {
        $storageDef->dataText5 = json_encode($fieldDef->fieldTypeConstraints->fieldSettings, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    }

    /**
     * Converts field definition data in $storageDef into $fieldDef.
     *
     * @throws \JsonException
     */
    public function toFieldDefinition(StorageFieldDefinition $storageDef, FieldDefinition $fieldDef): void
    {
        if (empty($storageDef->dataText5)) {
            // Exponential can have a definition without any settings
            $constraints = $fieldDef->fieldTypeConstraints;
            $constraints->fieldSettings = (array) $constraints->fieldSettings + self::DEFAULT_SETTINGS;

            return;
        }

        $settingsData = $this->decode($storageDef->dataText5);
        $fieldSettings = &$fieldDef->fieldTypeConstraints->fieldSettings;

        if (array_key_exists('selectionMethod', $settingsData)) {
            $fieldSettings['selectionMethod'] = $settingsData['selectionMethod'];
        }

        if (array_key_exists('selectionRoot', $settingsData)) {
            $fieldSettings['selectionRoot'] = $settingsData['selectionRoot'];
        }

        if (array_key_exists('rootDefaultLocation', $settingsData)) {
            $fieldSettings['rootDefaultLocation'] = $settingsData['rootDefaultLocation'];
        }

        if (array_key_exists('selectionContentTypes', $settingsData)) {
            $fieldSettings['selectionContentTypes'] = $settingsData['selectionContentTypes'];
        }

        if (array_key_exists('allowedTargetsInternal', $settingsData)) {
            $fieldSettings['allowedTargetsInternal'] = $settingsData['allowedTargetsInternal'];
        }

        if (array_key_exists('allowedTargetsExternal', $settingsData)) {
            $fieldSettings['allowedTargetsExternal'] = $settingsData['allowedTargetsExternal'];
        }

        if (array_key_exists('allowedLinkType', $settingsData)) {
            $fieldSettings['allowedLinkType'] = $settingsData['allowedLinkType'];
        }

        if (array_key_exists('enableSuffix', $settingsData)) {
            $fieldSettings['enableSuffix'] = $settingsData['enableSuffix'];
        }

        if (array_key_exists('enableLabelInternal', $settingsData)) {
            $fieldSettings['enableLabelInternal'] = $settingsData['enableLabelInternal'];
        }

        if (array_key_exists('enableLabelExternal', $settingsData)) {
            $fieldSettings['enableLabelExternal'] = $settingsData['enableLabelExternal'];
        }
    }

    public function getIndexColumn(): string
    {
        return 'sort_key_string';
    }

    /**
     * The content types of an Exponential installation can hold JSON with line breaks stored as a backslash and an "n".
     *
     * @throws \JsonException
     */
    private function decode(string $json): array
    {
        $data = json_decode($json, true) ?? json_decode(str_replace('\\n', "\n", $json), true, 512, JSON_THROW_ON_ERROR);

        return (array) $data;
    }
}
