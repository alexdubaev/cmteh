<?php

declare(strict_types=1);

namespace Cmteh;

/** Apply the current storefront copy at read time. Never write back to the CMS. */
final class StorefrontCopy
{
    private static function data(string $name): array
    {
        static $cache = [];

        return $cache[$name] ??= json_decode(file_get_contents(__DIR__ . '/' . $name . '.json'), true, 16, JSON_THROW_ON_ERROR);
    }

    /** Fields are independent. Compare nested sections as a whole, ignoring JSON object key order. */
    private static function revised(array $record, array $original, array $replacement): array
    {
        foreach ($replacement as $field => $value) {
            $previous = $original[$field] ?? null;
            $actual = $record[$field] ?? null;
            if ($actual === $previous || (is_array($previous) && is_array($actual) && $previous == $actual)) {
                $record[$field] = $value;
            }
        }

        return $record;
    }

    public static function site(array $site): array
    {
        $defaults = self::data('editorial-defaults')['site'];
        if (($site['company_name'] ?? '') !== 'СМ ТЕХНО') {
            return $site;
        }
        $site = self::revised($site, $defaults, self::data('storefront-copy')['site']);
        $site = self::revised($site, [
            'footer_text' => 'B2B-поставка запчастей для спецтехники.',
            'footer_disclaimer' => 'Условия поставки и оплаты подтверждаются менеджером в коммерческом предложении.',
        ], array_intersect_key(self::data('storefront-copy')['site'], array_flip(['footer_text', 'footer_disclaimer'])));
        $legacy = ($site['phone'] ?? '') === '+7 (812) 468-82-99';
        if ($legacy || ($site['phone'] ?? '') === '+7 911 921-22-14') {
            $site['phone'] = '+7 (911) 921-22-14';
        }
        if (($site['working_hours'] ?? null) === 'Пн–Пт · 9:00–18:00' || ($legacy && ($site['working_hours'] ?? '') === '')) {
            $site['working_hours'] = '8:00–17:30';
        }

        if (($site['address'] ?? '') === 'пр-кт Кондратьевский, д. 2, к. 4, литера А, помещ./офис 10Н/704/1'
            && str_ends_with($site['legal_address'] ?? '', $site['address'])) {
            unset($site['address']);
        }

        return $site + [
            'short_name' => 'ООО «СМ ТЕХНО»',
            'legal_name' => 'Общество с ограниченной ответственностью «СМ ТЕХНО»',
            'legal_address' => '195009, г. Санкт-Петербург, вн.тер.г. муниципальный округ Финляндский округ, пр-кт Кондратьевский, д. 2, к. 4, литера А, помещ./офис 10Н/704/1',
            'inn' => '7804702073', 'kpp' => '780401001', 'ogrn' => '1237800071410',
            'phones' => [
                ['label' => 'Городской', 'phone' => '+7 (812) 468-82-99'],
                ['label' => 'Мобильный', 'phone' => '+7 (911) 921-22-13'],
            ],
        ];
    }

    public static function home(array $home): array
    {
        if (($home['seo_description'] ?? '') === self::data('search-editorial')['home']['seo_description'][1]) {
            $home['seo_description'] = 'Оригинальные запчасти и аналоги для спецтехники. Найдите деталь по артикулу или загрузите список для расчёта. Доставка по Санкт-Петербургу и России.';
        }

        return $home;
    }

