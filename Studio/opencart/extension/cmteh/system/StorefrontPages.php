<?php

declare(strict_types=1);

namespace Cmteh;

use DOMDocument;
use InvalidArgumentException;

require_once __DIR__ . '/EditorialDefaults.php';
require_once __DIR__ . '/StorefrontCopy.php';
require_once __DIR__ . '/PhotoSize.php';

final class StorefrontPages
{
    public const INFO = ['about', 'contacts', 'delivery', 'payment'];
    public const SYSTEM = ['catalog', 'brands', 'articles', 'request', 'parts-list'];

    private const RESERVED = ['admin', 'api', 'account', 'brand', 'cart', 'category', 'checkout', 'extension', 'image',
        'information', 'install', 'product', 'sitemap', 'sitemaps', 'system', '_cmteh_platform'];

    private readonly StorefrontSeo $seo;
    private ?array $brands = null;
    private ?array $categories = null;

    public function __construct(private readonly Catalog $catalog, string $origin)
    {
        $this->seo = new StorefrontSeo($origin, $catalog);
    }

    public static function reserved(string $slug): bool
    {
        return in_array($slug, self::INFO, true) || in_array($slug, self::SYSTEM, true) || in_array($slug, self::RESERVED, true);
    }

    /** Pages left over from the old platform: kept reachable, hidden from search. */
    // Collapse imported navigation stubs directly to their live destinations, including from old 301s.
    public const SUCCESSORS = [
        '/storeland-analogi' => '/brand/milequip',
        '/storeland-arhiv-statey' => '/articles',
        '/storeland-lenta-novostey' => '/articles',
        '/storeland-materialy-smi' => '/articles',
        '/storeland-novosti-magazina' => '/articles',
        '/storeland-akcii' => '/storeland-luchshee-predlozhenie',
        '/storeland-rekomenduem' => '/storeland-luchshee-predlozhenie',
    ];
    private const SELECTIONS = [
        'storeland-luchshee-predlozhenie' => ['Предложения по запчастям', 'Откройте карточку детали, чтобы проверить цену и доступные варианты поставки. Стоимость и срок поставки подтвердит менеджер.'],
        'storeland-hity-prodazh' => ['Популярные запчасти', 'Подборка деталей из каталога СМ ТЕХНО. Перед заказом сверьте артикул и модель техники.'],
        'storeland-novinki' => ['Пополнения каталога', 'Детали, добавленные в каталог запчастей. Условия поставки указаны в карточках товаров.'],
        'storeland-tovary-na-glavnoy' => ['Запчасти с витрины СМ ТЕХНО', 'Здесь собраны детали, которые размещались на главной странице. Перейдите к нужному артикулу или отправьте список для расчёта.'],
    ];

    public static function archived(string $slug): bool
    {
        return str_starts_with($slug, 'storeland-') && !isset(self::SELECTIONS[$slug]);
    }

    public function record(string $path): ?array
    {
        if ($path === '/') {
            return ['home', $this->catalog->content('home') ?? []];
        }
        $parts = explode('/', substr($path, 1));
        if (count($parts) === 1) {
            [$slug] = $parts;
            if (in_array($slug, self::SYSTEM, true)) {
                return [$slug, $this->catalog->content('page', $slug) ?? ['is_indexable' => false]];
            }
            if ((!in_array($slug, self::INFO, true) && self::reserved($slug)) || !self::slug($slug)) {
                return null;
            }
            $page = $this->catalog->content('page', $slug) ?? StorefrontCopy::servicePage($slug);
            return $page === null ? null : ['page', $page];
        }
        if (count($parts) !== 2 || !self::slug($parts[1])) {
            return null;
        }
        [$prefix, $slug] = $parts;
        $record = match ($prefix) {
            'brand' => $this->find($this->brands(), $slug),
            'category' => $this->find($this->categories(), $slug),
            'product' => $this->catalog->product($slug),
            'articles' => $this->catalog->content('article', $slug),
            default => null,
        };

        return $record === null ? null : [$prefix === 'articles' ? 'article' : $prefix, $record];
    }

    public function partsList(): array
    {
        return $this->view('/parts-list', []);
    }

