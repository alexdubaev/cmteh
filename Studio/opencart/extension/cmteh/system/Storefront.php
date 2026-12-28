<?php

declare(strict_types=1);

namespace Cmteh;

use Opencart\System\Engine\Registry;
use Opencart\System\Library\Response;
use PDO;
use Throwable;

require_once __DIR__ . '/Catalog.php';
require_once __DIR__ . '/Lead.php';
require_once __DIR__ . '/Quote.php';
require_once __DIR__ . '/StorefrontPages.php';
require_once __DIR__ . '/StorefrontSeo.php';

final class Storefront
{
    private const LEAD_BYTES = 512000;
    /** Listings whose ?page=N past the end redirects to the last page. */
    private const LISTING = '~^/(?:catalog|articles|brand/[^/]+|category/[^/]+)$~D';
    private const LEGACY_BRAND_PAGE = 20;
    private const HTML_CACHE = 'public, max-age=60, stale-while-revalidate=300';
    private const FILE_CACHE = 'public, max-age=3600';
    private const ICONS = ['/favicon.ico' => ['favicon.ico', 'image/x-icon'], '/apple-touch-icon.png' => ['apple-touch-icon.png', 'image/png']];
    // Real sources only: own origin, Yandex Metrika / Google tag (analytics.js), Yandex Maps iframe (CatalogInput::yandexMapEmbed).
    private const CSP = "default-src 'self'; script-src 'self' https://mc.yandex.ru https://yastatic.net https://www.googletagmanager.com; "
        . "style-src 'self' 'unsafe-inline'; img-src 'self' data: https://mc.yandex.ru https://mc.yandex.com https://*.google-analytics.com "
        . "https://*.googletagmanager.com; font-src 'self'; connect-src 'self' https://mc.yandex.ru https://mc.yandex.com "
        . "https://*.google-analytics.com https://*.analytics.google.com https://*.googletagmanager.com; "
        . "frame-src https://yandex.ru https://www.yandex.ru https://api-maps.yandex.ru; frame-ancestors 'self'; base-uri 'self'; "
        . "form-action 'self'; object-src 'none'";

    private readonly Response $response;
    private readonly array $server;
    private ?PDO $database = null;
    private ?Catalog $catalog = null;
    private ?StorefrontPages $pages = null;
    private ?string $corsOrigin = null;

    private function __construct(private readonly Registry $registry)
    {
        $this->response = $registry->get('response');
        // OpenCart HTML-escapes server values, which changes raw URI query delimiters.
        $this->server = $_SERVER;
    }

    public static function dispatch(Registry $registry): void
    {
        $storefront = new self($registry);
        $storefront->releaseSession();
        $storefront->run();
    }

    /**
     * The storefront keeps no server state (the cart lives in localStorage), so the OpenCart session started by
     * startup/session is neither written back nor garbage-collected here, and its cookies are not sent.
     * Expired rows are removed by bin/clean-sessions.php from cron. The admin keeps the core session untouched.
     */
    private function releaseSession(): void
    {
        $config = $this->registry->get('config');
        // Session::gc() reads the divisor on shutdown: no DELETE + OPTIMIZE TABLE on visitor requests.
        $config?->set('session_divisor', PHP_INT_MAX);
        $config?->set('session_probability', 1);
        $session = $this->registry->get('session');
        if (is_object($session)) {
            try {
                // An empty id makes Session::close() skip the REPLACE INTO oc_session.
                \Closure::bind(static function (object $session): void { $session->session_id = ''; }, null, $session::class)($session);
            } catch (Throwable) {
            }
        }
        header_register_callback(function (): void {
            // Preserve only OpenCart's marketing attribution cookie. Session and other
            // core cookies stay suppressed; a response with attribution is not shared.
            $trackingCookies = array_values(array_filter(headers_list(), static fn(string $header): bool =>
                preg_match('/^Set-Cookie:\s*tracking=/i', $header) === 1));
            foreach (['Set-Cookie', 'X-Powered-By', 'Expires', 'Pragma', 'Access-Control-Allow-Origin', 'Access-Control-Allow-Credentials',
                'Access-Control-Max-Age', 'Access-Control-Allow-Headers', 'Access-Control-Allow-Methods'] as $name) {
                header_remove($name);
            }
            foreach ($trackingCookies as $cookie) {
                header($cookie, false);
            }
            if ($trackingCookies) {
                header('Cache-Control: private, no-store');
            }
            if ($this->corsOrigin !== null) {
                header('Access-Control-Allow-Origin: ' . $this->corsOrigin);
                header('Access-Control-Allow-Methods: POST');
                header('Vary: Origin', false);
            }
        });
    }

