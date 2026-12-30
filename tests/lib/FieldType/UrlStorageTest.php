<?php

declare(strict_types=1);

namespace Netgen\IbexaFieldTypeEnhancedLink\Tests\Unit\FieldType;

use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Contracts\Core\Persistence\Content\FieldValue;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Core\FieldType\Url\UrlStorage\Gateway;
use Netgen\IbexaFieldTypeEnhancedLink\FieldType\UrlStorage;
use Netgen\IbexaFieldTypeEnhancedLink\FieldType\UrlStorage\Gateway as LinkGateway;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UrlStorageTest extends TestCase
{
    #[DataProvider('provideExternalLinks')]
    public function testReadsUrlOfExternalLink(array $data, ?string $expectedUrl): void
    {
        $gateway = $this->createMock(Gateway::class);
        $gateway->method('getIdUrlMap')->with([12])->willReturn([12 => 'https://example.com/by-id']);
        $field = new Field(['value' => new FieldValue(['data' => $data])]);

        (new UrlStorage($gateway))->getFieldData(new VersionInfo(), $field, []);

        self::assertSame($expectedUrl, $field->value->externalData);
    }

    #[DataProvider('provideRelAttributes')]
    public function testKeepsRelAttributeOfUnchangedTarget(array $data, ?string $url, array $expectedData): void
    {
        $gateway = $this->createMock(LinkGateway::class);
        $gateway->method('getUrlIdMap')->willReturn([$url => 12]);
        $gateway->method('getStoredLinks')->with(5)->willReturn([
            ['type' => 'external', 'url' => 'https://example.com/', 'rel_attribute' => 'nofollow'],
            ['type' => 'internal', 'id' => 7, 'rel_attribute' => 'author'],
            ['type' => 'internal', 'id' => 9, 'rel_attribute' => 'noopener'],
        ]);
        $field = new Field(['id' => 5, 'value' => new FieldValue(['data' => $data, 'externalData' => $url])]);

        (new UrlStorage($gateway))->storeFieldData(new VersionInfo(['versionNo' => 2]), $field, []);

        self::assertSame($expectedData, $field->value->data);
    }

    public function testKeepsLinkToMissingContentInEmptyValue(): void
    {
        $link = ['type' => 'internal', 'id' => 409, 'label' => 'Jobs', 'suffix' => '#open'];
        $gateway = $this->createMock(LinkGateway::class);
        $gateway->method('getPreviousLinkToMissingContent')->with(5, 2)->willReturn($link);
        $field = new Field(['id' => 5, 'value' => new FieldValue(['data' => []])]);

        self::assertTrue((new UrlStorage($gateway))->storeFieldData(new VersionInfo(['versionNo' => 2]), $field, []));
        self::assertSame($link, $field->value->data);
        self::assertSame('409', $field->value->sortKey);
    }

    public function testDoesNotReplaceALinkByTheOneToMissingContent(): void
    {
        $gateway = $this->createMock(LinkGateway::class);
        $gateway->expects(self::never())->method('getPreviousLinkToMissingContent');
        $data = ['type' => 'internal', 'id' => 7];
        $field = new Field(['id' => 5, 'value' => new FieldValue(['data' => $data])]);

        (new UrlStorage($gateway))->storeFieldData(new VersionInfo(['versionNo' => 2]), $field, []);

        self::assertSame($data, $field->value->data);
    }

    public static function provideRelAttributes(): iterable
    {
        yield 'same URL' => [
            ['type' => 'external', 'id' => null],
            'https://example.com/',
            ['type' => 'external', 'id' => 12, 'rel_attribute' => 'nofollow'],
        ];
        yield 'other URL' => [['type' => 'external', 'id' => null], 'https://example.com/b', ['type' => 'external', 'id' => 12]];
        yield 'same content' => [['type' => 'internal', 'id' => 7], null, ['type' => 'internal', 'id' => 7, 'rel_attribute' => 'author']];
        yield 'other content' => [['type' => 'internal', 'id' => 8], null, ['type' => 'internal', 'id' => 8]];
        yield 'not offered by the form' => [
            ['type' => 'internal', 'id' => 7, 'rel_attribute' => null],
            null,
            ['type' => 'internal', 'id' => 7, 'rel_attribute' => 'author'],
        ];
        yield 'removed by an editor' => [
            ['type' => 'internal', 'id' => 9, 'rel_attribute' => null],
            null,
            ['type' => 'internal', 'id' => 9, 'rel_attribute' => null],
        ];
        yield 'empty' => [[], null, []];
    }

    public static function provideExternalLinks(): iterable
    {
        yield 'by ID' => [['id' => 12, 'type' => 'external'], 'https://example.com/by-id'];
        yield 'by URL, as Exponential stores it' => [['url' => 'https://example.com/', 'type' => 'external'], 'https://example.com/'];
        yield 'by URL before a stale ID' => [['id' => 12, 'url' => 'https://example.com/', 'type' => 'external'], 'https://example.com/'];
        yield 'without target' => [['type' => 'external'], null];
        yield 'internal' => [['id' => 12, 'type' => 'internal'], null];
        yield 'internal without target' => [['type' => 'internal'], null];
    }
}
