<?php
declare(strict_types=1);
namespace Cmteh;
use InvalidArgumentException;
use RuntimeException;
require_once __DIR__ . '/SmtpMailer.php';
require_once __DIR__ . '/QuoteAttachment.php';

/** Quote letters through the shared SMTP configuration (ADR 0009); recipients come only from lead-smtp.json. */
final class QuoteMail
{
    public const MANAGER = 'manager_quote';
    public const CLIENT_ACK = 'client_ack';

    public static function message(array $quote, array $addresses): string
    {
        $settings = SmtpMailer::addresses($addresses);
        $id = self::id($quote);
        $boundary = 'cmteh-quote-' . $id;
        $email = $quote['email'] ?? null;
        $message = SmtpMailer::headers($settings, $settings['to'], 'Расценка списка ' . $id, "cmteh-quote-$id", $email,
            strtotime($quote['created_at'] . ' UTC') ?: null);
        $text = "Расценка списка: $id\nИмя: {$quote['name']}\nТелефон: " . ($quote['phone'] ?? '—')
            . "\nEmail: " . ($email ?? '—') . "\nСтраница: " . ($quote['page_url'] ?? '—')
            . "\nКомментарий:\n" . ($quote['message'] ?? '—') . "\n\n";
        if ($quote['input_kind'] === 'text') { $text .= "Исходный список:\n" . $quote['list_text']; }
        else { $text .= "Исходный файл: {$quote['filename']}\nSHA-256: {$quote['file_hash']}"; }
        if ($settings['admin_url'] !== null) {
            $text .= "\n\nРасценка в админке (после входа): " . $settings['admin_url']
                . 'index.php?route=extension/cmteh/module/cmteh_leads&type=quote&id=' . $id;
        }
        $message .= "Content-Type: multipart/mixed; boundary=\"$boundary\"\r\n\r\n"
            . "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text), 76, "\r\n");
        if ($quote['input_kind'] === 'file') {
            $file = $quote['attachment'] ?? null;
            if (!is_array($file) || !hash_equals($quote['file_hash'], hash('sha256', $file['bytes']))) { throw new RuntimeException('Original unavailable.'); }
            $name = rawurlencode($file['filename']);
            // RFC 2231 continuations keep long UTF-8 filenames within MIME line limits.
            preg_match_all('/(?:%[A-F0-9]{2}|[A-Za-z0-9_.~-]){1,14}/', $name, $chunks);
            $disposition = 'Content-Disposition: attachment';
            foreach ($chunks[0] as $i => $chunk) { $disposition .= ";\r\n filename*$i*=" . ($i === 0 ? "UTF-8''" : '') . $chunk; }
            $message .= "--$boundary\r\nContent-Type: {$file['mime']}\r\n$disposition\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($file['bytes']), 76, "\r\n");
        }
        return $message . "--$boundary--\r\n";
    }

    /** Acknowledgement to the client's email: number and next step, no invented response time. */
    public static function clientMessage(array $quote, array $addresses): string
    {
        $settings = SmtpMailer::addresses($addresses);
        $id = self::id($quote);
        $client = SmtpMailer::email($quote['email'] ?? null);
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) ($quote['name'] ?? '')));
        $what = $quote['input_kind'] === 'file' ? 'ваш файл' : 'ваш список';
        $text = "Здравствуйте, $name!\n\nМы получили $what на расценку. Номер обращения: $id.\n"
            . "Менеджер свяжется с вами в рабочее время.\n\n"
            . "Это письмо отправлено автоматически. Ответ на него получит менеджер {$settings['from_name']}.\n";
        $headers = SmtpMailer::headers($settings, [$client], $settings['from_name'] . ': список принят на расценку',
            "cmteh-quote-ack-$id", $settings['to'][0], strtotime($quote['created_at'] . ' UTC') ?: null);
        return SmtpMailer::textMessage($headers, $text);
    }

    /** @return array{to: list<string>, message: string} for QuoteOutbox jobs (mail_kind manager_quote|client_ack). */
    public static function compose(array $quote, array $addresses): array
    {
        $settings = SmtpMailer::addresses($addresses);
        $kind = $quote['mail_kind'] ?? self::MANAGER;
        if ($kind === self::CLIENT_ACK) { return ['to' => [SmtpMailer::email($quote['email'] ?? null)], 'message' => self::clientMessage($quote, $settings)]; }
        if ($kind !== self::MANAGER) { throw new InvalidArgumentException('Unknown quote mail kind.'); }
        return ['to' => $settings['to'], 'message' => self::message($quote, $settings)];
    }

    public static function smtp(array $settings): callable
    {
        $settings = SmtpMailer::settings($settings); $deliver = SmtpMailer::deliver($settings);
        return static function (array $quote) use ($settings, $deliver): void {
            if (($quote['mail_kind'] ?? self::MANAGER) === self::MANAGER && $quote['input_kind'] === 'file') {
                $verdict = QuoteAttachment::inspect(['file_hash'=>$quote['file_hash']] + $quote['attachment']);
                if ($verdict !== 'clean') {
                    $quote['input_kind'] = 'text';
                    $quote['list_text'] = $verdict === 'table' ? $quote['attachment']['bytes']
                        : "Файл в карантине. Проверьте оригинал из админки до открытия.";
                    unset($quote['attachment']);
                }
            }
            ['to' => $to, 'message' => $message] = self::compose($quote, $settings);
            $deliver($to, $message);
        };
    }

    /** Local test transport: <private>/quote-test-capture/<stem>-<id>[-ack].eml, one message per file. */
    public static function capture(string $privateDir, string $filename, array $addresses): callable
    {
        if (!preg_match('/^([a-zA-Z0-9_-]{1,64})\.eml$/D', $filename, $match)) { throw new InvalidArgumentException('Plain .eml name required.'); }
        $addresses = SmtpMailer::addresses($addresses);
        $dir = $privateDir . '/quote-test-capture';
        if (is_link($dir) || (!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir))) { throw new RuntimeException('Capture unavailable.'); }
        return static function(array $quote) use ($dir, $match, $addresses): void {
            $message = self::compose($quote, $addresses)['message'];
            $path = $dir . '/' . $match[1] . '-' . self::id($quote) . (($quote['mail_kind'] ?? self::MANAGER) === self::CLIENT_ACK ? '-ack' : '') . '.eml';
            if (is_link($path) || (file_exists($path) && !is_file($path))
                || file_put_contents($path,$message,LOCK_EX) !== strlen($message)) { throw new RuntimeException('Capture unavailable.'); }
            chmod($path,0600);
        };
    }

    private static function id(array $quote): string
    {
        $id = $quote['public_id'] ?? '';
        if (!is_string($id) || !preg_match('/^[a-f0-9-]{36}$/D', $id)) { throw new InvalidArgumentException('Invalid quote ID.'); }
        return $id;
    }
}