    private function run(): void
    {
        $uri = (string) ($this->server['REQUEST_URI'] ?? '');
        $method = (string) ($this->server['REQUEST_METHOD'] ?? 'GET');
        [$raw, $query] = array_pad(explode('?', $uri, 2), 2, '');
        $path = StorefrontSeo::path($raw);

        try {
            if ($path === null) {
                $this->renderError(404);
                return;
            }
            if ($path === '/_cmteh_platform' && $raw === $uri && $method === 'GET'
                && getenv('CMTEH_LOCAL_SMOKE') === '1') {
                Database::privateDir();
                $this->db()->query('SELECT 1')->fetchColumn();
                $this->json(200, ['opencart' => true, 'mysql' => true, 'private_storage' => true]);
                return;
            }
            parse_str($query, $params);

            if (in_array($path, ['/api/lead', '/api/lead/warehouse'], true) && $raw === $path) {
                $this->lead($method, $path === '/api/lead/warehouse');
                return;
            }
            if (in_array($path, ['/api/quote', '/api/list-check'], true) && $raw === $path) {
                $this->quoteRequest($path, $method);
                return;
            }
            if (!in_array($method, ['GET', 'HEAD'], true)) {
                $this->json(405, ['error' => 'Метод не поддерживается.'], ['Allow' => 'GET, HEAD']);
                return;
            }
            if (isset(StorefrontPages::SUCCESSORS[$path]) && $this->exists(StorefrontPages::SUCCESSORS[$path])) {
                $this->redirect(StorefrontPages::SUCCESSORS[$path]);
                return;
            }
            if ($path === '/index.php' || isset($params['route']) || isset($params['_route_'])) {
                $this->renderError(404);
                return;
            }
            if ($query !== '' && CatalogInput::isLegacyQueryScope($path)
                && ($path !== '/' || array_key_exists('page', $params))) {
                $sourceQuery = CatalogInput::legacyRouteQuery($path, $query);
                if ($sourceQuery === null) {
                    $this->renderError(404);
                    return;
                }
                $route = $this->catalog()->routes($path . '?' . $sourceQuery);
                if (($route['status'] ?? null) === 301 && $route['target'] !== $path && $this->exists($route['target'])) {
                    $this->redirect($this->successor($route['target']));
                    return;
                }
                $brandPage = $route === null ? $this->legacyBrandPage($path, $sourceQuery) : null;
                if ($brandPage !== null) {
                    $this->redirect($brandPage);
                    return;
                }
                $this->renderError(($route['status'] ?? null) === 410 ? 410 : 404);
                return;
            }
            if ($path === '/favicon.ico' || $path === '/apple-touch-icon.png') {
                $this->icon($path);
                return;
            }
            if ($path === '/download/company') {
                $pdf = file_get_contents(__DIR__ . '/../catalog/view/assets/studio/cmteh-company.pdf');
                if ($pdf === false) {
                    $this->renderError(404);
                    return;
                }
                $this->send(200, 'application/pdf', $pdf, [
                    'Content-Disposition' => 'attachment; filename="CMTEH.pdf"',
                    'X-Robots-Tag' => 'noindex',
                ], self::FILE_CACHE);
                return;
            }
            if ($path === '/llms.txt') {
                $this->send(200, 'text/plain; charset=utf-8', $this->llms(), [], self::FILE_CACHE);
                return;
            }
            if (preg_match('~^/([a-f0-9]{32})\.txt$~D', $path, $match)) {
                $key = self::indexNowKey();
                if ($key !== null && hash_equals($key, $match[1])) {
                    $this->send(200, 'text/plain; charset=utf-8', $key, [], self::FILE_CACHE);
                } else {
                    $this->renderError(404);
                }
                return;
            }
            $encoded = StorefrontSeo::encodePath($path);
            if ($raw !== $encoded) {
                $target = $this->target($path);
                if ($target !== null) {
                    $suffix = $query !== '' && !preg_match('/[\x00-\x20\x7f]/', $query) ? '?' . $query : '';
                    $this->redirect($target . ($target === $encoded ? $suffix : ''));
                } elseif (($this->catalog()->routes($path)['status'] ?? null) === 410) {
                    $this->renderError(410);
                } else {
                    $this->renderError(404);
                }
                return;
            }
            if ($path === '/api/warehouse-offers' || $path === '/api/product-prices') {
                $ids = $params['ids'] ?? null;
                if (!is_array($ids) || !array_is_list($ids) || !$ids || count($ids)>100
                    || array_filter($ids, static fn($id): bool => !is_string($id) || $id==='' || !mb_check_encoding($id, 'UTF-8') || mb_strlen($id)>160 || preg_match('/[\\x00-\\x1F\\x7F]/', $id))) {
                    $this->json(400, ['error'=>'Проверьте список товаров.']);
                    return;
                }
                $withPhotos = ($params['photos'] ?? null) === '1';
                $data = $path === '/api/warehouse-offers'
                    ? $this->catalog()->publicWarehouseOffers($ids)
                    : (object) array_map(static fn(array $product): array => array_intersect_key($product, array_flip([
                        'id', 'sku', 'title', 'slug', 'brand', 'price', 'currency', 'price_status', 'inventory_managed',
                        ...($withPhotos ? ['main_image', 'main_image_card', 'main_image_url', 'availability_status'] : []),
                    ])), $this->catalog()->selectedProducts($ids));
                $this->json(200, ['data' => $data], cache: 'no-store');
                return;
            }
            if ($path === '/api/search') {
                $this->search($params);
                return;
            }
            if ($path === '/api/health') {
                $this->catalog()->indexableCount();
                $this->json(200, ['ok' => true, 'source' => 'opencart']);
                return;
            }
            if ($path === '/robots.txt') {
                // Clean-param (Yandex): tracking tags everywhere; sort and filter parameters of /catalog (pagination stays crawlable).
                $this->send(200, 'text/plain; charset=utf-8', "User-agent: *\nAllow: /\nAllow: /api/assets/\nDisallow: /api/\nDisallow: /admin/\n"
                    . "Clean-param: utm_source&utm_medium&utm_campaign&utm_content&utm_term&yclid&gclid&from&mod_id\n"
                    . "Clean-param: sort&availability&partType&brand&q /catalog\n"
                    . 'Sitemap: ' . Database::siteUrl() . "/sitemap.xml\n", [], self::FILE_CACHE);
                return;
            }
            if ($path === '/sitemap' || $path === '/sitemap.xml' || str_starts_with($path, '/sitemaps/')) {
                $document = (new StorefrontSeo(Database::siteUrl(), $this->catalog()))->sitemap($path === '/sitemap' ? '/sitemap.xml' : $path);
                if ($document === null) {
                    $this->renderError(404);
                } else {
                    $this->send(200, 'application/xml; charset=utf-8', $document, [], self::FILE_CACHE);
                }
                return;
            }
            if (str_starts_with($path, '/api/assets/')) {
                $asset = $this->catalog()->asset(substr($path, strlen('/api/assets/')));
                if ($asset !== null && $this->stream($asset, $method === 'HEAD')) {
                    return;
                }
                $this->missing($path);
                return;
            }

            if (array_key_exists('page', $params)) {
                $page = is_string($params['page']) && preg_match('/^[0-9]{1,16}$/D', $params['page']) ? (int) $params['page'] : 0;
                if ($page <= 1 || $params['page'] !== (string) $page) {
                    // ?page=0, -1, 1, 01, page[]= → the canonical address of the same listing.
                    $canonical = $page > 1 ? ['page' => (string) $page] + $params : array_diff_key($params, ['page' => true]);
                    $this->redirect(StorefrontSeo::encodePath($path) . ($canonical ? '?' . http_build_query($canonical, '', '&', PHP_QUERY_RFC3986) : ''));
                    return;
                }
            }

            $searchSubmission = $path === '/catalog' && $method === 'GET' && array_keys($params) === ['q'] && is_string($params['q']);
            $openSingleResult = $searchSubmission && ($this->server['HTTP_X_CMTEH_NAVIGATION'] ?? '') === 'single-product';
            $view = $path === '/parts-list' ? $this->pages()->partsList()
                : $this->pages()->view($path, $params, $openSingleResult);
            if ($view !== null) {
                $headers = $searchSubmission ? ['Vary' => 'X-Cmteh-Navigation'] : [];
                if (isset($view['resolvedProductPath'])) $headers['Content-Location'] = $view['resolvedProductPath'];
                $modified = $view['model']['product']['date_modified'] ?? null;
                if (is_string($modified) && ($time = strtotime($modified . ' UTC')) !== false && $time > 0) {
                    $headers['Last-Modified'] = gmdate('D, d M Y H:i:s', $time) . ' GMT';
                }
                // Request and parts-list pages carry forms; the HTML itself is not personal, but is always revalidated.
                $cache = in_array($path, ['/request', '/parts-list'], true) ? 'no-cache' : self::HTML_CACHE;
                // Limit the presentation switch to the local storefront.
                if ($path === '/' && getenv('CMTEH_LOCAL_SMOKE') === '1'
                    && in_array($params['studio'] ?? '', ['shift', 'axis', 'desk'], true)) {
                    $view['studio'] = $params['studio'];
                }
                $this->render(200, $view, $headers, $cache);
            } elseif (($last = $this->lastPage($path, $params)) !== null) {
                $this->redirect(StorefrontSeo::encodePath($path) . ($last > 1 ? '?page=' . $last : ''));
            } else {
                $this->missing($path);
            }
        } catch (Throwable $error) {
            error_log('CMTEH storefront failed (' . get_class($error) . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . ')');
            if ($path === '/api/search') {
                $this->json(502, ['error' => 'Поиск временно недоступен.']);
            } elseif ($path === '/api/health') {
                $this->json(503, ['ok' => false, 'source' => 'opencart']);
            } elseif (str_starts_with($path ?? '', '/api/')) {
                $this->json(503, ['error' => 'Сервис временно недоступен.']);
            } else {
                $this->renderError(503);
            }
        }
    }

