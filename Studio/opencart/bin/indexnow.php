<?php

declare(strict_types=1);

// IndexNow (Yandex and other engines): tells search engines which site URLs changed.
//   php indexnow.php --config=CONFIG --init                       create the key (served at /<key>.txt)
//   php indexnow.php --config=CONFIG --dry-run --url=URL [...]     print the request without sending
//   php indexnow.php --config=CONFIG --url=URL [--url=URL ...]     send
//   php indexnow.php --config=CONFIG --urls-file=FILE              one URL per line
//   php indexnow.php --config=CONFIG --sitemap [--since=YYYY-MM-DD] URLs from the site's sitemap (lastmod on/after the date)
// Enable after launch on the public HTTPS host (docs/launch-checklist.md). Only URLs of CMTEH_SITE_URL are accepted.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use Cmteh\Catalog;
use Cmteh\Database;
use Cmteh\Storefront;
use Cmteh\StorefrontSeo;

const INDEXNOW_LIMIT = 10000;

$options = getopt('', ['config:', 'init', 'dry-run', 'url:', 'urls-file:', 'sitemap', 'since:', 'endpoint:'], $rest);
$config = $options['config'] ?? null;
$urls = isset($options['url']) ? (array) $options['url'] : [];
$since = $options['since'] ?? null;
$endpoint = $options['endpoint'] ?? 'https://yandex.com/indexnow';
if ($rest !== $argc || !is_string($config) || !is_readable($config)
    || ($since !== null && (!is_string($since) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $since) || !isset($options['sitemap'])))
    || !is_string($endpoint) || !preg_match('~^https://[a-z0-9.-]+/indexnow$~D', $endpoint)
    || (!isset($options['init']) && !$urls && !isset($options['urls-file']) && !isset($options['sitemap']))) {
    fwrite(STDERR, "Usage: php indexnow.php --config=CONFIG (--init | [--dry-run] (--url=URL... | --urls-file=FILE | --sitemap [--since=YYYY-MM-DD]))\n");
    exit(2);
}

try {
    require $config;
    $system = rtrim(DIR_EXTENSION, '/\\') . '/cmteh/system/';
    require_once $system . 'Database.php';
    require_once $system . 'Storefront.php';
    $site = Database::siteUrl();

    if (isset($options['init'])) {
        $file = Database::privateDir() . '/indexnow.key';
        $key = Storefront::indexNowKey();
        if ($key === null) {
            $key = bin2hex(random_bytes(16));
            if (file_put_contents($file, $key . "\n", LOCK_EX) === false) {
                throw new RuntimeException('Cannot write the key.');
            }
            // The key is public by design (served at /<key>.txt); the web server must be able to read it.
            chmod($file, 0644);
        }
        echo json_encode(['key' => $key, 'key_url' => "$site/$key.txt"], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }

    $key = Storefront::indexNowKey();
    if ($key === null) {
        throw new InvalidArgumentException('Сначала создайте ключ: --init');
    }
    if (isset($options['urls-file'])) {
        $lines = is_string($options['urls-file']) ? @file($options['urls-file'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;
        if ($lines === false) {
            throw new InvalidArgumentException('Файл со списком адресов не прочитан.');
        }
        array_push($urls, ...$lines);
    }
    if (isset($options['sitemap'])) {
        $seo = new StorefrontSeo($site, new Catalog(Database::connectFromOpenCart(), DB_PREFIX, 1, 0, Database::privateDir()));
        $read = static function (string $path) use ($seo): array {
            $document = $seo->sitemap($path);
            $xml = $document === null ? false : simplexml_load_string($document, SimpleXMLElement::class, LIBXML_NONET);
            return $xml === false ? [] : iterator_to_array($xml->children(), false);
        };
        foreach ($read('/sitemap.xml') as $entry) {
            $children = $entry->getName() === 'sitemap' ? $read((string) parse_url((string) $entry->loc, PHP_URL_PATH)) : [$entry];
            foreach ($children as $url) {
                $modified = (string) ($url->lastmod ?? '');
                if ($since === null || ($modified !== '' && substr($modified, 0, 10) >= $since)) {
                    $urls[] = (string) $url->loc;
                }
            }
        }
    }
    $urls = array_values(array_unique(array_map('trim', $urls)));
    foreach ($urls as $url) {
        if (!str_starts_with($url, $site . '/') || preg_match('/[\x00-\x20\x7f]/', $url)) {
            throw new InvalidArgumentException('Адрес не принадлежит сайту: ' . mb_substr($url, 0, 200));
        }
    }
    if (!$urls) {
        echo json_encode(['sent' => false, 'urls' => 0], JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    if (count($urls) > INDEXNOW_LIMIT) {
        throw new InvalidArgumentException('Не больше ' . INDEXNOW_LIMIT . ' адресов за один запуск.');
    }
    $payload = ['host' => (string) parse_url($site, PHP_URL_HOST), 'key' => $key, 'keyLocation' => "$site/$key.txt", 'urlList' => $urls];
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (isset($options['dry-run'])) {
        echo json_encode(['sent' => false, 'endpoint' => $endpoint, 'payload' => $payload], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    if (!str_starts_with($site, 'https://')) {
        throw new InvalidArgumentException('IndexNow отправляется только для публичного HTTPS-сайта.');
    }
    $context = stream_context_create(['http' => [
        'method' => 'POST', 'header' => "Content-Type: application/json; charset=utf-8\r\n", 'content' => $json,
        'timeout' => 30, 'ignore_errors' => true,
    ]]);
    $body = @file_get_contents($endpoint, false, $context);
    $status = preg_match('~^HTTP/\S+\s+(\d{3})~', $http_response_header[0] ?? '', $match) ? (int) $match[1] : 0;
    echo json_encode(['sent' => in_array($status, [200, 202], true), 'status' => $status, 'urls' => count($urls)], JSON_THROW_ON_ERROR), PHP_EOL;
    exit(in_array($status, [200, 202], true) ? 0 : 1);
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, "IndexNow stopped. Check the configuration and private directory.\n");
    exit(1);
}
