<?php
/**
 * Copyright © Magmodules.eu. All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace TradeTracker\Connect\Test\Unit\Service\ProductData\AttributeCollector\Data;

use PHPUnit\Framework\Attributes\DataProvider;
use TradeTracker\Connect\Service\ProductData\AttributeCollector\Data\AttributeMapper;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Every attribute value is put on one line when it is read. The line breaks used to be removed
 * outright, which glued the words on either side together wherever the markup did not separate
 * them: a description in Page Builder's encoded "HTML Code" element reached the feed as
 * "Fits any frameShips assembled".
 */
class AttributeMapperLineBreakTest extends TestCase
{
    #[DataProvider('values')]
    public function testALineBreakBecomesOneSpace(string $value, string $expected): void
    {
        $mapper = (new ReflectionClass(AttributeMapper::class))->newInstanceWithoutConstructor();
        $flatten = new ReflectionMethod(AttributeMapper::class, 'flattenLineBreaks');

        self::assertSame($expected, $flatten->invoke($mapper, $value));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function values(): array
    {
        return [
            'unix' => ["frame\nShips", 'frame Ships'],
            'windows' => ["frame\r\nShips", 'frame Ships'],
            'old mac' => ["frame\rShips", 'frame Ships'],
            'blank lines and indentation collapse' => ["end. \n\n\t Next", 'end. Next'],
            'encoded markup' => [
                "&lt;li&gt;frame&lt;/li&gt;\n&lt;li&gt;Ships&lt;/li&gt;",
                '&lt;li&gt;frame&lt;/li&gt; &lt;li&gt;Ships&lt;/li&gt;',
            ],
            'a break at the end separates nothing' => ["Nike\n", 'Nike'],
            'a break at the start separates nothing' => ["\r\n Nike", 'Nike'],
            'no break is left alone' => ['Two  spaces', 'Two  spaces'],
        ];
    }
}