    private function db(): PDO
    {
        return $this->database ??= Database::connectFromOpenCart();
    }

    private function catalog(): Catalog
    {
        $config = $this->registry->get('config');

        return $this->catalog ??= new Catalog(
            $this->db(),
            DB_PREFIX,
            (int) ($config->get('config_language_id') ?: 1),
            (int) $config->get('config_store_id'),
            Database::privateDir()
        );
    }

    private function pages(): StorefrontPages
    {
        return $this->pages ??= new StorefrontPages($this->catalog(), Database::siteUrl());
    }

    private function search(array $params): void
    {
        if (isset($params['q']) && !is_string($params['q'])) {
            $this->json(400, ['error' => 'Некорректный поисковый запрос.']);
            return;
        }
        $q = trim($params['q'] ?? '');
        if (!mb_check_encoding($q, 'UTF-8')) {
            $this->json(400, ['error' => 'Некорректный поисковый запрос.']);
            return;
        }
        $length = mb_strlen($q);
        $mode = $params['mode'] ?? null;
        if ($length < 2) {
            $this->json(200, ['data' => [], 'meta' => ['total' => 0]]);
            return;
        }
        if ($length > 64 || ($mode !== null && $mode !== 'suggestions')) {
            $this->json(400, ['error' => $length > 64 ? 'Слишком длинный поисковый запрос.' : 'Некорректный режим поиска.']);
            return;
        }
        $suggestions = $mode === 'suggestions';
        $result = $this->catalog()->products(['q' => $q, 'limit' => $suggestions ? 6 : 10], includeTotal: !$suggestions);
        $meta = ['total' => $result['total']];
        if (!$suggestions && $result['partial']) {
            $meta['partial'] = true;
        }
        $this->json(200, ['data' => $result['products'], 'meta' => $meta], cache: 'private, max-age=15');
    }

