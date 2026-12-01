<?php
/**
 * Copyright © Magmodules.eu. All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace TradeTracker\Connect\Test\Unit\Service\ProductData\AttributeCollector\Data;

use TradeTracker\Connect\Service\ProductData\AttributeCollector\Data\Price;
use Magento\Catalog\Helper\Data as CatalogHelper;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\CatalogRule\Model\ResourceModel\RuleFactory;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\Store;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A catalogue priced excluding tax publishes its prices including tax, and those have to be the
 * prices the store page shows, to the cent: Merchant Center disapproves an item whose feed price
 * differs from the landing page.
 *
 * Magento adds the tax as a rounded amount: 49.50 + 10.40 = 59.90. A factor per tax class does
 * not get there: 49.50 * 1.21 is 59.894999999999996 as a float, and PHP 8.4 dropped the
 * pre-rounding from round(), so that is 59.89. Rounded to two decimals, such a factor also applies
 * 5.5% as 6% and 13.5% as 14%, and read from a product of one cent it finds no tax at all. So the
 * collector asks Magento for every amount.
 *
 * The tax helper below works the way Magento's does for a catalogue excluding tax: the tax amount
 * on the price, rounded to the cent, added to the price.
 */
class PriceTaxTest extends TestCase
{
    /**
     * Tax class id => rate in percent.
     */
    private const RATES = [2 => 21.0, 3 => 9.0, 4 => 5.5, 5 => 13.5, 6 => 8.875, 7 => 0.0];

    /**
     * @return array<string, array{float, int, float}>
     */
    public static function storePrices(): array
    {
        return [
            'the reported product: 49.50 at 21%' => [49.50, 2, 59.90],
            '21% on a price that is exact' => [100.00, 2, 121.00],
            '9% rounding up' => [9.99, 3, 10.89],
            '5.5% applied as 5.5%, not 6%' => [100.00, 4, 105.50],
            '13.5% applied as 13.5%, not 14%' => [19.99, 5, 22.69],
            'a rate with three decimals' => [24.95, 6, 27.16],
            'a single cent' => [0.01, 2, 0.01],
            'no tax' => [49.50, 7, 49.50],
        ];
    }

    #[DataProvider('storePrices')]
    public function testEveryPriceIncludingTaxIsWhatTheStoreShows(float $price, int $taxClass, float $expected): void
    {
        $result = $this->collector([$this->product(1, $taxClass, $price, $price)])->execute([1], $this->store());

        self::assertSame($expected, $result[1]['price']);
        self::assertSame($expected, $result[1]['final_price']);
        self::assertSame($expected, $result[1]['min_price']);
        self::assertSame($expected, $result[1]['max_price']);
        self::assertSame($price, $result[1]['price_ex']);
        self::assertEqualsWithDelta(self::RATES[$taxClass], $result[1]['tax'], 0.000001);
    }

    public function testASalePriceIsTaxedTheSameWay(): void
    {
        $result = $this->collector([$this->product(1, 2, 59.95, 49.50)])->execute([1], $this->store());

        self::assertSame(72.54, $result[1]['price']);
        self::assertSame(59.90, $result[1]['final_price']);
        self::assertSame(59.90, $result[1]['sales_price']);
        self::assertSame(49.50, $result[1]['final_price_ex']);
    }

    /**
     * The collector does no tax arithmetic of its own: whatever Magento answers for an amount is
     * the price in the feed, asked including tax and for the store the feed is built for.
     */
    public function testTheFeedPublishesWhatMagentoAnswers(): void
    {
        $store = $this->store();
        $helper = $this->createMock(CatalogHelper::class);
        $helper->method('getTaxPrice')
            ->with(self::isInstanceOf(Product::class), self::isFloat(), true, null, null, null, $store)
            ->willReturnCallback(static fn ($product, $price) => $price === 49.50 ? 61.23 : $price);

        $result = $this->collector([$this->product(1, 2, 49.50, 49.50)], $helper)->execute([1], $store);

        self::assertSame(61.23, $result[1]['price']);
        self::assertSame(61.23, $result[1]['final_price']);
    }

