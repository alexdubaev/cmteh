<?php

declare(strict_types=1);

namespace Cmteh;

use InvalidArgumentException;
use JsonException;
use stdClass;

require_once __DIR__ . '/CatalogInput.php';
require_once __DIR__ . '/Privacy.php';

final class LeadInput
{
    public static function parse(string $raw): array
    {
        try {
            $body = json_decode($raw, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('Проверьте данные заявки.');
        }
        if (!$body instanceof stdClass) {
            throw new InvalidArgumentException('Проверьте данные заявки.');
        }
        if (self::field($body, 'website', 1000) !== null) {
            throw new InvalidArgumentException('Проверьте данные заявки.');
        }
        if (property_exists($body, 'attachments') || property_exists($body, 'attachment_manifest')) {
            throw new InvalidArgumentException('Вложения к заявке недоступны.');
        }
        $policyVersion = Privacy::requireConsent($body);

        $name = self::field($body, 'name', 100);
        if ($name === null || mb_strlen($name, 'UTF-8') < 2) {
            throw new InvalidArgumentException('Укажите имя длиной от 2 до 100 символов.');
        }

        $phone = self::field($body, 'phone', 40);
        if ($phone !== null) {
            $digits = preg_replace('/[^0-9]/', '', $phone);
            if (mb_strlen($phone, 'UTF-8') < 7 || !preg_match('/^\+?[0-9() .-]+$/D', $phone)
                || strlen($digits) < 7) {
                throw new InvalidArgumentException('Укажите корректный телефон.');
            }
            $phone = (str_starts_with($phone, '+') ? '+' : '') . $digits;
        }

        $email = self::field($body, 'email', 254);
        if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Укажите корректный email.');
        }
        if ($phone === null && $email === null) {
            throw new InvalidArgumentException('Укажите телефон или email.');
        }

        $company = self::field($body, 'company', 1000);
        $message = self::field($body, 'message', 3000, true);
        $combined = implode("\n\n", array_filter([
            $company !== null ? 'Компания: ' . $company : null,
            $message,
        ], static fn (?string $part): bool => $part !== null));
        if (mb_strlen($combined, 'UTF-8') > 3000) {
            throw new InvalidArgumentException('Компания и комментарий вместе превышают 3000 символов.');
        }

        $pageUrl = self::field($body, 'page_url', 1000);
        if ($pageUrl !== null) {
            $parts = parse_url($pageUrl);
            if (!filter_var($pageUrl, FILTER_VALIDATE_URL) || !is_array($parts)
                || !in_array($parts['scheme'] ?? null, ['http', 'https'], true)
                || isset($parts['user']) || isset($parts['pass'])) {
                throw new InvalidArgumentException('Укажите корректный адрес страницы.');
            }
        } elseif (defined('HTTP_SERVER')) {
            $pageUrl = Database::siteUrl();
        }
        $items = self::items($body);
        $intent = property_exists($body, 'intent') ? self::field($body, 'intent', 16) : null;
        if (property_exists($body, 'intent') && $intent !== 'quick') {
            throw new InvalidArgumentException('Проверьте тип обращения.');
        }
        if ($intent === 'quick' && $items !== []) {
            throw new InvalidArgumentException('Короткое обращение не может содержать позиции корзины.');
        }
        if ($intent !== 'quick' && $items === [] && rtrim((string) parse_url($pageUrl ?? '', PHP_URL_PATH), '/') === '/request') {
            throw new InvalidArgumentException('Добавьте позиции в корзину перед отправкой заявки.');
        }

        $key = self::field($body, 'request_key', 36);
        if ($key !== null && !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $key)) {
            throw new InvalidArgumentException('Проверьте идентификатор заявки.');
        }

        $data = [
            $key === null ? self::uuid() : strtolower($key),
            [
                'name' => $name,
                'phone' => $phone,
                'email' => $email === null ? null : self::normalizeEmail($email),
                'company' => $company,
                'message' => $message,
                'page_url' => $pageUrl,
                'items' => $items,
                'policy_version' => $policyVersion,
            ],
        ];
        if ($intent === 'quick') {
            $data[1]['intent'] = 'quick';
        }
        if (property_exists($body, 'shown_terms')) {
            $data[1]['shown_terms'] = self::shownTerms($body->shown_terms, $body->request_items ?? []);
        }
        // Optional fields (MK-12) are appended only when present, keeping earlier fingerprints unchanged.
        $city = self::field($body, 'delivery_city', 100);
        if ($city !== null) {
            $data[1]['delivery_city'] = $city;
        }
        $inn = self::field($body, 'company_inn', 20);
        if ($inn !== null) {
            $inn = preg_replace('/[\s-]+/u', '', $inn);
            if (!preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D', $inn)) {
                throw new InvalidArgumentException('Укажите ИНН из 10 или 12 цифр.');
            }
            $data[1]['company_inn'] = $inn;
        }