    private function lead(string $method, bool $warehouse = false): void
    {
        if ($method !== 'POST') {
            $this->json(405, ['error' => 'Метод не поддерживается.'], ['Allow' => 'POST']);
            return;
        }
        $origin = $this->server['HTTP_ORIGIN'] ?? null;
        if (!$this->trustedOrigin($origin)) {
            $this->json(403, ['error' => 'Отправьте заявку с витрины.']);
            return;
        }
        $contentType = (string) ($this->server['CONTENT_TYPE'] ?? '');
        if (strtolower(trim(explode(';', $contentType, 2)[0])) !== 'application/json') {
            $this->json(415, ['error' => 'Отправьте заявку в формате JSON.']);
            return;
        }
        $contentLength = (string) ($this->server['CONTENT_LENGTH'] ?? '');
        if (ctype_digit($contentLength) && (int) $contentLength > self::LEAD_BYTES) {
            $this->json(413, ['error' => 'Заявка слишком большая.']);
            return;
        }
        $raw = file_get_contents('php://input', false, null, 0, self::LEAD_BYTES + 1);
        if ($raw === false) {
            $this->json(400, ['error' => 'Не удалось прочитать заявку.']);
            return;
        }
        $config = $this->registry->get('config');
        $lead = new Lead($this->db(), DB_PREFIX, (int) $config->get('config_store_id'), (int) ($config->get('config_language_id') ?: 1));
        $headers = ['content-type' => $contentType, 'origin' => $origin];
        $address = $this->clientAddress();
        $this->accept('lead', static fn() => $warehouse
            ? $lead->submitWarehouse($raw, $address, $headers) : $lead->submit($raw, $address, $headers));
    }

