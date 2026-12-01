<?php
/**
 * Copyright © Magmodules.eu. All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace TradeTracker\Connect\Service\ProductData;

use Magento\Framework\Filter\FilterManager;

/**
 * Handles post-processing actions, description cleanup, UTM codes and shipping prices for product feed data.
 */
class ActionProcessor
{
    public function __construct(
        private readonly FilterManager $filterManager
    ) {
    }

    /**
     * Process an individual action for a data row key.
     *
     * @param array &$dataRow
     * @param string $key
     * @param mixed $action
     * @param array $productData
     * @return void
     */
    public function processAction(array &$dataRow, string $key, $action, array $productData): void
    {
        if (is_string($action) && isset($dataRow[$key]) && $dataRow[$key] !== '') {
            $dataRow[$key] = $this->applyAction($dataRow[$key], $action);
        } elseif (is_array($action) && isset($action['multi'])) {
            $this->processMultiAction($dataRow, $key, $action['multi'], $productData);
        } elseif (is_array($action) && isset($action['conditional'])) {
            $this->processConditionalAction($dataRow, $key, $action, $productData);
        }
    }

    /**
     * Applies a post-processing action to a value.
     *
     * @param mixed $value
     * @param string $action
     * @return mixed
     */
    private function applyAction($value, string $action)
    {
        if (strpos($action, 'currency_') === 0) {
            return number_format((float)$value, 2) . ' ' . explode('_', $action)[1];
        } elseif ($action === 'weight_g_to_kg') {
            return number_format((float)$value / 1000, 2) . ' kg';
        } elseif ($action === 'weight_oz_to_lb') {
            return number_format((float)$value / 16, 2) . ' lb';
        } elseif (strpos($action, 'weight_') === 0) {
            return number_format((float)$value, 2) . ' ' . explode('_', $action)[1];
        } elseif ($action === 'remove_tags') {
            return $this->cleanupDescription((string)$value);
        } elseif ($action === 'round') {
            return round((float)$value);
        } elseif ($action === 'number') {
            return number_format((float)$value, 2);
        } else {
            return $value;
        }
    }

    /**
     * Process a 'multi' action for a data row key.
     *
     * @param array &$dataRow
     * @param string $key
     * @param array $attributes
     * @param array $productData
     * @return void
     */
    private function processMultiAction(array &$dataRow, string $key, array $attributes, array $productData): void
    {
        foreach ($attributes as $attribute) {
            if (!empty($productData[$attribute])) {
                $dataRow[$key] = $productData[$attribute];
                break;
            }
        }
    }

    /**
     * Process a 'conditional' action for a data row key.
     *
     * @param array &$dataRow
     * @param string $key
     * @param array $action
     * @param array $productData
     * @return void
     */
    private function processConditionalAction(array &$dataRow, string $key, array $action, array $productData): void
    {
        $conditions = $action['conditional'] ?? [];
        $attributes = $action['conditional_attributes'] ?? [];

        $values = array_map(
            fn($attribute) => $productData[$attribute] ?? null,
            array_combine(
                array_map(fn($attr) => "{{{$attr}}}", $attributes),
                $attributes
            )
        );

        $dataIf = $dataElse = null;
        foreach ($conditions as $condition) {
            [$placeholder, $result] = explode(':', $condition) + [null, null];

            // A condition without a colon leaves the placeholder null, and $values[null] is a
            // fatal on PHP 8.5. An empty placeholder has nothing to match on either, so both
            // are skipped.
            if ($placeholder === null || $placeholder === '') {
                continue;
            }

            if ($placeholder === '*') {
                $dataElse = $result;
            } elseif (!empty($values[$placeholder])) {
                $dataIf = $result;
            }
        }

        $dataIf = $this->replacePlaceholders($dataIf, $values);
        $dataElse = $this->replacePlaceholders($dataElse, $values);

        $dataRow[$key] = $dataIf ?: $dataElse;
    }

    /**
     * Replace placeholders in a string with their corresponding values.
     *
     * @param string|null $string
     * @param array $values
     * @return string|null
     */
    private function replacePlaceholders(?string $string, array $values): ?string
    {
        if ($string === null) {
            return null;
        }

        foreach ($values as $placeholder => $value) {
            $string = str_replace($placeholder, (string)$value, $string);
        }

        return $string;
    }

