<?php

declare(strict_types=1);

use Cmteh\Catalog;
use Cmteh\Database;
use Cmteh\ProductTextCleaner;
use Cmteh\StorefrontSeo;

/*
 * Removes service text and unverified promises (stock, shipping terms, delivery, price comparisons, guarantees)
 * from product descriptions and rebuilds the meta description (up to 160 characters, brand and article number).
 * Markers live in Cmteh\ProductTextCleaner. Writes go through Catalog::saveFromAdmin, never raw SQL.
 *
 *   php clean-product-texts.php --config=/var/www/html/config.php --preview
 *   php clean-product-texts.php --config=/var/www/html/config.php --apply
 *
 * --apply writes a journal with the previous texts to <private>/clean-product-texts/ (rollback source).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$options = getopt('', ['config:', 'preview', 'apply', 'samples:'], $rest);
if ($rest !== $argc || !is_string($options['config'] ?? null) || isset($options['preview']) === isset($options['apply'])) {
    fwrite(STDERR, "Usage: php clean-product-texts.php --config=/path/to/config.php --preview|--apply [--samples=3]\n");
    exit(2);
}

try {
    $config = realpath($options['config']);
    if ($config === false || !is_file($config)) {
        throw new InvalidArgumentException('Конфигурация не найдена');
    }
    require $config;
    $development = dirname(__DIR__) . '/extension/cmteh/system';
    $library = is_file($development . '/Catalog.php') ? $development : DIR_EXTENSION . 'cmteh/system';
    foreach (['Database', 'Catalog', 'ProductTextCleaner', 'StorefrontSeo'] as $file) {
        require_once $library . '/' . $file . '.php';
    }
    $pdo = Database::connectFromOpenCart();
    $private = Database::privateDir();
    $catalog = new Catalog($pdo, DB_PREFIX, 1, 0, $private);
    $samples = max(0, (int) ($options['samples'] ?? 3));
    $apply = isset($options['apply']);

    $rows = $pdo->query('SELECT source_id FROM `' . DB_PREFIX . 'cmteh_product` ORDER BY product_id')->fetchAll(PDO::FETCH_COLUMN);
    $report = ['mode' => $apply ? 'apply' : 'preview', 'products' => count($rows), 'with_markers' => 0, 'description_changed' => 0,
        'meta_changed' => 0, 'applied' => 0, 'failed' => 0, 'types' => [], 'samples' => []];
    $journal = null;
    if ($apply) {
        $directory = $private . '/clean-product-texts';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Не удалось создать каталог журнала');
        }
        $journal = fopen($directory . '/' . gmdate('Ymd-His') . '.jsonl', 'ab');
        $report['journal'] = $directory;
    }

    foreach ($rows as $id) {
        $record = $catalog->editRecord('product', (string) $id);
        if ($record === null) {
            continue;
        }
        $html = (string) ($record['full_description'] ?? '');
        $meta = (string) ($record['seo_description'] ?? '');
        $cleaned = ProductTextCleaner::clean($html);
        $found = $cleaned['removed'];
        $metaTypes = ProductTextCleaner::types($meta);
        $newMeta = StorefrontSeo::productDescription($record, $cleaned['html']);
        $descriptionChanged = $cleaned['html'] !== $html;
        $metaChanged = $newMeta !== $meta;
        if ($found !== [] || $metaTypes !== []) {
            $report['with_markers']++;
        }
        foreach ($found as $item) {
            $report['types'][$item['type']] = ($report['types'][$item['type']] ?? 0) + 1;
            if (count($report['samples'][$item['type']] ?? []) < $samples) {
                $report['samples'][$item['type']][] = $record['sku'] . ': ' . mb_substr($item['text'], 0, 140);
            }
        }
        $report['description_changed'] += (int) $descriptionChanged;
        $report['meta_changed'] += (int) $metaChanged;
        if (!$apply || (!$descriptionChanged && !$metaChanged)) {
            continue;
        }
        try {
            $catalog->saveFromAdmin('product', ['id' => $id, 'full_description' => $cleaned['html'], 'seo_description' => $newMeta]);
            fwrite($journal, json_encode([
                'at' => gmdate('c'), 'id' => $id, 'sku' => $record['sku'],
                'before' => ['full_description' => $html, 'seo_description' => $meta],
                'after' => ['full_description' => $cleaned['html'], 'seo_description' => $newMeta],
                'removed' => $found,
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
            $report['applied']++;
        } catch (Throwable $error) {
            $report['failed']++;
            fwrite(STDERR, 'Не сохранён товар ' . $id . ': ' . ($error instanceof InvalidArgumentException ? $error->getMessage() : $error::class) . PHP_EOL);
        }
    }
    if (is_resource($journal)) {
        fclose($journal);
    }
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
    exit($report['failed'] > 0 ? 1 : 0);
} catch (Throwable $error) {
    $public = $error instanceof InvalidArgumentException || $error::class === RuntimeException::class
        ? $error->getMessage() : 'Не удалось выполнить очистку. Проверьте конфигурацию и наличие миграций.';
    fwrite(STDERR, $public . PHP_EOL);
    exit(1);
}
