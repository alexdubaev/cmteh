<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
umask(0077);
// --hosting is kept as an alias of --smtp for existing cron lines; PHP mail() is no longer used.
$options = getopt('', ['config:', 'smtp', 'hosting', 'capture:', 'limit:'], $first);
$config = $options['config'] ?? null; $capture = $options['capture'] ?? null;
$smtp = array_key_exists('smtp', $options) || array_key_exists('hosting', $options); $limit = $options['limit'] ?? '5';
if ($first !== $argc || !is_string($config) || !is_readable($config) || !is_string($limit)
    || !preg_match('/^(?:[1-9]|10)$/D', $limit) || ($smtp && $capture !== null) || (!$smtp && !is_string($capture))
    || (array_key_exists('smtp', $options) && array_key_exists('hosting', $options))) {
    fwrite(STDERR,"Usage: php send-quotes.php --config=OPEN_CART_CONFIG (--smtp | --capture=TEST.eml) [--limit=5]\n"); exit(2);
}
try {
    require $config;
    $system = rtrim(DIR_EXTENSION,'/\\') . '/cmteh/system/';
    require_once $system . 'SmtpMailer.php'; require_once $system . 'QuoteOutbox.php';
    require_once $system . 'QuoteMail.php'; require_once $system . 'LeadOutbox.php';
    $private = \Cmteh\Database::privateDir(); $adminUrl = rtrim(\Cmteh\Database::siteUrl(),'/') . '/admin/';
    $settings = \Cmteh\SmtpMailer::readConfig($private);
    if ($smtp) {
        if ($settings === null) { throw new RuntimeException('Mail configuration unavailable.'); }
        $send = \Cmteh\QuoteMail::smtp(\Cmteh\SmtpMailer::settings($settings, $adminUrl));
    } else {
        if (!in_array(parse_url(\Cmteh\Database::siteUrl(),PHP_URL_HOST),['localhost','127.0.0.1','[::1]'],true)) {
            throw new RuntimeException('Quote capture requires a loopback site.');
        }
        $send = \Cmteh\QuoteMail::capture($private,$capture,\Cmteh\SmtpMailer::addresses($settings ?? \Cmteh\SmtpMailer::CAPTURE_ADDRESSES,$adminUrl));
    }
    $pdo = \Cmteh\Database::connectFromOpenCart();
    $counts = (new \Cmteh\QuoteOutbox($pdo,DB_PREFIX))->run($send,(int)$limit);
    $queue = new \Cmteh\LeadOutbox($pdo,DB_PREFIX);
    echo json_encode($counts + ['failed_total' => $queue->failedCount(), 'failed_ack_total' => $queue->failedAcknowledgementCount()],
        JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT) . PHP_EOL;
    exit($counts['retry']>0 || $counts['failed']>0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR,"Quote worker stopped. Check the private configuration (lead-smtp.json) and application database.\n"); exit(1);
}