    /**
     * Cleans up product description by removing unwanted HTML and formatting content for export.
     *
     * @param string $data Raw HTML product description.
     * @return string Cleaned plain-text description.
     */
    public function cleanupDescription(string $data): string
    {
        // Page Builder's "HTML Code" element stores its markup encoded (&lt;li&gt;) and decodes it
        // only on the storefront. Left encoded, none of the block boundaries below matched, and
        // removeTags() decoded and stripped the tags in one go: a description in that element
        // came out as "Fits any frameShips assembled". Only what has the shape of a tag is
        // decoded here; a "5 &lt; 6" in the text stays text.
        $data = preg_replace('/&lt;(\/?[a-z][a-z0-9]*(?:\s[^<>]*?)?\/?)&gt;/i', '<$1>', $data) ?? $data;

        // The line break belongs on the opening tag: a list item is often left unclosed (the Luma
        // sample data writes <ul><li>a<li>b</ul>), and hanging the break on </li> glued those into
        // "sand fill.- Two handles.- 15 lbs.".
        $data = preg_replace('/<li[^>]*>/i', PHP_EOL . '- ', $data) ?? $data;
        $data = preg_replace('/<\/li>/i', '', $data) ?? $data;
        $data = preg_replace('/<\/p>/i', PHP_EOL . PHP_EOL, $data) ?? $data;
        // Every other block boundary becomes a line break too. A paragraph that is never closed,
        // a <br>, a list opening after a sentence or a heading used to be removed without a
        // trace, which glued "...to go.- Dual top handles" together.
        $data = preg_replace('/<(?:br|p|ul|ol|h[1-6])\b[^>]*\/?>|<\/(?:div|ul|ol|h[1-6])>/i', PHP_EOL, $data) ?? $data;

        $data = preg_replace('/{{.*?}}/', '', $data) ?? $data;

        // An encoded <style> block was decoded above, so this one pattern covers both.
        $data = preg_replace('/<style\b[^>]*>.*?<\/style>/is', '', $data) ?? $data;

        $data = $this->filterManager->removeTags($data);

        // removeTags() decodes with htmlspecialchars_decode(), which covers only the five special
        // characters, so named entities such as &ldquo; reached the feed verbatim. Decode the rest,
        // twice at most: a double-encoded source (&amp;ldquo;) needs a second pass, and anything
        // that still changes after that would loop.
        for ($pass = 0; $pass < 2; $pass++) {
            $decoded = $this->decodeEntities($data);
            if ($decoded === $data) {
                break;
            }
            $data = $decoded;
        }

        // Decoding can turn an encoded tag back into a real one, and this field is plain text.
        $data = strip_tags($data);

        // A closed list item leaves the source's own newline in front of the next bullet.
        $data = preg_replace('/(?:' . PHP_EOL . '[ \t]*){2,}- /', PHP_EOL . '- ', $data) ?? $data;
        $data = preg_replace('/[ \t]+(?=' . PHP_EOL . ')/', '', $data) ?? $data;
        // A source line break arrives here as a space. After a block boundary it would open the
        // next line: "one<br>\ntwo" came out as "one\n two".
        $data = preg_replace('/(?<=' . PHP_EOL . ')[ \t]+/', '', $data) ?? $data;
        $data = preg_replace('/(?:' . PHP_EOL . '){3,}/', PHP_EOL . PHP_EOL, $data) ?? $data;
        return trim($data, PHP_EOL);
    }

    /**
     * Decode HTML entities in text.
     *
     * Magento discourages html_entity_decode() and names no replacement, and its own annotation is
     * ignored by the sniffer the pipeline runs, so the decoding is done by parsing instead.
     * get_html_translation_table() is not an option: it holds one entity per character - the HTML5
     * preferred name - so a flipped table knows &rdquo; but not &ldquo;, which is the very
     * asymmetry this method exists to fix.
     *
     * Any < or > still here is text and not markup, because removeTags() has already run and left
     * what it did not recognise as a tag. They are encoded before parsing so libxml cannot read
     * "5 < 6" as an element and drop the rest of the sentence; it decodes them back itself.
     *
     * Verified against html_entity_decode(ENT_QUOTES | ENT_HTML5) over named, numeric, hex,
     * double-encoded, bare-ampersand and bare-angle-bracket input: identical in every case.
     *
     * @param string $data
     * @return string
     */
    private function decodeEntities(string $data): string
    {
        if (!str_contains($data, '&')) {
            return $data;
        }

        $protected = str_replace(['<', '>'], ['&lt;', '&gt;'], $data);

        $document = new \DOMDocument();
        $previousErrorState = libxml_use_internal_errors(true);
        $document->loadHTML(
            '<?xml encoding="UTF-8"?><html><body><div>' . $protected . '</div></body></html>',
            LIBXML_NOERROR | LIBXML_NOWARNING
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrorState);

        return $document->textContent;
    }

