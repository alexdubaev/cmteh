<?php
declare(strict_types=1);
namespace Cmteh;

final class ManagerLetter
{
    public static function number(\PDO $db, string $key): int
    {
        $db->prepare('INSERT INTO requests(request_key) SELECT ? WHERE NOT EXISTS (SELECT 1 FROM requests WHERE request_key=?)')->execute([$key,$key]);
        $read = $db->prepare('SELECT number FROM requests WHERE request_key=?');
        $read->execute([$key]);
        return (int)$read->fetchColumn() ?: throw new \RuntimeException('Number unavailable');
    }

    public static function compose(array $settings, array $data, string $kind, int $number): string
    {
        $title = "Заявка СМТ-$number";
        $fields = [];
        foreach (['name'=>'Отправитель','company'=>'Компания','company_inn'=>'ИНН','phone'=>'Телефон',
                  'email'=>'Почта','delivery_city'=>'Город доставки','message'=>'Комментарий'] as $k=>$label) {
            $value = trim((string)($data[$k] ?? ''));
            if ($value !== '') $fields[$label] = $value;
        }
        $items = [];
        foreach ($data['items'] ?? [] as $item) {
            $line = $item['article'].' — '.$item['quantity'].' шт.';
            $product = trim((string)($item['product_title'] ?? ''));
            if ($product !== '' && $product !== $item['article']) $line .= ' · '.$product;
            if (isset($item['unit_price'])) $line .= ' · '.$item['unit_price'].' '.($item['currency'] === 'RUB' ? '₽' : $item['currency']).' за шт.';
            if (!empty($item['catalog_terms'])) $line .= "\n".$item['catalog_terms'];
            $items[] = $line;
        }
        if ($items) $fields['Запчасти'] = implode("\n",$items);
        if (($data['input_kind'] ?? '') === 'text') $fields['Список запчастей'] = $data['list_text'];
        $file = ($data['input_kind'] ?? '') === 'file' ? $data['attachment'] ?? [] : null;
        if ($file !== null) {
            if (!isset($file['bytes'],$file['filename'],$file['mime'],$data['file_hash'])
                || !hash_equals($data['file_hash'],hash('sha256',$file['bytes']))
                || !preg_match('~^[a-z0-9.+-]+/[a-z0-9.+-]+$~iD',$file['mime'])) throw new \RuntimeException('Invalid attachment');
            $fields['Файл'] = $file['filename'];
            $verdict = QuoteAttachment::inspect(['file_hash'=>$data['file_hash']] + $file);
            if ($verdict === 'table') {
                $fields['Список из файла'] = $file['bytes'];
                $file = null;
            } elseif ($verdict !== 'clean') {
                $fields['Карантин'] = ($verdict === 'infected' ? 'Антивирус обнаружил угрозу.' : 'Антивирусная проверка недоступна.')
                    .' Файл сохранён без пересылки. Найдите расценку в админке по номеру записи. Не открывайте файл до проверки.';
                $fields['Номер записи'] = $data['public_id'];
                $file = null;
            }
        }
        $plain = $title."\n";
        $html = '<div lang="ru" style="font:16px/1.5 Arial,sans-serif;color:#191c20;max-width:600px;margin:auto;border-top:5px solid #ffd12b;padding:18px"><strong style="font-size:24px">'.$title.'</strong>';
        foreach ($fields as $label=>$value) {
            $plain .= "\n".$label."\n".$value."\n";
            $html .= '<div style="margin-top:16px;color:#565e67;font-size:13px">'.$label.'</div><div style="overflow-wrap:anywhere;white-space:pre-wrap">'.htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</div>';
        }
        $id = $data['public_id'];
        if (!preg_match('/^[a-f0-9-]{36}$/D',$id)) throw new \RuntimeException('Invalid reference');
        $msg = SmtpMailer::headers($settings,$settings['to'],$title,"cmteh-$kind-$id",$fields['Почта'] ?? null);
        $mix = "mixed-$id";
        $alt = "alt-$id";
        if ($file !== null) $msg .= "Content-Type: multipart/mixed; boundary=\"$mix\"\r\n\r\n--$mix\r\n";
        $msg .= "Content-Type: multipart/alternative; boundary=\"$alt\"\r\n\r\n";
        foreach (['plain'=>$plain,'html'=>$html.'</div>'] as $type=>$body) {
            $msg .= "--$alt\r\nContent-Type: text/$type; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($body));
        }
        $msg .= "--$alt--\r\n";
        if ($file !== null) {
            $msg .= "--$mix\r\nContent-Type: {$file['mime']}\r\nContent-Disposition: attachment";
            preg_match_all('/(?:%[A-F0-9]{2}|[A-Za-z0-9_.~-]){1,14}/',rawurlencode($file['filename']),$parts);
            foreach ($parts[0] as $i=>$part) $msg .= ";\r\n filename*$i*=".($i===0?"UTF-8''":'').$part;
            $msg .= "\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($file['bytes']))."--$mix--\r\n";
        }
        return $msg;
    }
}
