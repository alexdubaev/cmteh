<?php

declare(strict_types=1);

namespace Cmteh;

use InvalidArgumentException;
use RuntimeException;

require_once __DIR__ . '/SmtpMailer.php';

/**
 * Lead letters (ADR 0009): the manager letter carries the request content, the client
 * acknowledgement carries the number and the next step. Jobs come from LeadOutbox::run.
 */
final class LeadMail
{
    public const MANAGER = 'manager_lead';
    public const CLIENT_ACK = 'client_ack';

    /** @return callable(array): void sends a job through SMTP settings from lead-smtp.json. */
    public static function smtp(array $settings): callable
    {
        $settings = SmtpMailer::settings($settings);
        $deliver = SmtpMailer::deliver($settings);

        return static function (array $job) use ($settings, $deliver): void {
            ['to' => $to, 'message' => $message] = self::compose($job, $settings);
            $deliver($to, $message);
        };
    }

    /** Local test transport: appends {"kind","id","to","message"} lines to <private>/lead-test-capture/<file>. */
    public static function capture(string $privateDir, string $filename, array $addresses): callable
    {
        if (!preg_match('/^[a-zA-Z0-9_-]{1,64}\.ndjson$/D', $filename)) {
            throw new InvalidArgumentException('Capture requires a plain .ndjson filename.');
        }
        $addresses = SmtpMailer::addresses($addresses);
        $directory = $privateDir . '/lead-test-capture';
        if (is_link($directory) || (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory))) {
            throw new RuntimeException('Unable to open the private lead test capture directory.');
        }
        $path = $directory . '/' . $filename;

        return static function (array $job) use ($path, $addresses): void {
            ['to' => $to, 'message' => $message] = self::compose($job, $addresses);
            $line = json_encode(['kind' => $job['kind'], 'id' => $job['lead']['public_id'], 'to' => $to, 'message' => $message],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
            if (is_link($path) || (file_exists($path) && !is_file($path))
                || file_put_contents($path, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
                throw new RuntimeException('Unable to capture the test notification.');
            }
        };
    }

    /** @return array{to: list<string>, message: string} */
    public static function compose(array $job, array $addresses): array
    {
        $addresses = SmtpMailer::addresses($addresses);
        $lead = $job['lead'] ?? null;
        $id = is_array($lead) ? ($lead['public_id'] ?? null) : null;
        if (!is_string($id) || !preg_match('/^[a-f0-9-]{36}$/D', $id)) {
            throw new InvalidArgumentException('Invalid lead ID.');
        }
        $time = strtotime(($lead['created_at'] ?? '') . ' UTC') ?: null;
        if (($job['kind'] ?? null) === self::CLIENT_ACK) {
            $client = SmtpMailer::email($lead['email'] ?? null);
            $headers = SmtpMailer::headers($addresses, [$client], 'СМ ТЕХНО: заявка принята', "cmteh-lead-ack-$id",
                $addresses['to'][0], $time);

            return ['to' => [$client], 'message' => SmtpMailer::textMessage($headers, self::clientText($lead))];
        }
        if (($job['kind'] ?? null) !== self::MANAGER) {
            throw new InvalidArgumentException('Unknown lead mail kind.');
        }
        $replyTo = isset($lead['email']) && $lead['email'] !== '' ? $lead['email'] : null;
        $headers = SmtpMailer::headers($addresses, $addresses['to'], 'Новая заявка СМ ТЕХНО — ' . self::line($lead['name'] ?? ''),
            "cmteh-lead-$id", $replyTo, $time);

        return ['to' => $addresses['to'], 'message' => SmtpMailer::textMessage($headers, self::managerText($lead, $addresses['admin_url']))];
    }

    private static function managerText(array $lead, ?string $adminUrl): string
    {
        $value = static fn (mixed $text): string => is_string($text) && $text !== '' ? $text : '—';
        $text = "Новая заявка с сайта\n\n"
            . 'Номер: ' . $lead['public_id'] . "\n"
            . 'Получена (UTC): ' . $value($lead['created_at'] ?? null) . "\n\n"
            . 'Имя: ' . $value($lead['name'] ?? null) . "\n"
            . 'Телефон: ' . $value($lead['phone'] ?? null) . "\n"
            . 'Email: ' . $value($lead['email'] ?? null) . "\n"
            . 'Компания: ' . $value($lead['company'] ?? null) . "\n"
            . 'ИНН компании: ' . $value($lead['company_inn'] ?? null) . "\n"
            . 'Город получения: ' . $value($lead['delivery_city'] ?? null) . "\n"
            . 'Страница: ' . $value($lead['page_url'] ?? null) . "\n\n"
            . "Комментарий:\n" . $value($lead['message'] ?? null) . "\n\n";
        $items = $lead['items'] ?? [];
        if ($items === []) {
            $text .= "Позиции: заявка без списка позиций.\n";
        } else {
            $text .= 'Позиции (' . count($items) . "):\n";
            foreach (array_values($items) as $position => $item) {
                $text .= ($position + 1) . '. ' . $item['article'] . ' — ' . $item['quantity'] . " шт.\n";
                if (!empty($item['product_id'])) {
                    $text .= '   Товар: ' . trim(($item['product_brand'] ?? '') . ' ' . ($item['product_title'] ?? ''))
                        . ' (артикул ' . ($item['product_sku'] ?? '') . ")\n";
                }
                if (!empty($item['catalog_terms'])) {
                    $text .= '   ' . $item['catalog_terms'] . "\n";
                }
                if (!empty($item['offer_id'])) {
                    $price = $item['unit_price'] !== null ? $item['unit_price'] . ' ' . $item['currency'] . ' за шт.' : 'цена по запросу';
                    $text .= '   Склад: ' . $item['warehouse_name'] . ', ' . $item['warehouse_city'] . "; $price; срок: "
                        . $value($item['delivery_term'] ?? null) . " (условия на момент заявки)\n";
                }
            }
        }
        if (!empty($lead['consent_at'])) {
            $text .= "\nСогласие на обработку персональных данных: " . $lead['consent_at'] . ' UTC, редакция политики '
                . $value($lead['policy_version'] ?? null) . "\n";
        }
        if ($adminUrl !== null) {
            $text .= "\nЗаявка в админке (после входа): " . $adminUrl
                . 'index.php?route=extension/cmteh/module/cmteh_leads&id=' . $lead['public_id'] . "\n";
        }

        return $text;
    }

    private static function clientText(array $lead): string
    {
        $text = 'Здравствуйте, ' . self::line($lead['name'] ?? '') . "!\n\n"
            . 'Мы получили вашу заявку. Номер заявки: ' . $lead['public_id'] . ".\n"
            . "Менеджер свяжется с вами в рабочее время.\n";
        $items = $lead['items'] ?? [];
        if ($items !== []) {
            $text .= "Заявка не резервирует товар. Менеджер подтвердит цену, наличие и срок поставки.\n";
            $text .= "\nПозиции в заявке:\n";
            foreach (array_values($items) as $position => $item) {
                $text .= ($position + 1) . '. ' . $item['article'] . ' — ' . $item['quantity'] . " шт.\n";
            }
        }

        return $text . "\nЭто письмо отправлено автоматически. Ответ на него получит менеджер СМ ТЕХНО.\n";
    }

    private static function line(string $value): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value));
    }
}