    /** Keep the commit and receipt on the same side of a coordinated checkpoint.
     * Each submission holds a shared lock, so independent buyers can still submit in parallel.
     */
    private function accept(string $kind, callable $submit): void
    {
        $private = Database::privateDir();
        $registry = $private . '/manager-numbers.sqlite';
        $guard = $private . '/submission.lock';
        $local = in_array(parse_url(Database::siteUrl(), PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true);
        $lock = is_link($guard) ? false : @fopen($guard, 'c');
        try {
            if (!$lock || !flock($lock, LOCK_SH | LOCK_NB) || is_link($registry)
                || (!$local && (!is_file($registry) || !is_writable($registry)))) {
                $this->json(503, ['message' => 'Приём заявок временно приостановлен. Повторите отправку через минуту.'], ['Retry-After' => '60']);
                return;
            }
            // Refuse a known busy or broken receipt store before committing a new request.
            // Release promptly so a slow MySQL write never blocks another receipt or the worker.
            if (is_file($registry)) {
                try {
                    $probe = new PDO('sqlite:' . $registry, null, null, [PDO::ATTR_TIMEOUT => 2]);
                    $probe->exec('BEGIN IMMEDIATE');
                    $probe->query('SELECT request_key, number FROM requests LIMIT 0')->closeCursor();
                    $probe->exec('ROLLBACK');
                } catch (Throwable $e) {
                    $this->json(503, ['message' => 'Не удалось проверить нумерацию заявок. Повторите отправку через минуту.'], ['Retry-After' => '60']);
                    return;
                } finally {
                    unset($probe);
                }
            }
            $this->submissionResponse($kind, $submit());
        } finally {
            if ($lock) fclose($lock);
        }
    }

    /** Resolve the public receipt against the mail worker's private, idempotent registry. */
    private function submissionResponse(string $kind, array $result): void
    {
        if ($result['status'] === 200 && isset($result['body']['id'])) {
            try {
                $path = Database::privateDir() . '/manager-numbers.sqlite';
                $local = in_array(parse_url(Database::siteUrl(), PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true);
                if (is_link($path) || (!$local && !is_file($path))) {
                    throw new \RuntimeException('Receipt registry unavailable.');
                }
                $db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_TIMEOUT => 5]);
                if ($local) {
                    $db->exec('CREATE TABLE IF NOT EXISTS requests(number INTEGER PRIMARY KEY AUTOINCREMENT, request_key TEXT NOT NULL UNIQUE)');
                }
                $key = $kind . '/' . $result['body']['id'];
                $db->prepare('INSERT INTO requests(request_key) SELECT ? WHERE NOT EXISTS (SELECT 1 FROM requests WHERE request_key=?)')
                    ->execute([$key, $key]);
                $read = $db->prepare('SELECT number FROM requests WHERE request_key=?');
                $read->execute([$key]);
                $number = (int)$read->fetchColumn();
                if ($number < 1) throw new \RuntimeException('Missing receipt.');
                $result['body']['number'] = 'СМТ-' . $number;
            } catch (Throwable $e) {
                // Submission committed. The same request_key will replay the existing record.
                $this->json(503, ['message' => 'Заявка сохранена. Чтобы получить номер, повторите отправку без изменений. Дубликат не создастся.']);
                return;
            }
        }
        $this->json($result['status'], $result['body'], $result['headers'] ?? []);
    }

    private function missing(string $path): void
    {
        $route = $this->legacyRoute($path);
        if (($route['status'] ?? null) === 301 && $route['target'] !== $path && $this->exists($route['target'])) {
            $this->redirect($this->successor($route['target']));
            return;
        }
        $this->renderError(($route['status'] ?? null) === 410 ? 410 : 404);
    }

    private function quoteRequest(string $path, string $method): void
    {
        if ($method !== 'POST') { $this->json(405, ['error' => 'Метод не поддерживается.'], ['Allow' => 'POST']); return; }
        if (!$this->trustedOrigin($this->server['HTTP_ORIGIN'] ?? null)) {
            $this->json(403, ['error' => 'Отправьте список с витрины.']); return;
        }
        $type = (string) ($this->server['CONTENT_TYPE'] ?? '');
        if (strtolower(trim(explode(';', $type, 2)[0])) !== 'application/json') {
            $this->json(415, ['error' => 'Отправьте список в формате JSON.']); return;
        }
        $limit = $path === '/api/quote' ? Quote::JSON_BYTES : 1048576;
        $length = (string) ($this->server['CONTENT_LENGTH'] ?? '');
        if (ctype_digit($length) && (int) $length > $limit) { $this->json(413, ['error' => 'Список слишком большой.']); return; }
        $raw = file_get_contents('php://input', false, null, 0, $limit + 1);
        if ($raw === false || strlen($raw) > $limit) { $this->json(413, ['error' => 'Список слишком большой.']); return; }
        if ($path === '/api/quote') {
            $this->accept('quote', fn() => (new Quote($this->db(), DB_PREFIX))
                ->submit($raw, $this->clientAddress(), ['content-type' => $type]));
            return;
        }
        $limited = (new Quote($this->db(), DB_PREFIX))->listCheckLimit($this->clientAddress());
        if ($limited !== null) {
            $this->json($limited['status'], $limited['body'], $limited['headers'] ?? []); return;
        }
        try {
            $body = json_decode($raw, false, 16, JSON_THROW_ON_ERROR);
            if (!$body instanceof \stdClass || !isset($body->rows) || !is_array($body->rows)) { throw new \InvalidArgumentException('Проверьте список.'); }
            $rows = array_map(static function ($row): array {
                if (!$row instanceof \stdClass) { throw new \InvalidArgumentException('Проверьте строки списка.'); }
                return (array) $row;
            }, $body->rows);
            $this->json(200, $this->catalog()->checkList($rows));
        } catch (\JsonException | \InvalidArgumentException $e) { $this->json(400, ['error' => 'Проверьте список: до 1000 строк, артикул и количество.']); }
    }