    /** Default public terms. A published editorial page takes precedence. */
    public static function servicePage(string $slug): ?array
    {
        if ($slug !== 'warranty') {
            return null;
        }

        return [
            'slug' => $slug, 'title' => 'Гарантия и возврат', 'h1' => 'Гарантия и возврат запчастей',
            'seo_title' => 'Гарантия и возврат запчастей для спецтехники — СМ ТЕХНО',
            'seo_description' => 'Как вернуть запчасть, сообщить о браке или ошибке в поставке. Порядок обращения для организаций и частных покупателей, адрес склада в Санкт-Петербурге.',
            'is_indexable' => true,
            'intro' => 'Напишите на info@cmteh.ru или позвоните по телефону +7 (911) 921-22-14. Укажите артикул и номер заказа или счёта, если он под рукой.',
            'content' => <<<'HTML'
<h2>Если обнаружили неисправность</h2>
<p>Прекратите эксплуатацию детали. Опишите, когда и как проявилась неисправность, укажите модель и серийный номер техники. Если есть возможность, приложите фотографии маркировки и дефекта. Это поможет быстрее разобраться в причине.</p>
<p>Срок гарантии на конкретную запчасть смотрите в документах изготовителя и условиях поставки. Если срок не указан, права покупателя сохраняются в пределах, установленных законом.</p>
<p>Мы примем обращение и сообщим, как передать деталь для проверки качества. Если товар приобретён для личных нужд, вы вправе участвовать в проверке. При споре о причинах недостатка продавец организует экспертизу в предусмотренных законом случаях. В зависимости от обстоятельств можно потребовать замену, ремонт, уменьшение цены или возврат денег.</p>
<h2>Возврат для организаций и ИП</h2>
<p>Для покупок в рамках предпринимательской деятельности действуют договор поставки и Гражданский кодекс РФ. Если пришла другая деталь, не хватает комплектующих или обнаружен брак, сообщите нам об этом в сроки, указанные в договоре. Перечислите расхождения и приложите акт, если его составили при приёмке.</p>
<p>Если исправная деталь больше не нужна или заказан другой артикул, возможность возврата зависит от условий договора и договорённости сторон. До отправки согласуйте с нами документы и перевозчика.</p>
<h2>Дистанционная покупка для личных нужд</h2>
<p>От исправного товара можно отказаться до передачи, а после получения — в течение семи дней. Если при доставке письменную информацию о порядке и сроках возврата не предоставили, срок составляет три месяца со дня передачи.</p>
<p>Сохраните товарный вид и потребительские свойства детали. Покупку можно подтвердить чеком, перепиской или другими доказательствами. Право на отказ от исправного товара не распространяется на изделия с индивидуально определёнными свойствами, которыми может пользоваться только заказавший их покупатель.</p>
<p>Вернём деньги не позднее десяти дней со дня предъявления требования. Из суммы могут быть вычтены расходы продавца на доставку возвращённого исправного товара от покупателя. При обнаружении недостатка действуют отдельные правила, семидневный срок на такие обращения не распространяется.</p>
<h2>Куда передать запчасть</h2>
<p>ООО «СМ ТЕХНО», 195009, Санкт-Петербург, Кондратьевский проспект, д. 2, к. 4, литера А, помещ./офис 10Н/704/1. Принимаем по рабочим дням с понедельника по пятницу с 09:00 до 17:30 по московскому времени.</p>
<p>Передать товар можно лично или дистанционно, в том числе почтой или перевозчиком с возможностью проверить состояние товара при получении. Упакуйте деталь для безопасной перевозки и сохраните номер отправления. При дистанционном возврате исправной детали расходы и риск повреждения в пути несёт покупатель.</p>
<p><a href="/contacts">Контакты и адрес на карте</a></p>
HTML,
        ];
    }

    public static function page(string $slug, array $page): array
    {
        if (str_starts_with($slug, 'storeland-')) {
            if (($page['content'] ?? '') === '<p>В этом разделе старого сайта не было опубликованных материалов. <a href="/articles">Смотреть статьи СМ ТЕХНО</a>.</p>') {
                $page['content'] = '<p>Собираете заявку из нескольких позиций? <a href="/articles/zayavka-po-spisku-artikulov">Как подготовить список артикулов в Excel</a>.</p>';
            }
            $old = 'Рады приветствовать Вас на нашем сайте! · Страница 3';
            return self::revised($page, array_fill_keys(['h1', 'title', 'seo_title'], $old),
                array_fill_keys(['h1', 'title', 'seo_title'], 'Подборка запчастей · Страница 3'));
        }
        $copy = self::data('storefront-copy')['pages'][$slug] ?? [];
        $original = self::data('editorial-defaults')['pages'][$slug] ?? [];
        $page = self::revised($page, $original, $copy);
        $search = self::data('search-editorial')['pages'][$slug] ?? [];
        $page = self::revised($page, array_map(static fn(array $pair) => $pair[1], $search), array_intersect_key($copy, $search));
        $previous = [
            'about' => 'ООО «СМ ТЕХНО», Санкт-Петербург: запчасти для спецтехники Caterpillar, John Deere и Milequip по артикулу для организаций.',
            'payment' => 'Условия оплаты запчастей для юридических лиц: безналичный расчёт, НДС, документы.',
        ];
        if (isset($previous[$slug]) && ($page['seo_description'] ?? '') === $previous[$slug]) {
            $page['seo_description'] = $copy['seo_description'];
        }

        return $page;
    }

