<?php

declare(strict_types=1);

namespace Netgen\IbexaFieldTypeEnhancedLinkBundle\Form\Field;

use Ibexa\ContentForms\FieldType\Mapper\AbstractRelationFormMapper;
use Ibexa\Contracts\ContentForms\Data\Content\FieldData;
use Netgen\IbexaFieldTypeEnhancedLink\FieldType\Type;
use Netgen\IbexaFieldTypeEnhancedLink\FieldType\Value;
use Symfony\Component\Form\FormInterface;

use function in_array;

class FieldValueFormMapper extends AbstractRelationFormMapper
{
    private const array DEFAULT_TARGETS_INTERNAL = [
        Type::TARGET_LINK,
        Type::TARGET_LINK_IN_NEW_TAB,
        Type::TARGET_EMBED,
        Type::TARGET_MODAL,
    ];

    private const array DEFAULT_TARGETS_EXTERNAL = [
        Type::TARGET_LINK,
        Type::TARGET_LINK_IN_NEW_TAB,
    ];

    public function mapFieldValueForm(FormInterface $fieldForm, FieldData $data): void
    {
        $fieldDefinition = $data->fieldDefinition;
        $formConfig = $fieldForm->getConfig();
        $fieldSettings = $this->getSettings((array) $fieldDefinition->getFieldSettings(), $data->value);

        $fieldForm->add(
            $formConfig->getFormFactory()->createBuilder()
                ->create(
                    'value',
                    FieldValueType::class,
                    [
                        'required' => $fieldDefinition->isRequired,
                        'label' => $fieldDefinition->getName(),
                        'default_location' => $this->loadDefaultLocationForSelection(
                            ($fieldSettings['selectionRoot'] ?? '') !== '' ? $fieldSettings['selectionRoot'] : null,
                            $fieldForm->getConfig()->getOption('location'),
                        ),
                        'root_default_location' => $fieldSettings['rootDefaultLocation'] ?? false,
                        'enable_suffix' => $fieldSettings['enableSuffix'] ?? false,
                        'enable_label_internal' => $fieldSettings['enableLabelInternal'] ?? true,
                        'enable_label_external' => $fieldSettings['enableLabelExternal'] ?? true,
                        'target_internal' => $fieldSettings['allowedTargetsInternal'] ?? [],
                        'target_external' => $fieldSettings['allowedTargetsExternal'] ?? [],
                    ],
                )
                ->setAutoInitialize(false)
                ->getForm(),
        );
    }

    /**
     * Exponential can have a definition without any settings, which allows every link. The form then offers the
     * targets of the field type, and the stored target if it is another one, so that saving does not change it.
     */
    private function getSettings(array $settings, mixed $value): array
    {
        if ($settings !== []) {
            return $settings;
        }

        $settings = [
            'enableSuffix' => true,
            'allowedTargetsInternal' => self::DEFAULT_TARGETS_INTERNAL,
            'allowedTargetsExternal' => self::DEFAULT_TARGETS_EXTERNAL,
        ];

        if ($value instanceof Value && $value->reference !== null && !empty($value->target)) {
            $key = $value->isTypeExternal() ? 'allowedTargetsExternal' : 'allowedTargetsInternal';

            if (!in_array($value->target, $settings[$key], true)) {
                $settings[$key][] = $value->target;
            }
        }

        return $settings;
    }
}
