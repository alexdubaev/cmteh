<?php

declare(strict_types=1);

namespace Cmteh;

use InvalidArgumentException;
use JsonException;
use RuntimeException;

/** SMTP may have accepted DATA. An automatic retry could send a duplicate. */
final class SmtpUnconfirmed extends RuntimeException {}

/**
 * One SMTP configuration (<private>/lead-smtp.json) for lead and quote letters.
 * PHP mail() is not used. Secrets are read only from the private file and never logged.
 */
final class SmtpMailer
{
    public const CONFIG_FILE = 'lead-smtp.json';
    /** Reserved (RFC 2606) addresses for --capture when no private configuration exists; never delivered. */
    public const CAPTURE_ADDRESSES = ['from' => 'noreply@example.invalid', 'from_name' => 'СМ ТЕХНО',
        'to' => ['manager@example.invalid'], 'admin_url' => null];

    /** Returns the decoded private configuration, or null when the file does not exist. */
    public static function readConfig(string $privateDir): ?array
    {
        $path = rtrim($privateDir, '/\\') . '/' . self::CONFIG_FILE;
        if (!file_exists($path) && !is_link($path)) {
            return null;
        }
        if (is_link($path) || !is_file($path) || !is_readable($path) || filesize($path) > 8192) {
            throw new RuntimeException('Mail configuration unavailable.');
        }
        $raw = file_get_contents($path, false, null, 0, 8193);
        if (!is_string($raw) || strlen($raw) > 8192) {
            throw new RuntimeException('Mail configuration unavailable.');
        }
        try {
            $config = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Mail configuration invalid.');
        }
        if (!is_array($config)) {
            throw new RuntimeException('Mail configuration invalid.');
        }

        return $config;
    }