    /**
     * Magento converts a price to the store currency and taxes the converted amount: 49.50 EUR is
     * 54.45 USD at 1.1, and 54.45 + 11.43 tax is 65.88.
     */
    public function testAStoreInAnotherCurrencyIsConvertedBeforeTheTax(): void
    {
        $result = $this->collector([$this->product(1, 2, 49.50, 49.50)])->execute([1], $this->store('USD', 1.1));

        self::assertSame(65.88, $result[1]['price']);
        self::assertSame(54.45, $result[1]['price_ex']);
        self::assertSame('USD', $result[1]['currency']);
        self::assertEqualsWithDelta(21.0, $result[1]['tax'], 0.000001);
    }

    /**
     * Each tax class keeps its own rate, and Magento is asked once per tax class and amount in a
     * batch: three amounts here, and the amount the percentage of each of the two classes is read
     * from.
     */
    public function testEachTaxClassKeepsItsOwnRateAndAnAmountIsAskedOnce(): void
    {
        $collector = $this->collector(
            [
                $this->product(1, 2, 49.50, 49.50),
                $this->product(2, 3, 49.50, 49.50),
                $this->product(3, 2, 9.99, 9.99),
                $this->product(4, 2, 49.50, 49.50),
            ],
            $this->catalogHelper(5)
        );

        $result = $collector->execute([1, 2, 3, 4], $this->store());

        self::assertSame(59.90, $result[1]['price']);
        self::assertSame(53.96, $result[2]['price']);
        self::assertSame(12.09, $result[3]['price']);
        self::assertSame(59.90, $result[4]['price']);
        self::assertEqualsWithDelta(9.0, $result[2]['tax'], 0.000001);
    }

    /**
     * A catalogue priced including tax at the rate the store shows: the helper hands the price
     * back as it is, and so does the feed.
     */
    public function testAPriceThatAlreadyIncludesTheTaxStaysAsItIs(): void
    {
        $helper = $this->createMock(CatalogHelper::class);
        $helper->method('getTaxPrice')->willReturnCallback(static fn ($product, $price) => $price);

        $result = $this->collector([$this->product(1, 2, 59.90, 59.90)], $helper)->execute([1], $this->store());

        self::assertSame(59.90, $result[1]['price']);
        self::assertEqualsWithDelta(0.0, $result[1]['tax'], 0.000001);
    }

    public function testAProductWithoutAPriceHasNoPriceIncludingTax(): void
    {
        $result = $this->collector([$this->product(1, 2, 0.0, 0.0)])->execute([1], $this->store());

        foreach (['price', 'final_price', 'sales_price', 'special_price', 'total_price'] as $field) {
            self::assertNull($result[1][$field], $field);
        }
    }

    /**
     * @param Product[] $products
     * @param CatalogHelper|null $helper a tax helper other than Magento's for a catalogue excluding tax
     */
    private function collector(array $products, ?CatalogHelper $helper = null): Price
    {
        $collector = (new ReflectionClass(Price::class))->newInstanceWithoutConstructor();

        $this->setPrivate($collector, 'collectionFactory', $this->collectionFactory($products));
        $this->setPrivate($collector, 'resourceRuleFactory', $this->ruleFactory());
        $this->setPrivate($collector, 'catalogHelper', $helper ?? $this->catalogHelper());
        $this->setPrivate($collector, 'localeDate', $this->createMock(TimezoneInterface::class));
        $this->setPrivate(
            $collector,
            'commonPriceModel',
            $this->getMockBuilder(\Magento\Catalog\Model\Product\CatalogPrice::class)
                ->disableOriginalConstructor()
                ->getMock()
        );

        return $collector;
    }