    public static function article(array $article): array
    {
        $original = self::data('search-editorial')['article'];
        // The second stock edition linked directly to the list uploader.
        if (hash('sha256', $article['content'] ?? '') === 'e15d2cfdaa49d0b3d41f2da1c90d8092a1714036fd07cba53f6cd55736476d36') {
            $original['content'] = $article['content'];
        }

        return ($article['slug'] ?? '') === $original['slug']
            ? self::revised($article, $original, self::data('storefront-copy')['article']) : $article;
    }

    public static function product(array $product): array
    {
        $body = $product['full_description'] ?? '';
        // Require the complete catalogue template, including both paragraphs, title and SKU.
        if (($product['brand'] ?? '') === 'Caterpillar' && str_contains($body, 'Поставляем со склада и под заказ,')) {
            $prefix = '<p>' . $product['title'] . ' — запчасть для техники Caterpillar, артикул <b>' . $product['sku'] . '</b>';
            $pattern = '~^' . preg_quote($prefix, '~') . '(?:, раздел «([^<»]+)»)?\. '
                . 'Поставляем со склада и под заказ, подбираем по номеру детали и по модели машины\.'
                . '( Основной размер — [^<]+\.)?</p><p>Проверьте применимость по вашей машине: назовите модель и серийный номер'
                . ' — подтвердим, что деталь подходит, и рассчитаем срок поставки\.(?: Перечень совместимой техники — в соседней вкладке\.)?</p>$~uD';
            if (preg_match($pattern, $body, $parts)) {
                $section = rtrim($parts[1] ?? '', ';');
                $title = rtrim($product['title'], '.');
                $summary = $title === $product['sku'] ? 'Запчасть Caterpillar ' . $product['sku']
                    : $title . ' — запчасть для техники Caterpillar, артикул <b>' . $product['sku'] . '</b>';
                if ($section !== '' && !str_starts_with($section, $product['sku'] . ':')) {
                    $summary .= ', раздел «' . $section . '»';
                }
                $product['full_description'] = '<p>' . $summary . '.' . ($parts[2] ?? '') . '</p>';
                return $product;
            }
        }

        // First 128 bits of SHA-256 for the two original fields of each truncated import.
        // Match separately so an editor can replace either field without restoring the other.
        $original = self::data('imported-copy')[$product['slug']] ?? null;
        if (!$original) {
            return $product;
        }
        if (substr(hash('sha256', $product['seo_description'] ?? ''), 0, 32) === $original[1]) {
            $product['seo_description'] = null;
        }
        if (substr(hash('sha256', $body), 0, 32) !== $original[0]) {
            return $product;
        }
        if ($product['sku'] === '1F-2771') {
            $product['full_description'] = '<p>Шарикоподшипник Caterpillar 1F-2771 из легированной стали. Внутренний диаметр 60 мм, наружный 110 мм, ширина 22 мм.</p>'
                . '<p>В каталоге указаны модели D6T, D7H, D9L, D10N, 834B, 988, 992, 966K, 777, 776, 24H и 140. Для проверки конкретного узла пришлите серийный номер машины.</p>';
            return $product;
        }

        $title = $product['title'];
        $hint = match (true) {
            preg_match('/форсунк/iu', $title) === 1 => 'Для подбора форсунки пришлите номер с её корпуса и серийный номер двигателя. Укажите, сколько форсунок меняете.',
            preg_match('/топливный насос/iu', $title) === 1 => 'Сверьте маркировку насоса и номер на табличке двигателя. Если меняете насос в сборе, приложите фото его разъёмов и штуцеров.',
            preg_match('/фильтр|водоотделитель/iu', $title) === 1 => 'Сравните артикул с маркировкой на старом фильтре. Если номер стёрся, пришлите фото корпуса, крепления и таблички машины.',
            preg_match('/подшипник|вкладыш/iu', $title) === 1 => 'Для проверки размера укажите маркировку, внутренний и наружный диаметры и ширину. Если узел уже ремонтировали, сообщите об этом при заказе.',
            preg_match('/датчик|реле|жгут|выключатель|разъ[её]м/iu', $title) === 1 => 'Приложите фото маркировки и разъёма со стороны контактов. Напишите, где установлен этот элемент и сколько проводов к нему подходит.',
            preg_match('/гидроцилиндр|гидравлическ\p{L}* цилиндр/iu', $title) === 1 => 'Укажите, какой механизм приводит в движение гидроцилиндр. Приложите фото его маркировки и запишите диаметр штока.',
            preg_match('/электромагнитный клапан|соленоид/iu', $title) === 1 => 'Перепишите маркировку катушки и напряжение. Приложите фото разъёма и укажите, нужен клапан в сборе или только катушка.',
            preg_match('/крестов|шарнир/iu', $title) === 1 => 'Укажите, на каком валу стоит шарнир. Для проверки крестовины пришлите диаметр чашки подшипника и расстояние между торцами противоположных чашек.',
            preg_match('/шестерн|зубчат|сателлит/iu', $title) === 1 => 'Укажите узел и число зубьев. Если у вас есть схема редуктора или коробки передач, отметьте нужную позицию на ней.',
            preg_match('/цилиндр|порш|гильз|кольцо.*масл/iu', $title) === 1 => 'Пришлите модель и серийный номер двигателя. Укажите диаметр цилиндра и количество деталей, которое требуется для ремонта.',
            preg_match('/ремень|натяжитель|ролик/iu', $title) === 1 => 'Для проверки привода укажите маркировку ремня и узел, который он приводит в движение. Можно приложить фото схемы прокладки ремня.',
            preg_match('/клапан|седло/iu', $title) === 1 => 'Для проверки по каталогу двигателя укажите его серийный номер и положение детали. Если есть схема головки блока, отметьте нужную позицию.',
            preg_match('/ковша|комплект пальца/iu', $title) === 1 => 'Пришлите фото крепления и маркировку зуба ковша. Укажите количество зубьев и нужны ли к ним пальцы и шайбы.',
            preg_match('/уплотн|прокладк|сальник/iu', $title) === 1 => 'Укажите узел и место установки уплотнения. Если деталь снята, приложите фото с линейкой и запишите размеры в миллиметрах.',
            preg_match('/генератор|стартер/iu', $title) === 1 => 'Сфотографируйте табличку с номером и напряжением. Добавьте фото креплений и клемм со стороны подключения проводов.',
            default => 'Чтобы проверить номер по каталогу, пришлите модель и серийный номер машины. Если есть схема узла, отметьте на ней нужную деталь.',
        };
        $facts = '';
        if (preg_match('/• ширина (\d+) мм • высота (\d+) мм/u', $body, $size)) {
            $facts = " Ширина {$size[1]} мм, высота {$size[2]} мм.";
        } elseif (preg_match('/Размеры: ID ([0-9.]+) мм, сечение ([0-9.]+) мм/u', $body, $size)) {
            $facts = " Внутренний диаметр {$size[1]} мм, сечение {$size[2]} мм.";
        } elseif (preg_match('/Логистические параметры [^:]+: (вес [^<]+\.)/u', $body, $dimensions)) {
            $facts = ' Для расчёта доставки — ' . $dimensions[1];
        }
        $product['full_description'] = '<p>' . htmlspecialchars(rtrim($title, '. ') . '.' . $facts . ' ' . $hint, ENT_QUOTES, 'UTF-8') . '</p>';

        return $product;
    }

    public static function brand(array $brand): array
    {
        $copy = self::data('brand-copy')[$brand['slug']] ?? null;
        if (!$copy || $copy['name'] !== $brand['name']) {
            return $brand;
        }
        $description = trim($brand['description'] ?? '');
        if ($description === '' || in_array($description, $copy['previous'], true)) {
            $brand['description'] = $copy['description'];
        }
        foreach (['seo_title', 'seo_description'] as $field) {
            if (trim($brand[$field] ?? '') === '') {
                $brand[$field] = $copy[$field];
            }
        }

        return $brand;
    }
}
