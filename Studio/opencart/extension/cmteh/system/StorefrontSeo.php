<?php

declare(strict_types=1);

namespace Cmteh;

final class StorefrontSeo
{
    private const CONTEXT = 'https://schema.org';
    private const SITEMAP_NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';
    private const CHUNK = 1000;

    public function __construct(private readonly string $origin, private readonly Catalog $catalog)
    {
    }

    public static function path(string $raw): ?string
    {
        if (strlen($raw) > 6144 || preg_match('/%(?![0-9a-f]{2})|%(?:2f|5c)/i', $raw)) {
            return null;
        }
        $path = rawurldecode($raw);
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = substr($path, 0, -1);
        }

        return self::validPath($path) ? $path : null;
    }

    public static function validPath(string $path): bool
    {
        return strlen($path) <= 2048
            && preg_match('~^/(?:[\p{L}\p{N}_.-]+(?:/[\p{L}\p{N}_.-]+)*)?$~uD', $path) === 1
            && !preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path);
    }

    public static function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    public function url(string $path): string
    {
        return $this->origin . self::encodePath($path);
    }

    public function canonical(string $path, mixed $candidate = null): string
    {
        $fallback = $this->url($path);
        if (!is_string($candidate) || $candidate === '' || preg_match('~[\x00-\x20\x7f\\\\]~', $candidate)
            || str_starts_with($candidate, '//')) {
            return $fallback;
        }

        $parts = parse_url($candidate);
        if (!is_array($parts) || isset($parts['fragment']) || array_key_exists('user', $parts) || array_key_exists('pass', $parts)) {
            return $fallback;
        }
        $local = str_starts_with($candidate, '/');
        if (!$local && (($parts['scheme'] ?? '') !== 'https' || empty($parts['host']))) {
            return $fallback;
        }
        // CMS entries imported on TEST may have an absolute link to the former origin.
        if (in_array(strtolower($parts['host'] ?? ''), ['test.cmteh.ru','cmteh.ru','www.cmteh.ru'], true)
            && in_array(parse_url($this->origin, PHP_URL_HOST), ['test.cmteh.ru','cmteh.ru','www.cmteh.ru'], true)) {
            $local = true;
        }
        $requested = self::path($parts['path'] ?? '/');
        if ($requested === null) {
            return $fallback;
        }
        $base = $local ? $this->origin : 'https://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');

        return $base . self::encodePath($requested) . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    public function assetUrl(mixed $uuid): ?string
    {
        if (!is_string($uuid) || CatalogInput::uuid($uuid) === null || $this->catalog->asset($uuid) === null) {
            return null;
        }

        return $this->url('/api/assets/' . strtolower($uuid));
    }

    public static function text(mixed $value): string
    {
        return is_string($value) ? trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
    }

    public const DESCRIPTION_LIMIT = 160;

    /** Cuts at a sentence end when one is far enough in, otherwise at a word boundary. */
    public static function clip(string $text, int $limit = self::DESCRIPTION_LIMIT): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if (mb_strlen($text) <= $limit) {
            return $text;
        }
        $head = mb_substr($text, 0, $limit);
        if (preg_match('/^(.{60,}[.!?])\s/us', $head . ' ', $match) && mb_strlen($match[1]) >= 60) {
            return $match[1];
        }
        $cut = mb_strrpos($head, ' ');
        $head = $cut === false || $cut < 40 ? $head : mb_substr($head, 0, $cut);

        return rtrim($head, " ,;:–—-(/") . '…';
    }

    /** Plain text of a description with a full stop between blocks. */
    public static function blockText(string $html): string
    {
        $html = preg_replace('~<(?:br\s*/?|/p|/li|/h[1-6]|/div|/tr|/dd)\b[^>]*>~i', "\n", $html) ?? $html;
        $parts = [];
        foreach (preg_split('/\n+/', self::text($html)) ?: [] as $part) {
            $part = trim(preg_replace('/\s+/u', ' ', $part) ?? '');
            if ($part !== '') {
                $parts[] = preg_match('/[.!?…:;]$/u', $part) ? $part : $part . '.';
            }
        }

        return implode(' ', $parts);
    }

    /** Meta description of a product card: up to 160 characters, always with brand and article number. */
    public static function productDescription(array $product, string $descriptionHtml): string
    {
        $text = self::blockText($descriptionHtml);
        $title = (string) ($product['title'] ?? '');
        $brand = (string) ($product['brand'] ?? '');
        $sku = (string) ($product['sku'] ?? '');
        $window = self::clip($text);
        $hasBrand = $brand === '' || mb_stripos($window, $brand) !== false;
        $hasSku = $sku === '' || mb_stripos($window, $sku) !== false;
        $lead = '';
        if ($text === '' || !$hasBrand || !$hasSku) {
            // Imported copy can start with the entire title as a sentence. Count it once.
            $sentence = rtrim($title, '. ') . '.';
            if ($title !== '' && ($text === $sentence || str_starts_with($text, $sentence . ' '))) {
                $text = ltrim(substr($text, strlen($sentence)));
                if ($brand === 'Caterpillar') {
                    $title = str_replace(' CAT ', ' Caterpillar ', $title);
                }
            }
            $parts = [$title];
            foreach ([$brand, $sku] as $identity) {
                if ($identity !== '' && mb_stripos($title, $identity) === false) {
                    $parts[] = $identity;
                }
            }
            $lead = trim(implode(' ', $parts)) . '.';
        }
        if ($text === '') {
            $text = 'Запросите цену и срок поставки.';
        }

        return self::clip(trim($lead . ' ' . $text));
    }

    /** Headings inside a description become plain text or bold, list items lose their inner paragraph. */
    public static function descriptionHtml(string $html): string
    {
        if (!preg_match('~<h[1-6]\b|<li\b~i', $html)) {
            return $html;
        }
        $document = new \DOMDocument();
        $document->loadHTML('<!doctype html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $body = $document->getElementsByTagName('body')->item(0);
        if ($body === null) {
            return $html;
        }
        $xpath = new \DOMXPath($document);
        foreach (iterator_to_array($xpath->query('//h1|//h2|//h3|//h4|//h5|//h6')) as $heading) {
            $text = trim($heading->textContent);
            $replacement = $document->createElement('p');
            if ($text !== '' && mb_strlen($text) <= 120 && !preg_match('/[.!?]$/u', $text)) {
                $replacement->appendChild($document->createElement('strong'))->appendChild($document->createTextNode($text));
            } else {
                while ($heading->firstChild !== null) {
                    $replacement->appendChild($heading->firstChild);
                }
            }
            $heading->parentNode->replaceChild($replacement, $heading);
        }
        foreach (iterator_to_array($xpath->query('//li/p[count(../*)=1]')) as $paragraph) {
            $item = $paragraph->parentNode;
            while ($paragraph->firstChild !== null) {
                $item->insertBefore($paragraph->firstChild, $paragraph);
            }
            $item->removeChild($paragraph);
        }
        foreach (iterator_to_array($xpath->query('//p[not(*) and normalize-space(.)=""]')) as $empty) {
            $empty->parentNode->removeChild($empty);
        }
        $result = '';
        foreach ($body->childNodes as $child) {
            $result .= $document->saveHTML($child);
        }

        return trim($result);
    }

    public function organization(array $site): array
    {
        $brand = $site['company_name'] ?? '';
        $legal = $site['legal_name'] ?? '';
        if ($brand === '' && $legal === '') {
            return [];
        }
        $url = $this->url('/');
        $address = ($site['address'] ?? '') ?: ($site['legal_address'] ?? '');
        $postal = $address === '' ? null : [
            '@type' => 'PostalAddress', 'streetAddress' => $address,
            'addressLocality' => $site['city'] ?? null, 'addressCountry' => 'RU',
        ];
        if ($postal !== null) {
            $postal = array_filter($postal, static fn(mixed $value): bool => $value !== null && $value !== '');
        }
        $phone = $site['phone'] ?? null;

        $numbers = array_values(array_filter(array_merge([$phone], array_column($site['phones'] ?? [], 'phone'))));

        return $this->entity('Organization', [
            '@id' => $url . '#organization', 'url' => $url,
            'name' => $brand ?: $legal,
            'legalName' => $legal ?: null,
            'alternateName' => ($site['short_name'] ?? '') !== ($brand ?: $legal) ? ($site['short_name'] ?? null) : null,
            'logo' => !empty($site['logo_url']) ? $this->url($site['logo_url']) : null,
            'email' => $site['email'] ?? null, 'telephone' => $phone,
            'address' => $postal,
            'contactPoint' => ($phone || !empty($site['email'])) ? array_filter([
                '@type' => 'ContactPoint', 'contactType' => 'sales', 'telephone' => count($numbers) > 1 ? $numbers : $phone,
                'email' => $site['email'] ?? null, 'areaServed' => 'RU', 'availableLanguage' => 'ru',
            ], static fn(mixed $value): bool => $value !== null && $value !== '') : null,
            'taxID' => $site['inn'] ?? null,
        ]);
    }

    public function website(array $site): array
    {
        $name = ($site['company_name'] ?? '') ?: ($site['legal_name'] ?? '');
        if ($name === '') {
            return [];
        }
        $url = $this->url('/');

        return $this->entity('WebSite', [
            '@id' => $url . '#website', 'url' => $url, 'name' => $name, 'inLanguage' => 'ru-RU',
            'publisher' => ['@id' => $url . '#organization'],
            'potentialAction' => [
                '@type' => 'SearchAction',
                'target' => ['@type' => 'EntryPoint', 'urlTemplate' => $url . 'catalog?q={search_term_string}'],
                'query-input' => 'required name=search_term_string',
            ],
        ]);
    }

    public function breadcrumbs(array $parts): array
    {
        $items = [];
        foreach ($parts as [$name, $url]) {
            $items[] = ['@type' => 'ListItem', 'position' => count($items) + 1, 'name' => $name, 'item' => $url];
        }

        return $this->entity('BreadcrumbList', ['itemListElement' => $items]);
    }

    public function product(array $product, string $heading, string $url, ?string $image): array
    {
        $specifications = [];
        foreach ($product['specification_items'] ?? [] as $item) {
            $specifications[] = [
                '@type' => 'PropertyValue', 'name' => $item['name'],
                'value' => trim($item['value'] . ' ' . ($item['unit'] ?? '')),
            ];
        }
        if ($specifications === []) {
            foreach ($product['specifications'] ?? [] as $name => $value) {
                $specifications[] = ['@type' => 'PropertyValue', 'name' => $name, 'value' => $value];
            }
        }

        $entity = $this->entity('Product', [
            '@id' => $url . '#product', 'url' => $url, 'name' => $heading, 'sku' => $product['sku'],
            'mpn' => $product['mpn'] ?? null,
            'brand' => empty($product['brand_slug']) || empty($product['brand']) ? null
                : ['@type' => 'Brand', '@id' => $this->url('/brand/' . $product['brand_slug']) . '#brand', 'name' => $product['brand']],
            'description' => self::blockText(($product['short_description'] ?? '') ?: ($product['full_description'] ?? '')),
            'image' => $image === null ? null : [$image],
            'additionalProperty' => $specifications,
        ]);

        $managed = !empty($product['inventory_managed']);
        $rows = $managed ? ($product['offers'] ?? []) : (($product['price_status'] ?? '') === 'fixed' ? [$product] : []);
        $offers = [];
        foreach ($rows as $row) {
            $price = $row['price'] ?? null;
            $currency = $row['currency'] ?? '';
            if ($managed && ($row['availability_status'] ?? '') !== 'in_stock') continue;
            if ($managed && is_string($price) && preg_match('/^[0-9]+(?:[.][0-9]{1,2})?$/D', $price)) $price = (float)$price;
            if ((!is_int($price) && !is_float($price)) || !is_finite((float)$price) || $price < 0
                || !preg_match('/^[A-Z]{3}$/D', $currency)) continue;
            $offer = [
                '@type' => 'Offer', '@id' => $url . '#offer' . (count($rows) > 1 ? '-' . count($offers) : ''),
                'url' => $url, 'priceCurrency' => $currency, 'price' => $price,
            ];
            $availability = match ($row['availability_status'] ?? '') {
                'in_stock' => 'InStock', 'out_of_stock' => 'OutOfStock', 'on_request' => 'BackOrder', default => null,
            };
            if ($availability !== null) $offer['availability'] = self::CONTEXT . '/' . $availability;
            $offers[] = $offer;
        }
        if ($offers) $entity['offers'] = count($offers) === 1 ? $offers[0] : $offers;
        return $entity;
    }

    public function collection(array $record, array $products, string $type, string $url): array
    {
        $name = $type === 'brand' ? 'Запчасти ' . $record['name'] : (($record['h1'] ?? '') ?: ($record['title'] ?? 'Каталог'));
        $description = self::text(($record['intro'] ?? '') ?: (($record['description'] ?? '') ?: ($record['seo_description'] ?? '')));
        $items = [];
        foreach ($products as $product) {
            $itemUrl = $this->canonical('/product/' . $product['slug'], $product['canonical_url']);
            $items[] = [
                '@type' => 'ListItem', 'position' => count($items) + 1,
                'item' => ['@id' => $itemUrl . '#product', 'name' => $product['title'], 'url' => $itemUrl],
            ];
        }
        $page = $this->entity('CollectionPage', [
            '@id' => $url . '#collection', 'url' => $url, 'name' => $name,
            'description' => $description,
            'mainEntity' => $items ? ['@type' => 'ItemList', 'itemListElement' => $items] : null,
        ]);
        if ($type !== 'brand') {
            return $page;
        }
        unset($page['@context']);

        $brand = array_filter(
            ['@type' => 'Brand', '@id' => $this->url('/brand/' . $record['slug']) . '#brand', 'name' => $record['name'], 'description' => $description],
            static fn(mixed $value): bool => $value !== ''
        );

        return ['@context' => self::CONTEXT, '@graph' => [$brand, $page]];
    }

    public function article(array $article, array $site, string $url): array
    {
        return $this->entity('Article', [
            '@id' => $url . '#article', 'url' => $url, 'mainEntityOfPage' => $url,
            'headline' => $article['title'], 'description' => self::text($article['excerpt'] ?? ''),
            'datePublished' => $article['published_at'] ?? null,
            'dateModified' => ($article['updated_at'] ?? '') ?: ($article['published_at'] ?? null),
            'author' => !empty($article['author']) ? ['@type' => 'Person', 'name' => $article['author']]
                : ($this->organization($site) === [] ? null : ['@id' => $this->url('/') . '#organization']),
            'publisher' => $this->organization($site) === [] ? null : ['@id' => $this->url('/') . '#organization'],
            'image' => !empty($article['cover_url'])
                ? $this->url($article['cover_url']) : $this->assetUrl($article['cover_image'] ?? null),
        ]);
    }

    private function entity(string $type, array $fields): array
    {
        return ['@context' => self::CONTEXT, '@type' => $type] + array_filter(
            $fields, static fn(mixed $value): bool => $value !== null && $value !== '' && $value !== []
        );
    }

    public function sitemap(string $path): ?string
    {
        if ($path === '/sitemap.xml') {
            $nodes = [['/sitemaps/static.xml', null]];
            $count = $this->catalog->indexableCount();
            for ($i = 0; $i * self::CHUNK < $count; $i++) {
                $nodes[] = ["/sitemaps/products-$i.xml", null];
            }
            return $this->xml('sitemapindex', 'sitemap', $nodes);
        }
        if ($path === '/sitemaps/static.xml') {
            return $this->xml('urlset', 'url', $this->staticUrls());
        }
        if (!preg_match('~^/sitemaps/products-(0|[1-9][0-9]{0,8})\.xml$~D', $path, $matches)) {
            return null;
        }
        $offset = (int) $matches[1] * self::CHUNK;
        if ($offset >= $this->catalog->indexableCount()) {
            return null;
        }
        $nodes = [];
        foreach ($this->catalog->sitemap($offset, self::CHUNK) as $product) {
            $route = '/product/' . $product['slug'];
            if ($this->indexable($route, $product)) {
                $nodes[] = [$route, $product['date_updated']];
            }
        }

        return $this->xml('urlset', 'url', $nodes);
    }

    private function indexable(string $path, array $record): bool
    {
        return ($record['is_indexable'] ?? true)
            && $this->canonical($path, $record['canonical_url'] ?? null) === $this->url($path);
    }

    private function staticUrls(): array
    {
        $nodes = [];
        $modified = $this->catalog->lastModified();
        $home = $this->catalog->content('home') ?? [];
        if ($this->indexable('/', $home)) {
            $nodes[] = ['/', $modified['all'] ?? null];
        }
        foreach (['catalog', 'brands', 'articles', ...StorefrontPages::INFO] as $slug) {
            $path = '/' . $slug;
            $record = $this->catalog->content('page', $slug);
            if ($record !== null && $this->indexable($path, $record)) {
                $nodes[] = [$path, $slug === 'catalog' ? ($modified['all'] ?? null) : null];
            }
        }
        if ($this->catalog->content('page', 'warranty') === null) {
            $nodes[] = ['/warranty', null];
        }
        foreach (['brand' => $this->catalog->brands(), 'category' => $this->catalog->categories()] as $kind => $records) {
            foreach ($records as $record) {
                $path = '/' . $kind . '/' . $record['slug'];
                if ($this->indexable($path, $record)) {
                    $nodes[] = [$path, $modified[$kind][$record['slug']] ?? null];
                }
            }
        }
        foreach (['articles' => '/articles/', 'pages' => '/'] as $kind => $prefix) {
            $page = 1;
            do {
                $batch = $this->catalog->content($kind, null, $page);
                foreach ($batch['items'] as $item) {
                    $path = $prefix . $item['slug'];
                    if (($kind !== 'pages' || (!StorefrontPages::reserved($item['slug']) && !StorefrontPages::archived($item['slug']))) && $this->indexable($path, $item)) {
                        $nodes[] = [$path, $item['published_at']];
                    }
                }
            } while ($batch['items'] !== [] && $page * $batch['limit'] < $batch['total'] && ++$page <= 83334);
        }

        return $nodes;
    }

    private function xml(string $root, string $tag, array $nodes): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . '<' . $root . ' xmlns="' . self::SITEMAP_NS . '">';
        foreach ($nodes as [$path, $lastmod]) {
            $xml .= '<' . $tag . '><loc>' . htmlspecialchars($this->url($path), ENT_XML1, 'UTF-8') . '</loc>';
            if (is_string($lastmod) && preg_match('/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}:\d{2}Z)?$/D', $lastmod)
                && !str_starts_with($lastmod, '0000-')) {
                $xml .= '<lastmod>' . $lastmod . '</lastmod>';
            }
            $xml .= '</' . $tag . '>';
        }

        return $xml . '</' . $root . '>';
    }
}
