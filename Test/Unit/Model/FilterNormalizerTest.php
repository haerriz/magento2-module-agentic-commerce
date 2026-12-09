<?php

declare(strict_types=1);

namespace Haerriz\AgenticCommerce\Test\Unit\Model;

use Haerriz\AgenticCommerce\Model\AttributeMetadataService;
use Haerriz\AgenticCommerce\Model\FilterNormalizer;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class FilterNormalizerTest extends TestCase
{
    public function testNormalizesOptionLabelToValue(): void
    {
        $metadata = $this->createMock(AttributeMetadataService::class);
        $metadata->expects(self::once())->method('getByCode')->with('color', 1)->willReturn([
            'label' => 'Color', 'frontend_input' => 'select', 'is_filterable' => true,
            'is_filterable_in_search' => true, 'is_searchable' => true,
        ]);
        $metadata->expects(self::once())->method('resolveOption')->with('color', 'Black', 1)->willReturn('49');
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(1);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $subject = new FilterNormalizer($metadata, $stores);
        $result = $subject->normalize([['attribute' => 'color', 'condition' => 'eq', 'values' => ['Black']]]);
        self::assertSame('49', $result[0]['values'][0]);
    }

    public function testRejectsUnknownCustomAttribute(): void
    {
        $metadata = $this->createStub(AttributeMetadataService::class);
        $metadata->method('getByCode')->willReturn(null);
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(1);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $subject = new FilterNormalizer($metadata, $stores);
        self::assertSame([], $subject->normalize([['attribute' => 'evil_sql', 'values' => ['x']]]));
    }

    public function testPreservesExclusionsAndBothPriceBounds(): void
    {
        $metadata = $this->createMock(AttributeMetadataService::class);
        $metadata->expects(self::once())->method('getByCode')->with('finish', 1)->willReturn([
            'label' => 'Finish', 'frontend_input' => 'multiselect', 'is_filterable' => true,
            'is_filterable_in_search' => true, 'is_searchable' => true,
        ]);
        $metadata->expects(self::exactly(2))->method('resolveOption')->willReturnMap([
            ['finish', 'Black', 1, '11'],
            ['finish', 'Chrome', 1, '12'],
        ]);
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(1);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $subject = new FilterNormalizer($metadata, $stores);

        $result = $subject->normalize([
            ['attribute' => 'finish', 'condition' => 'nin', 'values' => ['Black', 'Chrome']],
            ['attribute' => 'price', 'condition' => 'from', 'values' => ['100']],
            ['attribute' => 'price', 'condition' => 'to', 'values' => ['500']],
        ]);

        self::assertSame(['nin', 'from', 'to'], array_column($result, 'condition'));
        self::assertSame([['11', '12'], ['100'], ['500']], array_column($result, 'values'));
    }
}
