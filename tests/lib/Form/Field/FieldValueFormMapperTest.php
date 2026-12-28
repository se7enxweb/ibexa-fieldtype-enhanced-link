<?php

declare(strict_types=1);

namespace Netgen\IbexaFieldTypeEnhancedLink\Tests\Unit\Form\Field;

use Netgen\IbexaFieldTypeEnhancedLink\FieldType\Value;
use Netgen\IbexaFieldTypeEnhancedLinkBundle\Form\Field\FieldValueFormMapper;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class FieldValueFormMapperTest extends TestCase
{
    public function testSettingsOfTheDefinitionAreNotChanged(): void
    {
        $settings = ['selectionRoot' => 2, 'allowedTargetsInternal' => ['link']];

        self::assertSame($settings, $this->getSettings($settings, new Value(12, null, '_blank')));
    }

    public function testDefinitionWithoutSettingsOffersAllTargets(): void
    {
        $settings = $this->getSettings([], new Value());

        self::assertSame(['link', 'link_new_tab', 'embed', 'modal'], $settings['allowedTargetsInternal']);
        self::assertSame(['link', 'link_new_tab'], $settings['allowedTargetsExternal']);
    }

    public function testDefinitionWithoutSettingsOffersTheStoredTarget(): void
    {
        self::assertContains('_blank', $this->getSettings([], new Value(12, null, '_blank'))['allowedTargetsInternal']);
        self::assertContains('_blank', $this->getSettings([], new Value('https://example.com/', null, '_blank'))['allowedTargetsExternal']);
    }

    private function getSettings(array $settings, Value $value): array
    {
        $class = new ReflectionClass(FieldValueFormMapper::class);
        $method = $class->getMethod('getSettings');
        $method->setAccessible(true);

        return $method->invoke($class->newInstanceWithoutConstructor(), $settings, $value);
    }
}