    public function view(string $path, array $rawParams, bool $openSingleResult = false): ?array
    {
        $route = $this->record($path);
        if ($route === null) {
            return null;
        }

        [$page, $record] = $route;
        $record = match ($page) {
            'home' => StorefrontCopy::home($record),
            'brand' => StorefrontCopy::brand($record),
            'article' => StorefrontCopy::article($record),
            'category', 'product' => $record,
            default => StorefrontCopy::page(substr($path, 1), $record),
        };
        $params = $this->params($rawParams);
        $take = in_array($rawParams['take'] ?? '', ['25','50','100'], true) ? (int)$rawParams['take'] : 0;
        if ($page === 'catalog' && $take) $params['take'] = $take;
        $searchResults = null;
        if ($page === 'catalog' && $openSingleResult && ($params['q'] ?? '') !== '') {
            $searchResults = $this->catalog->products($params + ['limit' => $take ?: 12]);
            if ($searchResults['total'] === 1 && !$searchResults['partial'] && count($searchResults['products']) === 1) {
                $productPath = '/product/' . $searchResults['products'][0]['slug'];
                $productView = $this->view($productPath, []);
                if ($productView !== null) {
                    return $productView + ['resolvedProductPath' => StorefrontSeo::encodePath($productPath)];
                }
            }
        }
        $site = self::htmlFields(StorefrontCopy::site($this->catalog->content('site') ?? []));
        $site['logo_url'] = EditorialDefaults::imageUrl($site['logo'] ?? null);
        try {
            $site['yandex_map_src'] = CatalogInput::yandexMapEmbed($site['yandex_map_embed'] ?? '');
        } catch (InvalidArgumentException) {
            $site['yandex_map_src'] = '';
        }
        unset($site['yandex_map_embed']);
        foreach (['yandex_metrika_id', 'google_analytics_id', 'yandex_verification', 'google_site_verification'] as $field) {
            try {
                $site[$field] = CatalogInput::siteAnalytics($field, $site[$field] ?? '');
            } catch (InvalidArgumentException) {
                $site[$field] = '';
            }
        }
        $phones = [];
        foreach (is_array($site['phones'] ?? null) ? $site['phones'] : [] as $phone) {
            $href = is_array($phone) ? CatalogInput::phoneHref($phone['phone'] ?? null) : null;
            if ($href !== null) $phones[] = ['label' => $phone['label'] ?? '', 'phone' => $phone['phone'], 'href' => $href];
        }
        $site['phones'] = $phones;
        $home = self::htmlFields($page === 'home' ? $record : ($this->catalog->content('home') ?? []));
        $home['hero_image_url'] = EditorialDefaults::imageUrl($home['hero_image_path'] ?? null)
            ?? $this->seo->assetUrl($home['hero_image'] ?? null);
        $home['hero_mobile_image_url'] = EditorialDefaults::imageUrl($home['hero_mobile_image_path'] ?? null);
        $navigation = $this->catalog->content('navigation') ?? [];
        $model = [
            'brands' => $this->brands(), 'categories' => $this->categories(),
            'menu_totals' => $this->catalog->menuTotals(),
            'home' => $home,
            'landing' => in_array($page, self::SYSTEM, true) ? self::htmlFields($record) : [],
        ];
        $meta = [
            'canonical' => $this->seo->canonical($path, $record['canonical_url'] ?? null),
            'robots' => ($record['is_indexable'] ?? true) ? null : 'noindex,follow',
            'title' => ($record['seo_title'] ?? '') ?: (($record['h1'] ?? '') ?: ($record['title'] ?? '')),
            'description' => ($record['seo_description'] ?? '') ?: ($record['intro'] ?? ''),
            'image' => $this->editorialImage($record['og_image'] ?? null, $record['og_image_path'] ?? null),
        ];
        $graphs = [$this->seo->organization($site)];
        $homeCrumb = ['Главная', $this->seo->url('/')];
        $catalogCrumb = ['Каталог', $this->seo->url('/catalog')];

        if (in_array($page, ['home', 'category', 'brand'], true)) {
            $facets = $page === 'brand' ? 'categories' : 'brands';
            // Keep the number of lookups bounded when stores add more manufacturers.
            if ($page === 'brand') {
                foreach ($model['categories'] as $idx => $category) {
                    $model['categories'][$idx]['matches'] = $model['menu_totals']['category'][$category['slug']][$record['slug']] ?? 0;
                }
            } elseif ($page === 'category') {
                $matches = $model['menu_totals']['category'][$record['slug']] ?? [];
                foreach ($model['brands'] as $idx => $brand) {
                    $model['brands'][$idx]['matches'] = $matches[$brand['slug']] ?? 0;
                }
            } elseif (count($model[$facets]) <= 16) {
                $totals = $this->catalog->brandTotals();
                foreach ($model['brands'] as $idx => $brand) {
                    $slug = $brand['slug'];
                    $count = $totals[$slug] ?? 0;
                    $model['brands'][$idx]['matches'] = $count;
                    $model['by_brand'][$slug] = $count ? array_map(StorefrontCopy::product(...),
                        $this->catalog->products(['brand' => $slug, 'limit' => 6], false)['products']) : [];
                }
            }
        }
        switch ($page) {
            case 'home':
                $graphs[] = $this->seo->website($site);
                $model['home_brands'] = $this->homeItems($model['brands'], $home['brands_mode'] ?? 'auto', $home['brand_slugs'] ?? []);
                $model['home_categories'] = $this->homeItems($model['categories'], $home['categories_mode'] ?? 'auto_roots', $home['category_slugs'] ?? []);
                $categoryLimit = (int) ($home['categories_limit'] ?? 8);
                if ($categoryLimit > 0) $model['home_categories'] = array_slice($model['home_categories'], 0, $categoryLimit);
                $model['home_blocks'] = $this->homeBlocks($home['home_blocks'] ?? []);
                $maker = $rawParams['maker'] ?? '';
                $maker = is_string($maker) && isset($model['by_brand'][$maker]) ? $maker : 'all';
                $model['selected_maker'] = $maker;
                $model['take'] = $take;
                $model += $this->catalog->products(['limit' => $maker === 'all' ? ($take ?: 6) : 6]);
                if ($take && $maker !== 'all') {
                    $listing = $this->catalog->products(['brand' => $maker, 'limit' => $take]);
                    $model['by_brand'][$maker] = array_map(StorefrontCopy::product(...), $listing['products']);
                }
                $model['products'] = array_map(StorefrontCopy::product(...), $model['products']);
                foreach (['about', 'payment', 'delivery'] as $slug) {
                    $info = $this->catalog->content('page', $slug);
                    if ($info && !empty($info['intro'])) {
                        $model['guides'][$slug] = StorefrontCopy::page($slug, $info);
                    }
                }
                $model['entries'] = array_map(self::articleFields(...), $this->catalog->content('articles')['items']);
                $meta['title'] = $meta['title'] ?: ($record['hero_title'] ?? '');
                $meta['description'] = $meta['description'] ?: ($record['hero_text'] ?? '');
                $meta['image'] ??= $home['hero_image_url'] ? (str_starts_with($home['hero_image_url'], '/') ? $this->seo->url($home['hero_image_url']) : $home['hero_image_url']) : null;
                break;
            case 'catalog':
                $model += $searchResults ?? $this->catalog->products($params + ['limit' => $take ?: 12]);
                if ($this->filtered($rawParams)) {
                    $meta['robots'] = 'noindex,follow';
                } elseif (!$this->paginate($path, $params['page'], $model, $meta)) {
                    return null;
                }
                break;
            case 'brands':
                $totals = $this->catalog->brandTotals();
                foreach ($model['brands'] as &$brand) $brand['total'] = $totals[$brand['slug']] ?? 0;
                unset($brand);
                break;
            case 'brand':
            case 'category':
                $model += $this->catalog->products([
                    $page => $record['slug'], 'page' => $params['page'], 'limit' => $page === 'brand' ? ($take ?: 12) : 24,
                ]);
                if ($page === 'category') {
                    $record = self::categoryCopy($record, $model['categories'], $model['products']);
                }
                $model[$page] = $record;
                $model['collection_path'] = StorefrontSeo::encodePath($path);
                $name = $record['name'] ?? $record['title'];
                if ($page === 'brand') {
                    $meta['title'] = $meta['title'] ?: 'Запчасти ' . $name;
                    $meta['description'] = $meta['description'] ?: ($record['description'] ?? '');
                    if ($meta['description'] === '') {
                        $meta['description'] = 'Запчасти ' . $name . ' для спецтехники: поиск по артикулу'
                            . (($model['total'] ?? 0) > 0 ? ', в каталоге ' . $model['total'] . ' ' . self::positions((int) $model['total']) : '')
                            . '. Отправьте артикул и количество для расчёта.';
                    }
                    if (!$model['total'] && empty($record['seo_title']) && empty($record['seo_description'])) {
                        $meta['title'] = 'Запчасти ' . $name . ' под заказ с доставкой по России';
                        $meta['description'] = 'Подбор запчастей ' . $name . ' по артикулу, модели или фотографии. Расчёт цены с НДС и срока поставки. Самовывоз в Санкт-Петербурге, доставка по России.';
                    }
                } else {
                    $meta['title'] = ($record['seo_title'] ?? '') ?: (($record['h1'] ?? '') ?: $name);
                    $meta['description'] = ($record['seo_description'] ?? '') ?: ($record['description'] ?? '');
                    $meta['image'] ??= !empty($record['image_url'])
                        ? $this->seo->url($record['image_url']) : $this->seo->assetUrl($record['image'] ?? null);
                }
                if (!$this->paginate($path, $params['page'], $model, $meta)) {
                    return null;
                }
                if ($page === 'brand' && ($record['description'] ?? '') === '') {
                    $record['description'] = $meta['description'];
                }
                $graphs[] = $this->seo->collection($record, $model['products'], $page, $meta['canonical']);
                break;
            case 'product':
                $record = StorefrontCopy::product($record);
                $record['full_description_html'] = StorefrontSeo::descriptionHtml($record['full_description']);
                $record['main_image_page'] = PhotoSize::url($record['main_image_url'] ?? null, PhotoSize::PAGE);
                foreach ($record['images'] as &$image) {
                    $image['image_page'] = PhotoSize::url($image['image_url'] ?? null, PhotoSize::PAGE);
                    $image['image_card'] = PhotoSize::url($image['image_url'] ?? null, PhotoSize::CARD);
                }
                unset($image);
                $model['product'] = $record;
                $model['heading'] = self::heading($record);
                // The large SKU is already the first line of the product heading.
                $sku = preg_quote($record['sku'], '~');
                $label = preg_replace('~(?<![\p{L}\d])' . $sku . '(?![\p{L}\d])~iu', '', $model['heading']);
                if ($record['sku'] === '1F-2771' && $record['title'] === 'Шарикоподшипник CAT 1F-2771(1F2771)') {
                    $label = 'Шарикоподшипник Caterpillar';
                }
                $model['product_label'] = trim(preg_replace('/\s+/u', ' ', $label ?? '') ?? '');
                $model['related'] = $this->relatedProducts($record);
                $meta['title'] = ($record['seo_title'] ?? '') ?: $model['heading'];
                $meta['description'] = ($record['seo_description'] ?? '') !== ''
                    ? StorefrontSeo::clip(StorefrontSeo::text($record['seo_description']))
                    : (($record['short_description'] ?? '') !== ''
                        ? StorefrontSeo::productDescription($record, $record['short_description'])
                        : StorefrontSeo::productDescription($record, $record['full_description_html']));
                $meta['image'] = !empty($record['main_image_url'])
                    ? $this->seo->url($record['main_image_url']) : $this->seo->assetUrl($record['main_image'] ?? null);
                if ($meta['image'] === null) {
                    foreach ($record['images'] as $image) {
                        $meta['image'] = !empty($image['image_url'])
                            ? $this->seo->url($image['image_url']) : $this->seo->assetUrl($image['image'] ?? null);
                        if ($meta['image'] !== null) {
                            break;
                        }
                    }
                }
                $productName = trim($record['sku'] . ' ' . $model['product_label']);
                $graphs[] = $this->seo->product($record, $productName, $meta['canonical'], $meta['image']);
                break;
            case 'articles':
                $articlePage = $this->catalog->content('articles', null, $params['page']);
                $model += ['entries' => array_map(self::articleFields(...), $articlePage['items'])] + $articlePage;
                if (!$this->paginate($path, $params['page'], $model, $meta)) {
                    return null;
                }
                break;
            case 'article':
                $article = self::htmlFields($record);
                [$article['body_html'], $model['headings']] = self::articleBody($article['body_html'] ?? '');
                $model['content'] = $article;
                $model['relatedLinks'] = $this->articleCategoryLinks($record);
                foreach ($this->catalog->content('articles')['items'] as $candidate) {
                    if ($candidate['id'] !== $record['id']) {
                        $model['related'] = self::articleFields($candidate);
                        break;
                    }
                }
                $meta['title'] = ($record['seo_title'] ?? '') ?: $record['title'];
                $meta['description'] = ($record['seo_description'] ?? '') ?: (($record['excerpt'] ?? '') ?: $record['title']);
                $meta['image'] ??= $this->editorialImage($record['cover_image'] ?? null, $record['cover_image_path'] ?? null);
                $graphs[] = $this->seo->article($article, $site, $meta['canonical']);
                $graphs[] = $this->seo->breadcrumbs([$homeCrumb, ['Статьи', $this->seo->url('/articles')], [$record['title'], $meta['canonical']]]);
                break;
            case 'page':
                $slug = substr($path, 1);
                $model['slug'] = $slug;
                $model['content'] = self::htmlFields($record);
                if (isset(self::SELECTIONS[$slug])) {
                    [$title, $intro] = self::SELECTIONS[$slug];
                    $record['title'] = $model['content']['title'] = $model['content']['h1'] = $meta['title'] = $title;
                    $model['content']['intro'] = $meta['description'] = $intro;
                }
                if (self::archived($slug)) {
                    $meta['robots'] = 'noindex,follow';
                }
                break;
            case 'parts-list':
                $meta['title'] = $meta['title'] ?: 'Расчёт стоимости запчастей по списку';
                $meta['description'] = $meta['description'] ?: 'Вставьте артикулы из Excel или загрузите файл. Проверьте до 1000 строк и отправьте список запчастей на расчёт.';
                $meta['robots'] = 'noindex,nofollow';
                break;
            case 'request':
                $meta['robots'] = 'noindex,nofollow';
                break;
        }

        // Alternate grid sizes and shelf views are navigation preferences.
        if (($take && in_array($page, ['home','brand','catalog'], true))
            || ($page === 'home' && isset($rawParams['maker']))) {
            $meta['robots'] = 'noindex,follow';
            if ($params['page'] > 1 && $page !== 'home' && !$this->filtered($rawParams)) {
                $meta['canonical'] = $this->seo->url($path) . '?page=' . $params['page'] . '&take=' . $take;
            }
        }
        if ($page === 'catalog' && !$this->filtered($rawParams)) {
            $graphs[] = $this->seo->collection($record, $model['products'], $page, $meta['canonical']);
        }
        if (in_array($page, ['page', 'brands', 'articles', 'catalog', 'request', 'parts-list'], true)) {
            $label = $page === 'parts-list' ? 'Список запчастей' : (($record['title'] ?? '') ?: $meta['title']);
            if ($page !== 'catalog') $graphs[] = $this->seo->breadcrumbs([$homeCrumb, [$label, $meta['canonical']]]);
            if ($meta['description'] === '') {
                $meta['description'] = StorefrontSeo::clip($label . '. ' . StorefrontSeo::blockText($record['content'] ?? ''));
            }
        }
        if ($page !== 'home' && !empty($site['company_name'])) {
            if ($meta['title'] === '') {
                $meta['title'] = $site['company_name'];
            } elseif (mb_stripos($meta['title'], $site['company_name']) === false) {
                $meta['title'] .= ' | ' . $site['company_name'];
            }
        }
        $meta['description'] = StorefrontSeo::text($meta['description']);
        if (in_array($page, ['brand', 'category', 'catalog', 'product'], true)) {
            $this->navigationTrail($model, $page, $params, $record, $path);
            $origin = rtrim($this->seo->url('/'), '/');
            $graphs[] = $this->seo->breadcrumbs(array_map(
                static fn($link) => [$link[0], $origin . $link[1]], $model['trail']
            ));
        }
        $jsonLd = [];
        foreach (array_filter($graphs) as $graph) {
            $jsonLd[] = json_encode($graph, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
                | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        }

        return compact('page', 'params', 'model', 'site', 'navigation', 'meta', 'jsonLd') + ['status' => 200];
    }

    /** Qualify homonymous nodes by their nearest distinct branch, preserving the CMS label and slug. */
    private function navigationTrail(array &$model, string $page, array $params, array $record, string $path): void
    {
        $trail = [['Главная', '/'], ['Каталог', '/catalog']];
        $brand = match ($page) {
            'brand' => $record['slug'],
            'catalog' => $params['brand'] ?? '',
            'product' => $record['brand_slug'] ?? '',
            default => '',
        };
        $selected = match ($page) {
            'category' => $record['slug'],
            'catalog' => $params['category'] ?? '',
            'product' => $record['category']['slug'] ?? '',
            default => '',
        };
        if ($brand !== '' && ($entry = $this->find($model['brands'], $brand))) {
            $trail[] = [$entry['name'], '/brand/' . rawurlencode($brand)];
        }
        $index = array_column($model['categories'], null, 'slug');
        $branch = $seen = [];
        for ($key = $selected; isset($index[$key]) && !isset($seen[$key]); $key = $index[$key]['parent_slug'] ?? '') {
            $seen[$key] = true;
            $title = $index[$key]['title'];
            if ($page === 'category' && $key === $selected && self::partHeading($title)) {
                $title = $model['category']['h1'] ?: $title;
            }
            if (self::partHeading($title) && !($page === 'category' && $key === $selected)) continue;
            $url = $brand === '' ? '/category/' . rawurlencode($key)
                : '/catalog?' . http_build_query(['brand' => $brand, 'category' => $key]);
            $branch[] = [$title, $url];
        }
        $model['trail'] = array_merge($trail, array_reverse($branch));
        if ($page === 'product') $model['trail'][] = [$record['sku'], StorefrontSeo::encodePath($path)];
        $model['facet_categories'] = [];
        $model['branches'] = [];
        $model['expanded'] = $seen;
        foreach ($index as $key => $unit) {
            $counts = $model['menu_totals']['category'][$key] ?? [];
            $count = $brand === '' ? array_sum($counts) : ($counts[$brand] ?? 0);
            if ($brand !== '' && $count && !self::partHeading($unit['title']) && in_array($page, ['brand', 'catalog'], true)) {
                $model['branches'][$unit['parent_slug'] ?? ''][] = ['slug' => $key, 'title' => $unit['title']];
            }
            if (($page === 'catalog' && $key === $selected) ||
                (($unit['parent_slug'] ?? '') === $selected && $count && !self::partHeading($unit['title']))) {
                $model['facet_categories'][] = $unit;
            }
        }
        if ($page === 'catalog' && $brand !== '' && count($model['branches']) === 1 && isset($model['branches'][''])) {
            $model['facet_categories'] = $model['branches'][''];
        }
    }

    private static function partHeading(string $title): bool
    {
        return (bool) preg_match('~^[A-Z0-9]{1,6}-[0-9]{3,}:~i', trim($title));
    }

    private static function categoryCopy(array $record, array $categories, array $products): array
    {
        $bySlug = array_column($categories, null, 'slug');
        $label = static fn(array $item): string => rtrim($item['title'], '; ');
        $title = $label($record);
        if ($title === '9S-8009: 1 Заглушка с шестигранной резьбой 3') {
            $title = 'Заглушка с шестигранной резьбой 9S-8009';
        }
        if (empty($record['h1'])) {
            $matches = array_filter($categories, static fn(array $item): bool => $label($item) === $title);
            $node = $record;
            while (count($matches) > 1 && isset($bySlug[$node['parent_slug']])) {
                $node = $bySlug[$node['parent_slug']];
                $parent = $label($node);
                $title .= ' · ' . $parent;
                $matches = array_filter(array_map(static fn(array $item) => $bySlug[$item['parent_slug']] ?? null, $matches),
                    static fn(?array $item): bool => $item !== null && $label($item) === $parent);
                unset($bySlug[$node['slug']]);
            }
            $record['h1'] = $title;
        }
        if (empty($record['seo_description']) && empty($record['description'])) {
            $examples = array_map(static fn(array $row): string => trim($row['brand'] . ' ' . $row['sku']), array_slice($products, 0, 3));
            $record['seo_description'] = StorefrontSeo::clip(rtrim($record['h1'], '. ') . '. ' . ($examples
                ? 'В каталоге ' . implode(', ', $examples) . '. Выберите детали для расчёта стоимости и срока доставки.'
                : 'Пришлите артикул или модель техники и фото детали, чтобы проверить возможность поставки.'));
        }

        return $record;
    }

    private function homeItems(array $items, string $mode, array $slugs): array
    {
        if ($mode === 'selected') {
            $bySlug = array_column($items, null, 'slug');
            $selected = [];
            foreach ($slugs as $slug) if (isset($bySlug[$slug])) $selected[] = $bySlug[$slug];
            return $selected;
        }
        return $mode === 'auto_roots'
            ? array_values(array_filter($items, static fn(array $item): bool => empty($item['parent_slug']))) : $items;
    }

    private function homeBlocks(array $settings): array
    {
        $blocks = [];
        foreach (['hero', 'categories', 'products', 'brands', 'order', 'articles', 'sections'] as $order => $key) {
            $blocks[$key] = ['key' => $key, 'enabled' => true, 'sort_order' => $order * 10];
        }
        foreach ($settings as $block) if (isset($blocks[$block['key'] ?? ''])) $blocks[$block['key']] = $block;
        $blocks = array_values(array_filter($blocks, static fn(array $block): bool => $block['enabled']));
        usort($blocks, static fn(array $a, array $b): int => $a['sort_order'] <=> $b['sort_order']);
        return $blocks;
    }

    private function paginate(string $path, int $requested, array $listing, array &$meta): bool
    {
        if ($requested === 1) {
            return true;
        }
        if ($listing['page'] !== $requested || ($requested - 1) * $listing['limit'] >= $listing['total']) {
            return false;
        }
        if ($meta['canonical'] === $this->seo->url($path)) {
            $meta['canonical'] .= '?page=' . $requested;
        }
        $meta['description'] = rtrim($meta['description'] !== '' ? $meta['description'] : $meta['title'], '. ') . '. Страница ' . $requested . '.';
        $meta['title'] = ($meta['title'] === '' ? '' : $meta['title'] . ' · ') . 'Страница ' . $requested;

        return true;
    }

    private function brands(): array
    {
        return $this->brands ??= $this->catalog->brands();
    }

    private function categories(): array
    {
        return $this->categories ??= $this->catalog->categories();
    }

    private function find(array $items, string $slug): ?array
    {
        foreach ($items as $item) {
            if ($item['slug'] === $slug) {
                return $item;
            }
        }

        return null;
    }

    private static function positions(int $count): string
    {
        $tens = $count % 100;
        $last = $count % 10;
        if ($tens >= 11 && $tens <= 14) {
            return 'позиций';
        }

        return match (true) { $last === 1 => 'позиция', $last >= 2 && $last <= 4 => 'позиции', default => 'позиций' };
    }

    private static function slug(string $value): bool
    {
        return mb_strlen($value) <= 160 && preg_match('/^[\p{L}\p{N}][\p{L}\p{N}_-]*$/uD', $value) === 1;
    }

    private function params(array $raw): array
    {
        $params = ['page' => 1];
        foreach (['q', 'brand', 'category', 'article', 'import'] as $key) {
            if (isset($raw[$key]) && is_string($raw[$key]) && mb_check_encoding($raw[$key], 'UTF-8')) {
                $params[$key] = mb_substr(trim($raw[$key]), 0, 512);
            }
        }
        foreach (['availability' => Catalog::AVAILABILITY, 'partType' => Catalog::PART_TYPES,
                  'budget' => ['under5', '5to25', 'over25', 'quote'], 'sort' => ['popular', 'title', 'price_asc', 'price_desc']] as $key => $values) {
            if (in_array($raw[$key] ?? null, $values, true)) {
                $params[$key] = $raw[$key];
            }
        }
        $page = $raw['page'] ?? '';
        if (is_string($page) && preg_match('/^\d{1,16}$/D', $page)) {
            $params['page'] = max(1, min(1000000, (int) $page));
        }

        return $params;
    }

    private function filtered(array $params): bool
    {
        foreach (['q', 'brand', 'category', 'availability', 'partType', 'budget', 'sort'] as $key) {
            if (isset($params[$key]) && $params[$key] !== '') {
                return true;
            }
        }

        return false;
    }

    private static function heading(array $product): string
    {
        $title = $product['title'];
        preg_match_all('~[A-Z0-9А-ЯЁ]+(?:[-./][A-Z0-9А-ЯЁ]+)*~u', mb_strtoupper($title), $tokens);
        $tokens = array_map(CatalogInput::normalize(...), $tokens[0]);
        $parts = [$title];
        foreach ([$product['brand'], $product['sku']] as $identity) {
            $normalized = CatalogInput::normalize($identity);
            $found = false;
            foreach ($tokens as $start => $_) {
                $candidate = '';
                for ($end = $start; isset($tokens[$end]) && strlen($candidate) < strlen($normalized); $end++) {
                    $candidate .= $tokens[$end];
                    if ($candidate === $normalized) {
                        $found = true;
                        break 2;
                    }
                }
            }
            if ($identity !== '' && !$found) {
                $parts[] = $identity;
            }
        }

        return implode(' ', $parts);
    }

    private function relatedProducts(array $product): array
    {
        $seen = [$product['id']];
        foreach ($product['relations'] as $relation) {
            $seen[] = $relation['product']['id'];
        }
        $scope = !empty($product['category']['slug']) ? ['category' => $product['category']['slug']]
            : (!empty($product['brand_slug']) ? ['brand' => $product['brand_slug']] : []);
        $result = $this->catalog->products($scope + ['limit' => 5], includeTotal: false);
        $candidates = array_filter($result['products'], static fn(array $item): bool => !in_array($item['id'], $seen, true));

        return array_slice(array_values($candidates), 0, 4);
    }

    private static function articleFields(array $record): array
    {
        return self::htmlFields(StorefrontCopy::article($record));
    }

    private static function htmlFields(array $record): array
    {
        $record['body_html'] = is_string($record['content'] ?? null) ? $record['content'] : '';
        $record['cover_url'] = EditorialDefaults::imageUrl($record['cover_image_path'] ?? null);
        $record['cover_card'] = PhotoSize::url($record['cover_url'], PhotoSize::CARD);
        $record['cover_page'] = PhotoSize::url($record['cover_url'], PhotoSize::PAGE);
        if (!is_array($record['sections'] ?? null)) {
            $record['sections'] = [];
        }
        $record['sections'] = array_values(array_filter($record['sections'], 'is_array'));
        foreach ($record['sections'] as &$section) {
            $section['text_html'] = is_string($section['text'] ?? null) ? $section['text'] : '';
            $section['image_url'] = PhotoSize::url(EditorialDefaults::imageUrl($section['image_path'] ?? null), PhotoSize::PAGE);
        }
        unset($section);

        return $record;
    }

    private function editorialImage(mixed $uuid, mixed $path): ?string
    {
        $image = EditorialDefaults::imageUrl($path);
        return $image === null ? $this->seo->assetUrl($uuid) : $this->seo->url($image);
    }

    private static function articleBody(string $html): array
    {
        if (preg_match_all('/<h[2-6]\b/i', $html) < 2) {
            return [$html, []];
        }
        $document = new DOMDocument();
        $document->loadHTML('<!doctype html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $body = $document->getElementsByTagName('body')->item(0);
        $headings = [];
        $ids = [];
        foreach ($body->getElementsByTagName('*') as $element) {
            if (!preg_match('/^h([2-6])$/D', $element->tagName, $match)) {
                continue;
            }
            $label = trim($element->textContent);
            if ($label === '') {
                continue;
            }
            $id = CatalogInput::slugify($label) ?: 'section';
            $ids[$id] = ($ids[$id] ?? 0) + 1;
            $id = 'article-' . $id . '-' . $ids[$id];
            $element->setAttribute('id', $id);
            $headings[] = ['id' => $id, 'title' => $label, 'level' => (int) $match[1]];
        }
        if (count($headings) < 4 && (count($headings) < 2 || mb_strlen($html) < 6000)) {
            return [$html, []];
        }
        $bodyHtml = '';
        foreach ($body->childNodes as $child) {
            $bodyHtml .= $document->saveHTML($child);
        }

        return [$bodyHtml, $headings];
    }

    private function articleCategoryLinks(array $article): array
    {
        $categories = $article['related_categories'] ?? [];
        if (!is_array($categories)) {
            return [];
        }
        $links = [];
        foreach ($this->categories() as $category) {
            if (in_array($category['id'], $categories, true)) {
                $links[] = ['title' => $category['title'], 'href' => $this->seo->url('/category/' . $category['slug'])];
            }
        }

        return $links;
    }
}