    private function target(string $path): ?string
    {
        if ($this->exists($path)) {
            return StorefrontSeo::encodePath($path);
        }
        $route = $this->legacyRoute($path);

        return ($route['status'] ?? null) === 301 && $route['target'] !== $path && $this->exists($route['target'])
            ? $this->successor($route['target']) : null;
    }

    private function successor(string $target): string
    {
        $successor = StorefrontPages::SUCCESSORS[$target] ?? null;
        return $successor && $this->exists($successor) ? $successor : StorefrontSeo::encodePath($target);
    }

    private function legacyRoute(string $path): ?array
    {
        return $this->catalog()->routes($path) ?? match ($path) {
            '/page/Доставка' => ['status' => 301, 'target' => '/delivery'],
            default => null,
        };
    }

    private function exists(?string $path): bool
    {
        if ($path === null || !StorefrontSeo::validPath($path)) {
            return false;
        }
        if (str_starts_with($path, '/api/assets/')) {
            return $this->catalog()->asset(substr($path, strlen('/api/assets/'))) !== null;
        }
        if (in_array($path, ['/robots.txt', '/sitemap', '/sitemap.xml', '/sitemaps/static.xml', '/api/search',
            '/api/health', '/api/product-prices', '/parts-list', '/llms.txt', '/favicon.ico', '/apple-touch-icon.png'], true)) {
            return true;
        }
        if (preg_match('~^/sitemaps/products-(0|[1-9][0-9]{0,8})\.xml$~D', $path, $matches)) {
            return (int) $matches[1] < (int) ceil($this->catalog()->indexableCount() / 1000);
        }

        return $this->pages()->record($path) !== null;
    }

    private function stream(array $asset, bool $head): bool
    {
        if (!in_array($asset['mime'], Catalog::MEDIA_TYPES, true)) {
            return false;
        }
        $file = @fopen($asset['path'], 'rb');
        if ($file === false) {
            return false;
        }
        try {
            $size = fstat($file)['size'] ?? null;
            $name = $asset['filename'] ?: 'download';
            $disposition = $asset['mime'] === 'application/pdf' ? 'attachment' : 'inline';
            header('Content-Type: ' . $asset['mime']);
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
            header("Content-Disposition: $disposition; filename*=UTF-8''" . rawurlencode($name));
            if (is_int($size)) {
                header('Content-Length: ' . $size);
            }
            if (!$head) {
                fpassthru($file);
            }
        } finally {
            fclose($file);
        }

        return true;
    }

    private function render(int $status, array $view, array $headers = [], string $cache = 'no-store'): void
    {
        $view['localConcepts'] = getenv('CMTEH_LOCAL_SMOKE') === '1'
            && in_array(parse_url(Database::siteUrl(), PHP_URL_HOST), ['localhost','127.0.0.1','[::1]'], true);
        $html = $this->registry->get('load')->view('extension/cmteh/storefront/layout', $view);
        $this->send($status, 'text/html; charset=utf-8', $html, $headers, $cache);
    }

    private function renderError(int $status): void
    {
        $title = $status >= 500 ? 'Витрина временно недоступна' : 'Страница не найдена';
        $chrome = ['model' => [], 'site' => [], 'navigation' => []];
        try {
            // The same header, menu, contacts and footer as a regular page (brands page: no product listing).
            $view = $this->pages()->view('/brands', []);
            if ($view !== null) {
                $chrome = [
                    'model' => array_intersect_key($view['model'], array_flip(['brands', 'categories', 'menu_totals', 'home'])),
                    'site' => $view['site'], 'navigation' => $view['navigation'],
                ];
            }
        } catch (Throwable) {
            // Database unavailable: the layout below still renders, without contacts and menu.
        }
        try {
            $this->render($status, $chrome + [
                'page' => $status >= 500 ? 'error' : 'not_found',
                'status' => $status,
                'params' => [],
                'jsonLd' => [],
                'meta' => ['title' => $title, 'robots' => 'noindex,follow',
                    'description' => $status >= 500 ? 'Попробуйте открыть страницу позже.' : 'Проверьте адрес или найдите запчасть в каталоге по артикулу.'],
            ]);
        } catch (Throwable) {
            $this->send($status, 'text/html; charset=utf-8', '<!doctype html><html lang="ru"><head><meta charset="utf-8">'
                . '<meta name="robots" content="noindex,follow"><meta name="viewport" content="width=device-width, initial-scale=1">'
                . "<title>$title</title></head><body><main><h1>$title</h1><p><a href=\"/\">Главная</a> · <a href=\"/catalog\">Каталог</a>"
                . ' · <a href="/request">Заявка</a></p></main></body></html>');
        }
    }

    private function redirect(string $target): void
    {
        $this->send(301, 'text/plain; charset=utf-8', 'Адрес страницы изменился.', ['Location' => Database::siteUrl() . $target]);
    }

