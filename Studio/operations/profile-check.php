<?php
declare(strict_types=1);
// Render public metadata against an alternate origin in memory. Never contact that origin or change settings.
use Cmteh\{Catalog,Database,StorefrontPages,StorefrontSeo};
if (PHP_SAPI !== 'cli' || $argc !== 3 || !in_array($argv[2], ['test','preview'], true)) exit(2);
try {
    require $argv[1];
    if (!in_array(parse_url(HTTP_SERVER, PHP_URL_HOST), ['test.cmteh.ru','127.0.0.1','localhost'], true)) exit(2);
    foreach (['Database','Catalog','StorefrontPages','StorefrontSeo'] as $name) require_once DIR_EXTENSION."cmteh/system/$name.php";
    $db = Database::connectFromOpenCart();
    $db->exec('SET SESSION TRANSACTION READ ONLY');
    $origin = $argv[2] === 'preview' ? 'https://cmteh.ru' : Database::siteUrl();
    $catalog = new Catalog($db, DB_PREFIX);
    $seo = new StorefrontSeo($origin, $catalog);
    $views = new StorefrontPages($catalog, $origin);
    $read = static function(string $path) use ($seo,$origin): array {
        $xml = $seo->sitemap($path);
        if (!$xml || !preg_match_all('~<loc>([^<]+)</loc>~', $xml, $matches)) throw new RuntimeException();
        foreach ($matches[1] as $url) if (!str_starts_with($url, $origin.'/')) throw new RuntimeException();
        return array_map(static fn($url) => substr($url, strlen($origin)), $matches[1]);
    };
    $paths = [];
    foreach ($read('/sitemap.xml') as $chunk) {
        foreach ($read($chunk) as $path) {
            if (isset($paths[$path]) || in_array($path, ['/request','/parts-list'], true)) throw new RuntimeException();
            $paths[$path] = true;
        }
    }
    $counts = ['products'=>0, 'categories'=>0, 'brands'=>0];
    $sample = ['/', '/catalog', '/contacts', '/request'];
    foreach (['product','category','brand'] as $type) {
        $items = array_filter(array_keys($paths), static fn($p) => str_starts_with($p, '/'.$type.'/'));
        $counts[$type === 'category' ? 'categories' : $type.'s'] = count($items);
        if (!$items) throw new RuntimeException();
        $sample[] = rawurldecode(reset($items));
    }
    foreach ($sample as $path) {
        $view = $views->view($path, []);
        if (!$view || $view['meta']['canonical'] !== $seo->url($path)
            || str_contains($view['meta']['robots'] ?? '', 'noindex') !== ($path === '/request')) throw new RuntimeException();
        if ($argv[2] === 'preview' && str_contains(implode('', $view['jsonLd']), 'test.cmteh.ru')) throw new RuntimeException();
    }
    $totals = $catalog->menuTotals()['category'];
    $labels = [];
    $empty = $single = 0;
    foreach ($catalog->categories() as $row) {
        $n = array_sum($totals[$row['slug']] ?? []);
        $empty += (int)($n === 0);
        $single += (int)($n === 1);
        $labels[trim($row['title'])][] = $row['slug'];
    }
    $site = $catalog->content('site') ?? [];
    echo json_encode($counts + ['urls'=>count($paths), 'empty'=>$empty,'single'=>$single,
        'repeated_category_labels'=>count(array_filter($labels, static fn($a)=>count($a)>1)),
        'metrika_configured'=>!empty($site['yandex_metrika_id']), 'profile'=>$argv[2],
        'verified_views'=>count($sample)], JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'Profile check stopped at '.basename($e->getFile()).' line '.$e->getLine().PHP_EOL);
    exit(1);
}