    /**
     * Writes the weight the way the specification names it, next to the shipping_weight the feed
     * has always carried: "weight" as a decimal string and "item_weight_unit" as g, kg, oz or lb.
     *
     * @param array &$dataRow
     * @return void
     */
    public function addWeightFields(array &$dataRow): void
    {
        if (!isset($dataRow['shipping_weight'])
            || !preg_match('/^([0-9]+(?:\.[0-9]+)?) (g|kg|oz|lb)$/', (string)$dataRow['shipping_weight'], $match)
        ) {
            return;
        }

        $dataRow['weight'] = $match[1];
        $dataRow['item_weight_unit'] = $match[2];
    }

    /**
     * Writes the URL fields the way the specification names them, next to the ones the feed has
     * always carried: "url" beside "link", "image_url" beside "image_link", and
     * "additional_image_urls" beside "additional_image_link".
     *
     * Added rather than renamed, like the weight fields above, so a merchant already mapping the
     * old names keeps a working feed.
     *
     * @param array &$dataRow
     * @return void
     */
    public function addUrlFields(array &$dataRow): void
    {
        $aliases = [
            'link' => 'url',
            'image_link' => 'image_url',
            'additional_image_link' => 'additional_image_urls',
        ];

        foreach ($aliases as $existing => $specName) {
            if (isset($dataRow[$existing]) && $dataRow[$existing] !== '' && !isset($dataRow[$specName])) {
                $dataRow[$specName] = $dataRow[$existing];
            }
        }
    }

    /**
     * Appends a UTM code to the product URL, preserving any fragment identifier.
     *
     * @param array &$dataRow
     * @param string $utmCode
     * @return void
     */
    public function appendUtmCodeToProductUrl(array &$dataRow, string $utmCode): void
    {
        if (!empty($dataRow['link'])) {
            $urlParts = explode('#', $dataRow['link'], 2);
            $baseUrl = $urlParts[0];
            $fragment = $urlParts[1] ?? '';

            $baseUrl .= ($utmCode[0] === '?') ? $utmCode : '?' . $utmCode;

            if ($fragment !== '') {
                $baseUrl .= '#' . $fragment;
            }

            $dataRow['link'] = $baseUrl;
        }
    }

    /**
     * Add shipping prices to the data row based on configuration.
     *
     * @param array &$dataRow
     * @param array $shippingPrices
     * @param string $currency
     * @return void
     */
    public function addShippingPrices(array &$dataRow, array $shippingPrices, string $currency): void
    {
        if (!isset($dataRow['price'])) {
            return;
        }

        // 'sale_price' is the key the feed row carries; 'sales_price' never existed here, so every
        // discounted product was matched against the shipping tier of its undiscounted price.
        $price = preg_replace('/[^0-9.,]/', '', (string)($dataRow['sale_price'] ?? $dataRow['price'])) ?? '';
        $price = (float)str_replace(',', '.', $price);

        $filteredShippingPrices = array_filter($shippingPrices, function ($shipping) use ($price) {
            return $price >= $shipping['price_from'] && $price <= $shipping['price_to'];
        });

        $shipping = array_map(function ($shipping) use ($currency) {
            return [
                'country' => $shipping['code'] ?? '',
                'service' => $shipping['service'] ?? '',
                'price' => round((float)$shipping['price'], 2) . ' ' . $currency
            ];
        }, $filteredShippingPrices);

        $dataRow['shipping'] = array_values($shipping);
    }

