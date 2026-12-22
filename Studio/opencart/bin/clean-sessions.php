<?php

declare(strict_types=1);

// Removes expired OpenCart sessions in small batches. The storefront no longer garbage-collects sessions on visitor
// requests (Storefront::releaseSession), so run this from cron, for example hourly:
//   php /path/to/opencart/bin/clean-sessions.php --config=/path/to/config.php
// --optimize additionally runs OPTIMIZE TABLE (takes a metadata lock; schedule it at night, weekly at most).

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use Cmteh\Database;

$options = getopt('', ['config:', 'prefix:', 'batch:', 'optimize'], $rest);
$batch = $options['batch'] ?? '1000';
if ($rest !== $argc || !is_string($options['config'] ?? null) || !is_readable($options['config'])
    || !is_string($batch) || !preg_match('/^[1-9][0-9]{0,4}$/D', $batch)
    || (isset($options['prefix']) && (!is_string($options['prefix']) || !preg_match('/^[A-Za-z0-9_]{1,32}$/D', $options['prefix'])))) {
    fwrite(STDERR, "Usage: php clean-sessions.php --config=/path/to/config.php [--batch=1000] [--optimize]\n");
    exit(2);
}

try {
    require $options['config'];
    require_once rtrim(DIR_EXTENSION, '/\\') . '/cmteh/system/Database.php';
    $table = '`' . ($options['prefix'] ?? DB_PREFIX) . 'session`';
    $pdo = Database::connectFromOpenCart();
    $delete = $pdo->prepare("DELETE FROM $table WHERE expire < ? LIMIT " . (int) $batch);
    $deleted = 0;
    do {
        $delete->execute([gmdate('Y-m-d H:i:s')]);
        $deleted += $count = $delete->rowCount();
    } while ($count === (int) $batch);
    if (isset($options['optimize'])) {
        $pdo->query("OPTIMIZE TABLE $table")->fetchAll();
    }
    $left = (int) $pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn();
    echo json_encode(['deleted' => $deleted, 'left' => $left, 'optimized' => isset($options['optimize'])], JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, "Session cleanup stopped. Check the configuration and database.\n");
    exit(1);
}
