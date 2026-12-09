<?php

declare(strict_types=1);

namespace Haerriz\AgenticCommerce\Test\Unit\Model;

use Haerriz\AgenticCommerce\Model\AttributeMetadataService;
use Haerriz\AgenticCommerce\Model\Config;
use Haerriz\AgenticCommerce\Model\FilterNormalizer;
use Haerriz\AgenticCommerce\Model\ProductPresenter;
use Haerriz\AgenticCommerce\Model\ProductSearchService;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\CatalogInventory\Helper\Stock;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ProductSearchServiceTest extends TestCase
{
    public function testEachQueryTermMatchesWithinTheStoreCatalog(): void
    {
        $collection = $this->createCollection(4, 2);
        $collection->expects(self::once())->method('addWebsiteFilter')->with([2]);
        $filters = [];
        $collection->method('addAttributeToFilter')->willReturnCallback(
            static function ($attribute, $condition = null) use (&$filters, $collection) {
                $filters[] = [$attribute, $condition];
                return $collection;
            }
        );
        $search = $this->createSearch($collection);

        $result = $search->search(['phrase' => 'aluminum measuring cups 50 ml', 'page_size' => 4, 'current_page' => 2]);

        self::assertSame(['visibility', ['in' => [3, 4]]], $filters[0]);
        self::assertSame(['status', ['eq' => Status::STATUS_ENABLED]], $filters[1]);
        $queryFilters = array_slice(array_column($filters, 0), 2);
        self::assertCount(4, $queryFilters);
        foreach ($queryFilters as $filter) {
            self::assertSame(['name', 'sku'], array_column($filter, 'attribute'));
            self::assertSame($filter[0]['regexp'], $filter[1]['regexp']);
        }
        $title = '50ml Aluminium Measuring Cup';
        foreach (array_column(array_column($queryFilters, 0), 'regexp') as $pattern) {
            self::assertSame(1, preg_match('/' . $pattern . '/iu', $title));
        }
        self::assertSame(0, preg_match('/' . $queryFilters[2][0]['regexp'] . '/iu', 'Cupboard'));
        self::assertSame(0, preg_match('/' . $queryFilters[3][0]['regexp'] . '/iu', '150ml cup'));
        self::assertSame(2, $result['page_info']['current_page']);
    }

    public function testWholeNumberDoesNotMatchPartOfADecimalMeasurement(): void
    {
        foreach (['5 inches', '5in'] as $phrase) {
            $collection = $this->createCollection();
            $pattern = '';
            $collection->method('addAttributeToFilter')->willReturnCallback(
                static function ($attribute) use (&$pattern, $collection) {
                    if (is_array($attribute)) {
                        $pattern = $attribute[0]['regexp'];
                    }
                    return $collection;
                }
            );

            $this->createSearch($collection)->search(['phrase' => $phrase]);

            self::assertSame(1, preg_match('/' . $pattern . '/iu', 'S-Hook 5-inch'));
            self::assertSame(0, preg_match('/' . $pattern . '/iu', 'S-Hook 2.5-inch'));
        }
    }

    public function testUnusablePhraseDoesNotBecomeAnUnfilteredCatalogRequest(): void
    {
        $phrases = ['please show me products !!!', str_repeat('a', 501)];
        $phrases[] = implode(' ', array_map(static fn(int $id): string => 'term' . $id, range(1, 25)));
        foreach ($phrases as $phrase) {
            $collection = $this->createCollection();
            $attributes = [];
            $collection->method('addAttributeToFilter')->willReturnCallback(
                static function ($attribute, $condition = null) use (&$attributes, $collection) {
                    $attributes[$attribute] = $condition;
                    return $collection;
                }
            );

            $this->createSearch($collection)->search(['phrase' => $phrase]);

            self::assertSame(['eq' => 0], $attributes['entity_id']);
        }
    }

    public function testMultiselectExclusionRejectsEachSelectedOption(): void
    {
        $collection = $this->createCollection();
        $conditions = [];
        $collection->method('addAttributeToFilter')->willReturnCallback(
            static function ($attribute, $condition = null, $join = 'inner') use (&$conditions, $collection) {
                if (is_array($attribute)) {
                    $conditions[] = [$attribute, $join];
                }
                return $collection;
            }
        );
        $search = $this->createSearch($collection, [
            ['attribute' => 'finish', 'condition' => 'nin', 'values' => ['11', '12'], 'label' => 'Finish'],
        ]);

        $search->search([]);

        self::assertSame([
            [[['attribute' => 'finish', 'nfinset' => '11'], ['attribute' => 'finish', 'null' => true]], 'left'],
            [[['attribute' => 'finish', 'nfinset' => '12'], ['attribute' => 'finish', 'null' => true]], 'left'],
        ], $conditions);
    }

    private function createCollection(int $pageSize = 8, int $currentPage = 1): Collection
    {
        $collection = $this->createMock(Collection::class);
        foreach (['addMinimalPrice', 'addFinalPrice', 'addTaxPercents', 'addUrlRewrite'] as $method) {
            $collection->method($method)->willReturnSelf();
        }
        $collection->expects(self::once())->method('setPageSize')->with($pageSize)->willReturnSelf();
        $collection->expects(self::once())->method('setCurPage')->with($currentPage)->willReturnSelf();
        $collection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $collection->method('getSize')->willReturn(0);
        return $collection;
    }

    private function createSearch(Collection $collection, array $filters = []): ProductSearchService
    {
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(1);
        $store->method('getWebsiteId')->willReturn(2);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $visibility = $this->createStub(Visibility::class);
        $visibility->method('getVisibleInSearchIds')->willReturn([3, 4]);
        $normalizer = $this->createStub(FilterNormalizer::class);
        $normalizer->method('normalize')->willReturn($filters);
        $metadata = $this->createStub(AttributeMetadataService::class);
        $metadata->method('getByCode')->willReturn(['frontend_input' => 'multiselect']);
        $metadata->method('getMetadata')->willReturn([]);
        $config = $this->createStub(Config::class);
        $config->method('getPageSize')->willReturn(8);

        return new ProductSearchService(
            $factory,
            $visibility,
            $stores,
            $normalizer,
            $metadata,
            $this->createStub(ProductPresenter::class),
            $config,
            $this->createStub(LoggerInterface::class),
            $this->createStub(Stock::class)
        );
    }
}