    /**
     * Build the nested loyalty_program node(s) for the data row.
     *
     * Each configured row defines a loyalty tier: program_label and tier_label are
     * static identifiers (matching the program/tier configured in Google Merchant
     * Center), while price, loyalty_points and member_price_effective_date are pulled
     * per product from the mapped attribute codes found in $productData. A node is only
     * emitted when the product actually carries a member benefit (a price or points),
     * so products without loyalty pricing are left untouched.
     *
     * @param array &$dataRow
     * @param array $loyaltyConfig Rows from the loyalty program configuration grid.
     * @param array $productData Raw product data keyed by attribute code.
     * @param string $currency Currency code for member price formatting.
     * @return void
     */
    public function addLoyaltyProgram(
        array &$dataRow,
        array $loyaltyConfig,
        array $productData,
        string $currency
    ): void {
        $programs = [];

        foreach ($loyaltyConfig as $row) {
            $programLabel = trim((string)($row['program_label'] ?? ''));
            $tierLabel = trim((string)($row['tier_label'] ?? ''));

            if ($programLabel === '' || $tierLabel === '') {
                continue;
            }

            $price = $this->resolveLoyaltyValue($row['price'] ?? '', $productData);
            $points = $this->resolveLoyaltyValue($row['loyalty_points'] ?? '', $productData);
            $effectiveDate = $this->resolveLoyaltyValue($row['member_price_effective_date'] ?? '', $productData);

            // Skip products that carry no member benefit for this tier.
            if (($price === null || $price === '') && ($points === null || $points === '')) {
                continue;
            }

            $program = [
                'program_label' => $programLabel,
                'tier_label' => $tierLabel,
            ];

            if ($price !== null && $price !== '') {
                $program['price'] = sprintf('%s %s', number_format((float)$price, 2, '.', ''), $currency);
            }
            if ($points !== null && $points !== '') {
                $program['loyalty_points'] = (string)$points;
            }
            if ($effectiveDate !== null && $effectiveDate !== '') {
                $program['member_price_effective_date'] = (string)$effectiveDate;
            }

            $programs[] = $program;
        }

        if (!empty($programs)) {
            $dataRow['loyalty_program'] = $programs;
        }
    }

    /**
     * Resolve a loyalty grid cell that references a product attribute code.
     *
     * @param string $attributeCode
     * @param array $productData
     * @return mixed|null
     */
    private function resolveLoyaltyValue(string $attributeCode, array $productData)
    {
        $attributeCode = trim($attributeCode);
        if ($attributeCode === '') {
            return null;
        }

        return $productData[$attributeCode] ?? null;
    }

    /**
     * Force all URL fields to use HTTPS.
     *
     * @param array &$dataRow
     * @param array $fields URL field keys to process
     * @return void
     */
    public function forceSecureUrls(
        array &$dataRow,
        array $fields = ['image_link', 'link', 'additional_image_link']
    ): void {
        foreach ($fields as $field) {
            if (isset($dataRow[$field])) {
                $dataRow[$field] = is_array($dataRow[$field])
                    ? array_map(fn($url) => str_replace('http://', 'https://', $url), $dataRow[$field])
                    : str_replace('http://', 'https://', $dataRow[$field]);
            }
        }
    }

    /**
     * Set identifier_exists to 'no' when brand or both gtin and mpn are missing.
     *
     * @param array &$dataRow
     * @return void
     */
    public function processIdentifierExists(array &$dataRow): void
    {
        if (empty($dataRow['brand']) || (empty($dataRow['gtin']) && empty($dataRow['mpn']))) {
            $dataRow['identifier_exists'] = 'no';
        }
    }

    /**
     * Remove sale price data when final price is not lower than regular price.
     *
     * @param array &$dataRow
     * @param array $productData
     * @return void
     */
    public function processSalesPrices(array &$dataRow, array $productData): void
    {
        $price = $productData['price'] ?? null;
        $finalPrice = $productData['final_price'] ?? null;
        $salesDateRange = $productData['sale_price_effective_date'] ?? null;

        if ($finalPrice !== null && $price !== null && $finalPrice >= $price) {
            unset($dataRow['sale_price']);
            if (!empty($salesDateRange)) {
                unset($dataRow['sale_price_effective_date']);
            }
        }
    }

    /**
     * Prepare a single attribute value for feed output.
     *
     * @param string $attribute Source attribute key
     * @param array $productData Raw product data
     * @param string $index Result key / feed field name
     * @param string $currency Currency code for price formatting
     * @return mixed
     */
    public function prepareAttribute(
        string $attribute,
        array $productData,
        string $index,
        string $currency,
        string $inStock = 'in_stock',
        string $outOfStock = 'out_of_stock'
    ) {
        $value = $productData[$attribute] ?? null;

        switch ($index) {
            case 'parent_id':
                return $productData['parent_id'] ?? $productData['product_id'];
            case 'availability':
                // Google and Meta spell these with an underscore, TikTok with a space. The caller
                // decides; the default is the spelling the majority of the channels use.
                return $value ? $inStock : $outOfStock;
            case 'description':
                return $this->cleanupDescription((string)$value);
            case 'price':
            case 'sale_price':
                return $value === null
                    ? null
                    : sprintf('%s %s', number_format((float)$value, 2, '.', ''), $currency);
            case 'enable_search':
            case 'enable_checkout':
                // A boolean in the feed, not the "1"/"0" the attribute stores; no value stays no
                // value, which the specification reads as its default.
                return $value === null || $value === '' ? null : (bool)(int)$value;
            default:
                return $value;
        }
    }
}