        return $data;
    }

    /** Browser observations only. Never use these values for pricing or stock decisions. */
    private static function shownTerms(mixed $values, array $items): array
    {
        $error = 'Обновите корзину и проверьте условия по товарам.';
        if (!is_array($values) || count($values) !== count($items)) {
            throw new InvalidArgumentException($error);
        }
        $terms = [];
        foreach ($values as $index => $value) {
            if ($value === null) continue;
            if (!$value instanceof stdClass || !isset($items[$index]->product_id) || isset($items[$index]->offer_id)
                || !is_string($value->shown_at ?? null)
                || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/D', $value->shown_at)
                || !in_array($value->availability_status ?? null, ['in_stock', 'on_request', 'out_of_stock'], true)
                || !property_exists($value, 'price')) {
                throw new InvalidArgumentException($error);
            }
            $price = $value->price;
            if ($price !== null && ((!is_int($price) && !is_float($price)) || !is_finite($price)
                || $price < 0 || $price > 9999999999999.99
                || !is_string($value->currency ?? null) || !preg_match('/^[A-Z]{3}$/D', $value->currency))) {
                throw new InvalidArgumentException($error);
            }
            $terms[$index] = [
                'shown_at' => $value->shown_at,
                'price' => $price === null ? null : number_format($price, 2, '.', ''),
                'currency' => $price === null ? '' : $value->currency,
                'availability_status' => $value->availability_status,
            ];
        }
        return $terms;
    }

    /** Explicit operation; legacy parse and its fingerprint property order stay unchanged. */
    public static function parseWarehouse(string $raw): array
    {
        [$key, $data] = self::parse($raw);
        $body = json_decode($raw, false, 32, JSON_THROW_ON_ERROR);
        $selected = 0;
        foreach ($body->request_items ?? [] as $position => $item) {
            $hasId = property_exists($item, 'offer_id');
            $hasVersion = property_exists($item, 'offer_version');
            if (!$hasId && !$hasVersion) continue;
            if (!$hasId || !$hasVersion || !isset($data['items'][$position]['product_id'])
                || !is_string($item->offer_id) || !preg_match('/^[1-9][0-9]{0,19}$/D', $item->offer_id)
                || !is_string($item->offer_version) || !preg_match('/^[a-f0-9]{64}$/D', $item->offer_version)) {
                throw new InvalidArgumentException('Выберите склад заново.');
            }
            $data['items'][$position]['offer_id'] = $item->offer_id;
            $data['items'][$position]['offer_version'] = $item->offer_version;
            $selected++;
        }
        if (!$selected) throw new InvalidArgumentException('Выберите предложение склада.');
        $data['warehouse_contract'] = 1;
        return [$key, $data];
    }

    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }

    private static function items(stdClass $body): array
    {
        if (!property_exists($body, 'request_items')) {
            return [];
        }
        if (!is_array($body->request_items) || count($body->request_items) > 100) {
            throw new InvalidArgumentException('Проверьте список позиций. Максимум 100 позиций.');
        }

        $items = [];
        foreach ($body->request_items as $item) {
            if (!$item instanceof stdClass) {
                throw new InvalidArgumentException('Проверьте список позиций.');
            }
            $article = self::field($item, 'article', 128);
            $quantity = $item->quantity ?? null;
            if ($article === null || (!is_int($quantity) && !is_float($quantity))
                || $quantity < 1 || $quantity > 100000 || (int) $quantity != $quantity) {
                throw new InvalidArgumentException('Укажите артикул и целое количество от 1 до 100 000.');
            }
            $parsed = ['article' => $article, 'quantity' => (int) $quantity];
            if (property_exists($item, 'product_id')) {
                $id = CatalogInput::text($item->product_id, 160, 'product_id', true);
                $parsed['product_id'] = $id;
            }
            $items[] = $parsed;
        }

        return $items;
    }

    private static function field(stdClass $body, string $field, int $limit, bool $multiline = false): ?string
    {
        $value = $body->{$field} ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException('Проверьте данные заявки.');
        }

        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $control = $multiline ? '/[\x00-\x08\x0B-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/';
        if (mb_strlen($value, 'UTF-8') > $limit || preg_match($control, $value)) {
            throw new InvalidArgumentException('Проверьте длину и формат полей заявки.');
        }

        return $value;
    }

    private static function normalizeEmail(string $email): string
    {
        $at = strrpos($email, '@');

        return substr($email, 0, $at + 1) . strtolower(substr($email, $at + 1));
    }
}