    /**
     * A simple product as the price index returns it.
     */
    private function product(int $id, int $taxClass, float $price, float $finalPrice): Product
    {
        $data = [
            'price' => $price,
            'final_price' => $finalPrice,
            'special_price' => null,
            'min_price' => $finalPrice,
            'max_price' => $finalPrice,
            'tax_class_id' => $taxClass,
        ];

        // getTaxClassId() is a magic getter: left unmocked, it reads tax_class_id through getData().
        $product = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getTypeId', 'getData', 'offsetGet'])
            ->getMock();
        $product->method('getId')->willReturn($id);
        $product->method('getTypeId')->willReturn('simple');
        $product->method('getData')->willReturnCallback(static fn (string $key) => $data[$key] ?? null);
        $product->method('offsetGet')->willReturnCallback(static fn (string $key) => $data[$key] ?? null);

        return $product;
    }

    /**
     * Magento's helper for a catalogue excluding tax: the tax amount rounded to the cent, then
     * the sum rounded once more.
     *
     * @param int|null $taxLookups how often it may be asked, when the test cares
     */
    private function catalogHelper(?int $taxLookups = null): CatalogHelper
    {
        $helper = $this->createMock(CatalogHelper::class);
        $helper->expects($taxLookups === null ? $this->any() : $this->exactly($taxLookups))
            ->method('getTaxPrice')
            ->willReturnCallback(static function ($product, $price) {
                $tax = round($price * (self::RATES[(int)$product->getTaxClassId()] / 100), 2);

                return round($price + $tax, 2);
            });

        return $helper;
    }

    private function ruleFactory(): RuleFactory
    {
        $rule = $this->getMockBuilder(\Magento\CatalogRule\Model\ResourceModel\Rule::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getRulePrice'])
            ->getMock();
        $rule->method('getRulePrice')->willReturn(false);

        $factory = $this->createMock(RuleFactory::class);
        $factory->method('create')->willReturn($rule);

        return $factory;
    }

    /**
     * @param Product[] $products
     */
    private function collectionFactory(array $products): CollectionFactory
    {
        $select = $this->createMock(\Magento\Framework\DB\Select::class);
        $select->method('joinLeft')->willReturnSelf();

        $collection = $this->getMockBuilder(ProductCollection::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'addFieldToSelect', 'addFieldToFilter', 'addStoreFilter',
                'setStoreId', 'getSelect', 'getTable', 'getIterator', 'getConnection', 'getProductEntityMetadata',
            ])
            ->getMock();
        foreach (['addFieldToSelect', 'addFieldToFilter', 'addStoreFilter', 'setStoreId'] as $method) {
            $collection->method($method)->willReturnSelf();
        }
        $collection->method('getSelect')->willReturn($select);
        $collection->method('getTable')->willReturnArgument(0);
        $collection->method('getIterator')->willReturn(new \ArrayIterator($products));

        $variantSelect = $this->createMock(\Magento\Framework\DB\Select::class);
        foreach (['from', 'join', 'where', 'group'] as $method) {
            $variantSelect->method($method)->willReturnSelf();
        }
        $connection = $this->createMock(\Magento\Framework\DB\Adapter\AdapterInterface::class);
        $connection->method('select')->willReturn($variantSelect);
        $connection->method('fetchPairs')->willReturn([]);
        $collection->method('getConnection')->willReturn($connection);
        $metadata = $this->createMock(\Magento\Framework\EntityManager\EntityMetadataInterface::class);
        $metadata->method('getLinkField')->willReturn('entity_id');
        $collection->method('getProductEntityMetadata')->willReturn($metadata);

        $factory = $this->createMock(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);

        return $factory;
    }

    /**
     * The exchange rate comes back from Magento's resource model as a numeric string.
     */
    private function store(string $currency = 'EUR', float $rate = 1.0): Store
    {
        $base = $this->createMock(\Magento\Directory\Model\Currency::class);
        $base->method('getRate')->willReturn((string)$rate);

        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(1);
        $store->method('getWebsiteId')->willReturn(1);
        $store->method('getDefaultCurrencyCode')->willReturn($currency);
        $store->method('getBaseCurrencyCode')->willReturn('EUR');
        $store->method('getBaseCurrency')->willReturn($base);

        return $store;
    }

    private function setPrivate(object $object, string $property, $value): void
    {
        (new ReflectionClass($object))->getProperty($property)->setValue($object, $value);
    }
}
