<?php

declare(strict_types=1);

use Cmteh\StorefrontCopy;

// No database or credentials required. Run with php opencart/tests/storefront-copy.php from Studio.
$system = dirname(__DIR__) . '/extension/cmteh/system';
require_once $system . '/StorefrontCopy.php';

function checkCopy(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

$stock = json_decode(file_get_contents($system . '/editorial-defaults.json'), true, 16, JSON_THROW_ON_ERROR);
$delivery = StorefrontCopy::page('delivery', $stock['pages']['delivery']);
$intro = preg_replace('/\s+/u', ' ', $delivery['intro']);
checkCopy(str_contains($intro, '700 ₽') && str_contains($intro, 'меньше 30 000 ₽')
    && preg_match('/от 30 000 ₽ включительно .*бесплатно/iu', $intro) === 1,
    'The order at exactly 30,000 roubles must qualify for free local delivery.');
checkCopy(StorefrontCopy::page('delivery', $delivery) === $delivery, 'Applying the delivery copy twice changed the result.');

$custom = $stock['pages']['delivery'];
$custom['sections'][0]['items'][0]['text'] = 'Позвоните получателю за час до доставки.';
$custom['intro'] = '';
$custom['seo_title'] = 'Условия перевозки';
$changed = StorefrontCopy::page('delivery', $custom);
checkCopy($changed['sections'] === $custom['sections'] && $changed['intro'] === '' && $changed['seo_title'] === $custom['seo_title'],
    'An edited section, an explicitly empty field or a custom title was replaced.');

$site = ['company_name' => 'СМ ТЕХНО', 'phone' => '+7 911 921-22-14', 'working_hours' => 'Пн–Пт · 9:00–18:00'];
$published = StorefrontCopy::site($site);
checkCopy($published['phone'] === '+7 (911) 921-22-14' && $published['working_hours'] === '8:00–17:30'
    && count($published['phones']) === 2 && StorefrontCopy::site($published) === $published,
    'Published phone numbers or working hours differ from the approved contact details.');
$published['phones'] = [];
$published['working_hours'] = '10:00–16:00';
checkCopy(StorefrontCopy::site($published) === $published, 'Custom contact details were replaced.');

$brands = ['caterpillar' => 'Caterpillar', 'john-deere' => 'John Deere', 'milequip' => 'Milequip', 'komatsu' => 'Komatsu',
    'volvo' => 'Volvo', 'hitachi' => 'Hitachi', 'jcb' => 'JCB', 'doosan' => 'Doosan', 'cnh' => 'CNH',
    'claas' => 'CLAAS', 'perkins' => 'Perkins', 'sany' => 'SANY'];
$seen = [];
foreach ($brands as $slug => $name) {
    $record = compact('slug', 'name') + ['description' => ''];
    $brand = StorefrontCopy::brand($record);
    foreach (['description', 'seo_title', 'seo_description'] as $field) {
        $value = trim($brand[$field] ?? '');
        checkCopy($value !== '' && !isset($seen[$field][$value]), "Missing or duplicate $field for $slug.");
        $seen[$field][$value] = true;
    }
    checkCopy(StorefrontCopy::brand($brand) === $brand, "Repeated application changed $slug.");
    $brand['description'] = 'Описание редактора';
    $brand['seo_title'] = 'Заголовок редактора';
    $brand['seo_description'] = 'Описание из CMS';
    checkCopy(StorefrontCopy::brand($brand) === $brand, "Replaced custom fields for $slug.");
}

$part = ['slug' => 'milequip-223-9159', 'title' => 'Промежуточное кольцо', 'sku' => '223-9159',
    'full_description' => '<p>Промежуточное кольцо для ремонта двигателя.</p>', 'seo_description' => 'Промежуточное кольцо'];
checkCopy(StorefrontCopy::product($part) === $part, 'A manually edited part description was altered.');
$part['full_description'] = '<p>Промежуточное кольцо. Поставляем со склада и под заказ, подбираем по номеру детали и по модели машины.</p>';
$clean = StorefrontCopy::product($part);
checkCopy($clean['full_description'] === '<p>Промежуточное кольцо.</p>' && StorefrontCopy::product($clean) === $clean,
    'Removing the stock claim changed the part name or was not idempotent.');

echo "PASS: delivery threshold, CMS edits, contacts, 12 brands, product copy and repeatability.\n";
