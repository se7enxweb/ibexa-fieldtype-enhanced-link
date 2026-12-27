<?php

declare(strict_types=1);

namespace Netgen\IbexaFieldTypeEnhancedLink\Tests\Unit\FieldType;

use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Contracts\Core\Persistence\Content\FieldValue;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Core\FieldType\Url\UrlStorage\Gateway;
use Netgen\IbexaFieldTypeEnhancedLink\FieldType\UrlStorage;
use PHPUnit\Framework\TestCase;

class UrlStorageTest extends TestCase
{
    /**
     * @dataProvider provideExternalLinks
     */
    public function testReadsUrlOfExternalLink(array $data, ?string $expectedUrl): void
    {
        $gateway = $this->createMock(Gateway::class);
        $gateway->method('getIdUrlMap')->with([12])->willReturn([12 => 'https://example.com/by-id']);
        $field = new Field(['value' => new FieldValue(['data' => $data])]);

        (new UrlStorage($gateway))->getFieldData(new VersionInfo(), $field, []);

        self::assertSame($expectedUrl, $field->value->externalData);
    }

    public static function provideExternalLinks(): iterable
    {
        yield 'by ID' => [['id' => 12, 'type' => 'external'], 'https://example.com/by-id'];
        yield 'by URL, as Exponential stores it' => [['url' => 'https://example.com/', 'type' => 'external'], 'https://example.com/'];
        yield 'without target' => [['type' => 'external'], null];
        yield 'internal' => [['id' => 12, 'type' => 'internal'], null];
        yield 'internal without target' => [['type' => 'internal'], null];
    }
}