    /**
     * Validated sender, recipients and admin link base; no credentials required.
     *
     * @return array{from: string, from_name: string, to: list<string>, admin_url: ?string}
     */
    public static function addresses(array $config, ?string $defaultAdminUrl = null): array
    {
        $from = self::email($config['from'] ?? null);
        $name = $config['from_name'] ?? 'СМ ТЕХНО';
        if (!is_string($name) || trim($name) === '' || mb_strlen($name, 'UTF-8') > 100
            || preg_match('/[\x00-\x1F\x7F]/', $name) || !mb_check_encoding($name, 'UTF-8')) {
            throw new InvalidArgumentException('Invalid mail sender name.');
        }
        $to = $config['to'] ?? null;
        $to = is_string($to) ? [$to] : $to;
        if (!is_array($to) || $to === [] || count($to) > 5 || !array_is_list($to)) {
            throw new InvalidArgumentException('Invalid mail recipients.');
        }
        $adminUrl = $config['admin_url'] ?? $defaultAdminUrl;
        if ($adminUrl !== null) {
            $parts = is_string($adminUrl) ? parse_url($adminUrl) : false;
            if (!is_string($adminUrl) || !filter_var($adminUrl, FILTER_VALIDATE_URL) || !is_array($parts)
                || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])
                || isset($parts['query']) || isset($parts['fragment']) || !str_ends_with($adminUrl, '/')) {
                throw new InvalidArgumentException('Invalid admin URL.');
            }
        }

        return ['from' => $from, 'from_name' => trim($name), 'to' => array_map(self::email(...), $to), 'admin_url' => $adminUrl];
    }

    /** Full SMTP settings. `secure` is starttls or implicit; the older key `tls` is accepted. */
    public static function settings(array $config, ?string $defaultAdminUrl = null): array
    {
        $host = $config['host'] ?? null;
        $port = $config['port'] ?? null;
        $secure = $config['secure'] ?? $config['tls'] ?? null;
        if (!is_string($host) || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !is_int($port) || $port < 1 || $port > 65535 || !in_array($secure, ['starttls', 'implicit'], true)) {
            throw new InvalidArgumentException('Invalid SMTP connection settings.');
        }
        foreach (['username', 'password'] as $name) {
            $value = $config[$name] ?? null;
            if (!is_string($value) || $value === '' || str_contains($value, "\0")) {
                throw new InvalidArgumentException('Missing SMTP credentials.');
            }
        }

        return self::addresses($config, $defaultAdminUrl) + ['host' => $host, 'port' => $port, 'secure' => $secure,
            'username' => $config['username'], 'password' => $config['password']];
    }

    /** @return callable(list<string>, string): void delivers one prepared message through authenticated TLS SMTP. */
    public static function deliver(array $settings): callable
    {
        $settings = self::settings($settings);

        return static function (array $recipients, string $message) use ($settings): void {
            $stream = fopen('php://temp', 'w+b');
            if ($stream === false) {
                throw new RuntimeException('Unable to prepare mail.');
            }
            $scheme = $settings['secure'] === 'implicit' ? 'smtps' : 'smtp';
            $smtp = curl_init("$scheme://{$settings['host']}:{$settings['port']}");
            try {
                if ($smtp === false || fwrite($stream, $message) !== strlen($message) || !rewind($stream)) {
                    throw new RuntimeException('Unable to prepare mail.');
                }
                $configured = curl_setopt_array($smtp, [
                    CURLOPT_USE_SSL => CURLUSESSL_ALL,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_USERNAME => $settings['username'],
                    CURLOPT_PASSWORD => $settings['password'],
                    CURLOPT_MAIL_FROM => '<' . $settings['from'] . '>',
                    CURLOPT_MAIL_RCPT => array_map(static fn (string $to): string => '<' . self::email($to) . '>', $recipients),
                    CURLOPT_UPLOAD => true,
                    CURLOPT_INFILE => $stream,
                    CURLOPT_INFILESIZE => strlen($message),
                    CURLOPT_CONNECTTIMEOUT => 5,
                    CURLOPT_TIMEOUT => 20,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_PROXY => '',
                ]);
                if (!$configured || curl_exec($smtp) === false) {
                    $reply = (int)curl_getinfo($smtp, CURLINFO_RESPONSE_CODE);
                    $uploaded = (int)curl_getinfo($smtp, CURLINFO_SIZE_UPLOAD);
                    if ($uploaded > 0 && ($reply < 400 || $reply >= 600)) {
                        throw new SmtpUnconfirmed('SMTP confirmation lost.');
                    }
                    throw new RuntimeException('Mail was not accepted by SMTP.');
                }
            } finally {
                if ($smtp !== false) {
                    curl_close($smtp);
                }
                fclose($stream);
            }
        };
    }

    /** RFC 2047 encoded header text. */
    public static function encode(string $value): string
    {
        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }

    /** Common RFC 5322 headers; every value is validated or encoded, user text only after encoding. */
    public static function headers(array $addresses, array $to, string $subject, string $messageId, ?string $replyTo, ?int $time = null): string
    {
        $domain = substr($addresses['from'], strrpos($addresses['from'], '@') + 1);
        $headers = 'From: ' . self::encode($addresses['from_name']) . ' <' . $addresses['from'] . ">\r\n"
            . 'To: ' . implode(', ', array_map(static fn (string $email): string => '<' . self::email($email) . '>', $to)) . "\r\n"
            . 'Subject: ' . self::encode($subject) . "\r\n"
            . 'Date: ' . gmdate(DATE_RFC2822, $time ?? time()) . "\r\n"
            . "Message-ID: <$messageId@$domain>\r\n";
        if ($replyTo !== null) {
            $headers .= 'Reply-To: <' . self::email($replyTo) . ">\r\n";
        }

        return $headers . "MIME-Version: 1.0\r\n";
    }

    /** Single-part UTF-8 text message. */
    public static function textMessage(string $headers, string $text): string
    {
        return $headers . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text), 76, "\r\n");
    }

    public static function email(mixed $value): string
    {
        if (!is_string($value) || !filter_var($value, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n<>,;]/', $value)) {
            throw new InvalidArgumentException('Invalid mail address.');
        }

        return $value;
    }
}
