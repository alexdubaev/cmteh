<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use Cmteh\Database;
use Cmteh\LeadMail;
use Cmteh\LeadOutbox;
use Cmteh\SmtpMailer;

umask(0077);
$options = getopt('', ['config:', 'smtp', 'capture:', 'limit:', 'requeue-failed'], $firstArgument);
$config = $options['config'] ?? null;
$limit = $options['limit'] ?? '5';
$useSmtp = array_key_exists('smtp', $options);
$capture = $options['capture'] ?? null;
$requeue = array_key_exists('requeue-failed', $options);
$modes = (int) $useSmtp + (int) ($capture !== null) + (int) $requeue;

if ($firstArgument !== $argc || !is_string($config) || !is_readable($config)
    || !is_string($limit) || !preg_match('/^(?:[1-9]|10)$/D', $limit)
    || $modes !== 1 || ($capture !== null && !is_string($capture))) {
    fwrite(STDERR, "Usage: php send-leads.php --config=OPEN_CART_CONFIG (--smtp | --capture=TEST.ndjson | --requeue-failed) [--limit=5]\n");
    exit(2);
}

try {
    require $config;
    $system = rtrim(DIR_EXTENSION, '/\\') . '/cmteh/system/';
    require_once $system . 'Database.php';
    require_once $system . 'SmtpMailer.php';
    require_once $system . 'LeadOutbox.php';
    require_once $system . 'LeadMail.php';

    $outbox = new LeadOutbox(Database::connectFromOpenCart(), DB_PREFIX);
    if ($requeue) {
        echo json_encode(['requeued' => $outbox->requeueFailed(), 'failed_total' => $outbox->failedCount(),
            'failed_ack_total' => $outbox->failedAcknowledgementCount()], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }
    $private = Database::privateDir();
    $adminUrl = rtrim(Database::siteUrl(), '/') . '/admin/';
    $settings = SmtpMailer::readConfig($private);
    if ($useSmtp) {
        if ($settings === null) {
            throw new RuntimeException('Mail configuration unavailable.');
        }
        $send = LeadMail::smtp(SmtpMailer::settings($settings, $adminUrl));
    } else {
        $site = parse_url(Database::siteUrl(), PHP_URL_HOST);
        if (!in_array($site, ['localhost', '127.0.0.1', '[::1]'], true)) {
            throw new RuntimeException('The lead capture transport requires a loopback site.');
        }
        $addresses = SmtpMailer::addresses($settings ?? SmtpMailer::CAPTURE_ADDRESSES, $adminUrl);
        $send = LeadMail::capture($private, $capture, $addresses);
    }

    $result = $outbox->run($send, (int) $limit);
    echo json_encode($result + ['failed_total' => $outbox->failedCount(), 'failed_ack_total' => $outbox->failedAcknowledgementCount()],
        JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT) . PHP_EOL;
    exit($result['retry'] > 0 || $result['failed'] > 0 ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, "Lead worker stopped. Check the private configuration (lead-smtp.json) and application database.\n");
    exit(1);
}
