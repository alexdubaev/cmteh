<?php

declare(strict_types=1);

use Cmteh\StorefrontCopy;
use Cmteh\StorefrontSeo;

// No database or credentials required. Run with php opencart/tests/storefront-copy.php from Studio.
$system = dirname(__DIR__) . '/extension/cmteh/system';
require_once $system . '/StorefrontCopy.php';
require_once $system . '/StorefrontSeo.php';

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

foreach (['delivery', 'payment', 'contacts', 'about', 'articles', 'brands', 'request'] as $slug) {
    $record = ['id' => 'storefront-' . $slug, 'slug' => $slug] + $stock['pages'][$slug];
    $record['title'] = 'Название из CMS';
    $record['h1'] = 'Заголовок из CMS';
    $record['intro'] = 'Вступление редактора';
    $record['content'] = '<p><strong>Текст редактора</strong></p>';
    $record['sections'] = [['section_type' => 'custom', 'title' => 'Добавленный раздел', 'text' => '<p>Новые условия</p>', 'items' => []]];
    $record['seo_title'] = 'Заголовок для поиска';
    $record['seo_description'] = 'Описание для поиска';
    checkCopy(StorefrontCopy::page($slug, $record) === $record, "An editor's changes to storefront-$slug were lost.");
}
checkCopy(str_contains($delivery['sections'][0]['title'], 'Порядок поставки'), 'The original delivery section must remain identifiable before an editor replaces it.');

$custom = $stock['pages']['delivery'];
$custom['sections'][0]['items'][0]['text'] = 'Позвоните получателю за час до доставки.';
$custom['intro'] = '';
$custom['seo_title'] = 'Условия перевозки';
$changed = StorefrontCopy::page('delivery', $custom);
checkCopy($changed['sections'] === $custom['sections'] && $changed['intro'] === '' && $changed['seo_title'] === $custom['seo_title'],
    'An edited section, an explicitly empty field or a custom title was replaced.');

$site = ['id' => 'mock-site', 'company_name' => 'СМ ТЕХНО', 'phone' => '+7 911 921-22-14', 'working_hours' => 'Пн–Пт · 9:00–18:00'];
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
$claim = 'Поставляем со склада и под заказ, подбираем по номеру детали и по модели машины.';
$part = ['slug' => 'cat-108-1153', 'brand' => 'Caterpillar', 'title' => 'Фильтр коробки передач', 'sku' => '108-1153',
    'full_description' => '<p>Фильтр коробки передач — запчасть для техники Caterpillar, артикул <b>108-1153</b>, раздел «108-1153: Гидравлический фильтр». '
        . $claim . '</p><p>Проверьте применимость по вашей машине: назовите модель и серийный номер — подтвердим, что деталь подходит, и рассчитаем срок поставки.</p>'];
$revision = $part;
$revision['full_description'] .= '<p>Правка редактора для новой поставки.</p>';
checkCopy(StorefrontCopy::product($revision) === $revision, 'A stock sentence triggered replacement in manually revised content.');
$clean = StorefrontCopy::product($part);
checkCopy(!str_contains($clean['full_description'], $claim) && str_contains($clean['full_description'], $part['title'])
    && StorefrontCopy::product($clean) === $clean,
    'Removing the stock claim changed the part name or was not idempotent.');

$bearing = ['title' => 'Игольчатый подшипник CAT 177-6738', 'brand' => 'Caterpillar', 'sku' => '177-6738'];
$snippet = StorefrontSeo::productDescription($bearing,
    '<p>Игольчатый подшипник CAT 177-6738. Для проверки размера укажите маркировку, внутренний и наружный диаметры и ширину. Если узел уже ремонтировали, сообщите об этом при заказе.</p>');
checkCopy(substr_count($snippet, '177-6738') === 1 && str_contains($snippet, 'Caterpillar') && str_contains($snippet, 'укажите маркировку'),
    'A repeated title displaced the selection advice in the search description.');

echo "PASS: delivery threshold, CMS edits, contacts, 12 brands, product copy and repeatability.\n";
