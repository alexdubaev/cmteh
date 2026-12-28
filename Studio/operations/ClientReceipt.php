<?php
declare(strict_types=1);
namespace Cmteh;
require_once __DIR__.'/ReceiptParts.php';

final class ClientReceipt
{
    public static function compose(array $settings,array $data,string $kind,int $number): array
    {
        $to = [SmtpMailer::email($data['email'])];
        $id = $data['public_id'];
        if (!preg_match('/^[a-f0-9-]{36}$/D',$id)) throw new \RuntimeException();
        $title = "Заявка СМТ-$number принята";
        $site = $settings['site'] ?? [];
        $email = $site['email'] ?? null;
        try { $email = SmtpMailer::email($email); } catch (\InvalidArgumentException) { $email = $settings['from']; }
        $phone = $site['phone'] ?? '';
        $tel = $phone ? CatalogInput::phoneHref($phone) : null;
        $msg = SmtpMailer::headers($settings,$to,$title,"cmteh-$kind-ack-$id",$email);
        [$parts,$partial] = ReceiptParts::read($data);
        $intro = 'Спасибо за заявку! Проверим наличие, цены и сроки поставки и свяжемся с вами.';
        $footer = 'Если хотите изменить заявку, ответьте на это письмо.';
        $note = '';
        if (($data['input_kind']??'')==='file') $note = 'Файл получен. Менеджер проверит все позиции по оригиналу.';
        elseif ($partial) $note = 'Менеджер проверит полный список по вашей заявке.';
        $text = "СМ ТЕХНО\n$title\n\n$intro\n\n";
        $html = '<!doctype html><html lang="ru"><body style="margin:0;background:#f3f4f6;padding:14px;font:16px/1.5 Arial,sans-serif;color:#181a1d"><div style="max-width:560px;background:#fff;margin:auto;border-radius:14px;overflow:hidden">'
            .'<div style="background:#151618;color:#ffd12b;padding:16px 22px;font-size:19px;font-weight:bold;border-bottom:4px solid #ffd12b">СМ ТЕХНО</div>'
            .'<div style="padding:22px"><h1 style="font-size:23px;margin:0 0 12px">'.$title.'</h1>'.$intro;
        if ($parts) {
            $heading = $partial?'Распознанные позиции':'Запрошенные запчасти';
            $text .= $heading."\n";
            $html .= '<h2 style="font-size:17px;margin:22px 0 6px">'.$heading.'</h2><table style="width:100%;border-collapse:collapse;font:15px Arial,sans-serif">';
            foreach ($parts as [$article,$qty,$name]) {
                $amount = $qty!=='' ? "$qty шт." : '';
                $text .= trim("$article  $amount  $name")."\n";
                $html .= '<tr><td style="padding:12px 0;border-top:1px solid #dedfe1;word-break:break-word"><b>'.htmlspecialchars($article).'</b>'
                    .($name!==''?'<br><span style="color:#565e67">'.htmlspecialchars($name).'</span>':'')
                    .'</td><td style="white-space:nowrap;text-align:right;padding-left:10px;border-top:1px solid #dedfe1">'.$amount.'</td></tr>';
            }
            $html .= '</table>';
        }
        if ($note!=='') { $text .= "\n$note\n"; $html .= '<p>'.$note.'</p>'; }
        $text .= "\n$footer\nСМ ТЕХНО\n".($tel ? "$phone\n" : '').$email;
        $html .= '<p>'.$footer.'</p>'
            .($tel ? '<a style="color:#202226;font-weight:bold" href="'.htmlspecialchars($tel).'">'.htmlspecialchars($phone).'</a><br>' : '')
            .'<a style="color:#202226" href="mailto:'.htmlspecialchars($email).'">'.htmlspecialchars($email).'</a></div></div></body></html>';
        $alt="receipt-$id";
        $msg .= "Content-Type: multipart/alternative; boundary=\"$alt\"\r\n\r\n";
        foreach (['plain'=>$text,'html'=>$html] as $type=>$body) {
            $msg .= "--$alt\r\nContent-Type: text/$type; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($body));
        }
        return [$to,$msg."--$alt--\r\n"];
    }
}