    private function json(int $status, array $value, array $headers = [], string $cache = 'no-store'): void
    {
        $this->send($status, 'application/json; charset=utf-8',
            json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), $headers, $cache);
    }

    private function send(int $status, string $type, string $body, array $headers = [], string $cache = 'no-store'): void
    {
        $headers = ['Content-Type' => $type, 'Cache-Control' => $cache] + $this->securityHeaders() + $headers;
        $method = (string) ($this->server['REQUEST_METHOD'] ?? 'GET');
        if ($status === 200 && in_array($method, ['GET', 'HEAD'], true) && !str_contains($cache, 'no-store')) {
            $headers['ETag'] = '"' . substr(hash('sha256', $type . "\n" . $body), 0, 32) . '"';
            if ($this->notModified($headers['ETag'], $headers['Last-Modified'] ?? null)) {
                // Response::output() skips headers without a body, so a 304 sends its validators directly.
                http_response_code(304);
                foreach (array_diff_key($headers, ['Content-Type' => true]) as $key => $value) {
                    header($key . ': ' . $value);
                }
                $this->response->setOutput('');
                return;
            }
        }
        http_response_code($status);
        foreach ($headers as $key => $value) {
            $this->response->addHeader($key . ': ' . $value);
        }
        $this->response->setOutput($body);
    }

    private function notModified(string $etag, ?string $lastModified): bool
    {
        $match = $this->server['HTTP_IF_NONE_MATCH'] ?? null;
        if (is_string($match)) {
            // Apache mod_deflate/mod_brotli append "-gzip"/"-br" to the ETag of a compressed body (DeflateAlterETag
            // AddSuffix), and the browser echoes that tag back: strip the suffix so the validator still matches.
            $tags = array_map(static fn(string $tag): string => (string) preg_replace(['~^W/~', '~-(?:gzip|br|deflate)"$~D'],
                ['', '"'], trim($tag)), explode(',', $match));
            return in_array('*', $tags, true) || in_array($etag, $tags, true);
        }
        $since = $this->server['HTTP_IF_MODIFIED_SINCE'] ?? null;
        if (is_string($since) && $lastModified !== null) {
            $sinceTime = strtotime($since);
            return $sinceTime !== false && $sinceTime >= strtotime($lastModified);
        }

        return false;
    }

    private function securityHeaders(): array
    {
        $headers = [
            'Content-Security-Policy' => self::CSP,
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'X-Content-Type-Options' => 'nosniff',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
        ];
        if ($this->setting('cmteh_security_hsts') === '1' && $this->https()) {
            // Enable only after HTTPS works on the canonical host and all subdomains (docs/launch-checklist.md).
            $headers['Strict-Transport-Security'] = 'max-age=31536000';
        }

        return $headers;
    }

    /** Setting from config.php (constant CMTEH_SECURITY_HSTS etc.) or from oc_setting (cmteh_security_hsts etc.). */
    private function setting(string $key): string
    {
        $constant = strtoupper($key);
        $value = defined($constant) ? constant($constant) : $this->registry->get('config')?->get($key);

        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function https(): bool
    {
        $https = strtolower((string) ($this->server['HTTPS'] ?? ''));
        if ($https !== '' && $https !== 'off') {
            return true;
        }

        return $this->fromTrustedProxy()
            && strtolower(trim(explode(',', (string) ($this->server['HTTP_X_FORWARDED_PROTO'] ?? ''))[0])) === 'https';
    }

    /** @return list<string> */
    private function trustedProxies(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $this->setting('cmteh_trusted_proxies'))),
            static fn(string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP) !== false));
    }

    private function fromTrustedProxy(): bool
    {
        return in_array((string) ($this->server['REMOTE_ADDR'] ?? ''), $this->trustedProxies(), true);
    }

    /** Visitor address for rate limits: REMOTE_ADDR, or the nearest untrusted X-Forwarded-For hop behind a trusted proxy. */
    private function clientAddress(): string
    {
        return Lead::clientAddress((string) ($this->server['REMOTE_ADDR'] ?? ''), $this->server['HTTP_X_FORWARDED_FOR'] ?? null,
            $this->setting('cmteh_trusted_proxies'));
    }

    /** Forms accept the site origin and https:// origins of hosts listed in cmteh_canonical_host (CSV). */
    private function trustedOrigin(?string $origin): bool
    {
        if (($this->server['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
            return false;
        }
        if ($origin === null) {
            return true;
        }
        $allowed = [Database::siteUrl()];
        foreach (explode(',', $this->setting('cmteh_canonical_host')) as $host) {
            $host = strtolower(trim($host));
            if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/D', $host)) {
                $allowed[] = 'https://' . $host;
            }
        }
        if (!in_array($origin, $allowed, true)) {
            return false;
        }
        $this->corsOrigin = $origin;

        return true;
    }

    /** StoreLand /catalog/BRAND?page=N (20 per page) → the brand listing page with the same first item (12 per page). */
    private function legacyBrandPage(string $path, string $sourceQuery): ?string
    {
        $brand = $this->catalog()->routes($path);
        if (($brand['status'] ?? null) !== 301 || !preg_match('~^/brand/[^/?]+$~D', (string) $brand['target'])
            || !preg_match('/^page=([0-9]+)$/D', $sourceQuery, $match)) {
            return null;
        }
        $listing = $this->pages()->view($brand['target'], []);
        if ($listing === null) {
            return null;
        }
        $last = max(1, (int) ceil($listing['model']['total'] / max(1, $listing['model']['limit'])));
        $page = min($last, intdiv(((int) $match[1] - 1) * self::LEGACY_BRAND_PAGE, $listing['model']['limit']) + 1);

        return StorefrontSeo::encodePath($brand['target']) . ($page > 1 ? '?page=' . $page : '');
    }

    /** The last page of a listing when ?page=N (the only parameter) is past its end. */
    private function lastPage(string $path, array $params): ?int
    {
        if (array_keys($params) !== ['page'] || !preg_match(self::LISTING, $path)) {
            return null;
        }
        $first = $this->pages()->view($path, []);
        if ($first === null || !isset($first['model']['total'], $first['model']['limit'])) {
            return null;
        }
        $last = max(1, (int) ceil($first['model']['total'] / max(1, $first['model']['limit'])));

        return (int) $params['page'] > $last ? $last : null;
    }

    private function icon(string $path): void
    {
        [$file, $type] = self::ICONS[$path];
        $body = @file_get_contents(dirname(__DIR__) . '/catalog/view/assets/images/' . $file);
        if (!is_string($body)) {
            $this->renderError(404);
            return;
        }
        $this->send(200, $type, $body, [], 'public, max-age=604800');
    }

    /** Facts about the company from the site record and links to the main sections (llms.txt convention). */
    private function llms(): string
    {
        $site = StorefrontCopy::site($this->catalog()->content('site') ?? []);
        $text = static fn(string $key): string => is_string($site[$key] ?? null) ? trim(preg_replace('/\s+/u', ' ', $site[$key])) : '';
        $origin = Database::siteUrl();
        $lines = ['# ' . ($text('company_name') ?: ($text('short_name') ?: 'Каталог запчастей')), ''];
        if ($text('footer_text') !== '') {
            $lines[] = '> ' . $text('footer_text');
            $lines[] = '';
        }
        $facts = [
            'Компания' => $text('short_name'), 'Город' => $text('city'), 'Адрес' => $text('address'),
            'Телефон' => $text('phone'), 'Email' => $text('email'), 'Режим работы' => $text('working_hours'),
            'Юридический адрес' => $text('legal_address'),
            'ИНН' => $text('inn'), 'КПП' => $text('kpp'), 'ОГРН' => $text('ogrn'),
        ];
        $number = 1;
        foreach (is_array($site['phones'] ?? null) ? $site['phones'] : [] as $phone) {
            if (CatalogInput::phoneHref($phone['phone'] ?? null)) {
                $facts['Телефон ' . ++$number] = $phone['phone'];
            }
        }
        $lines[] = '## Компания';
        foreach (array_filter($facts) as $label => $value) {
            $lines[] = "- $label: $value";
        }
        $brands = array_filter(array_map(static fn(array $brand): string => trim((string) ($brand['name'] ?? '')), $this->catalog()->brands()));
        if ($brands) {
            $lines[] = '- Бренды в каталоге: ' . implode(', ', array_slice($brands, 0, 50));
        }
        $lines[] = '';
        $lines[] = '## Разделы';
        $sections = [
            '/catalog' => 'Каталог запчастей с поиском по артикулу', '/brands' => 'Бренды', '/parts-list' => 'Проценка списка или файла артикулов',
            '/warranty' => 'Гарантия и возврат запчастей', '/request' => 'Заявка', '/delivery' => 'Доставка', '/payment' => 'Оплата', '/about' => 'О компании',
            '/contacts' => 'Контакты и реквизиты', '/articles' => 'Статьи', '/privacy' => 'Политика обработки персональных данных',
        ];
        foreach ($sections as $path => $label) {
            if ($this->exists($path)) {
                $lines[] = "- [$label]($origin$path)";
            }
        }
        $lines[] = '';
        $lines[] = "Поиск по артикулу: $origin/catalog?q=АРТИКУЛ";
        $lines[] = "Карта сайта: $origin/sitemap.xml";

        return implode("\n", $lines) . "\n";
    }

    /** IndexNow key created by bin/indexnow.php --init in the private directory. */
    public static function indexNowKey(): ?string
    {
        try {
            $file = Database::privateDir() . '/indexnow.key';
        } catch (Throwable) {
            return null;
        }
        $key = is_file($file) && !is_link($file) ? trim((string) @file_get_contents($file, false, null, 0, 64)) : '';

        return preg_match('/^[a-f0-9]{32}$/D', $key) ? $key : null;
    }
}
