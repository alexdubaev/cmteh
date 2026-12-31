<?php
declare(strict_types=1);

use Cmteh\MaxBot\{Dialogue,Documents,Recognition,Webhook};

if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/Webhook.php';
require_once __DIR__.'/Recognition.php';
function expect(bool $ok): void {
    if (!$ok) throw new RuntimeException('check failed at '.debug_backtrace()[0]['line']);
}
$dir=sys_get_temp_dir().'/cm-max-scan-'.bin2hex(random_bytes(6));
mkdir($dir,0700);
try {
    foreach (['http://i.oneme.ru/a','https://i.oneme.ru.example.org/','https://a@i.oneme.ru/',
        'https://127.0.0.1/','https://example.org','https://cdn.max.ru:8443/x'] as $bad) {
        try { Documents::host($bad); throw new LogicException('unsafe'); } catch (RuntimeException) {}
    }
    expect(Documents::host('https://i.oneme.ru/i?x=3')==='i.oneme.ru');
    $f=$dir.'/parts.xlsx';
    $z=new ZipArchive();
    expect($z->open($f,ZipArchive::CREATE)===true);
    $z->addFromString('xl/workbook.xml','<workbook/>');
    $z->addFromString('xl/sharedStrings.xml','<sst><si><r><t>SU</t></r><r><t>64596</t></r></si></sst>');
    $z->addFromString('xl/worksheets/sheet1.xml','<sheet><row><c r="A1"><v>2</v></c><c r="H1" t="s"><v>0</v></c></row></sheet>');
    $z->addFromString('xl/worksheets/sheet2.xml','<sheet><row><c t="inlineStr" r="C3"><is><t>1F-2771</t></is></c><c r="D3"><v>3</v></c></row></sheet>');
    $z->close();
    $no=fn()=>throw new LogicException('unexpected call');
    $text=Documents::read(file_get_contents($f),'xlsx',$no);
    expect(str_contains($text,"A: 2\tH: SU64596")&&str_contains($text,'C: 1F-2771'));
    $z->open($f);
    $z->addFromString('xl/sharedStrings.xml','<!DOCTYPE internal><sst/>');
    $z->close();
    try {Documents::read(file_get_contents($f),'xlsx',$no);throw new LogicException('DTD');}catch(RuntimeException){}
    expect(Documents::read(mb_convert_encoding("Масло;2;JD123",'Windows-1251','UTF-8'),'csv',$no)==='Масло;2;JD123');
    $catalog=static function($codes) {
        $matches=[];
        foreach ($codes as $sku) if (in_array($sku,['SU64596','1F-2771','001234','R130753'],true)) {
            $matches[]=['article'=>$sku,'status'=>'matched','products'=>[['sku'=>$sku,'title'=>'Деталь','price_status'=>'fixed','currency'=>'RUB','price'=>15100]]];
        }
        return $matches;
    };
    $missed=new Recognition($no,$no,fn()=>[],$catalog);
    $res=$missed->run([['text'=>"A: 2\tB: шт\tC: Барабан\tD: SU64596\nR130753;4\n1F-2771 | 3 шт"]]);
    expect(array_column($res['rows'],1)===[2,4,3]);
    $read=0;
    $recognition=new Recognition(function($url) use(&$read,$text){$read++;return $text."\n001234\nZZ000";},$no,
        fn()=>[['SU64596',2],['FAKE99',4],['ZZ000',null],['001234',1]],$catalog);
    $recognize=fn($sources)=>$recognition->run($sources);
    $send=function($url,$body)use(&$sent,&$fail) {
        if (str_starts_with($url,'/messages')) {
            if ($fail??false) throw new RuntimeException('offline');
            $sent=$body;
        }
    };
    $secret=bin2hex(random_bytes(24));
    $make=fn()=>new Dialogue(fn($q)=>[],$no,$no);
    $started=0;
    $hook=new Webhook($dir,$secret,$send,$make,function()use($dir,$secret,&$started) {
        $stripe=hash_hmac('sha256','555',$secret)[0];
        $handle=fopen($dir.'/lock-'.$stripe,'c');
        expect(flock($handle,LOCK_EX|LOCK_NB));
        fclose($handle);
        $started++;
    });
    $person=['user_id'=>555];
    $msg=['recipient'=>['chat_type'=>'dialog'],'sender'=>$person];
    $file=['type'=>'file','filename'=>'private.xlsx','payload'=>['url'=>'https://i.oneme.ru/a?secret']];
    $upload=fn()=>$hook->process(['update_type'=>'message_created','timestamp'=>1,'message'=>$msg+['body'=>['mid'=>uniqid(),'attachments'=>[$file]]]]);
    $press=function($label)use(&$sent,$person,$msg,$hook) {
        foreach ($sent['attachments'][0]['payload']['buttons'] as $row) foreach ($row as $b) if ($b['text']===$label) {
            $u=['update_type'=>'message_callback','timestamp'=>102,'message'=>$msg,
                'callback'=>['user'=>$person,'callback_id'=>uniqid(),'payload'=>$b['payload']]];
            $hook->process($u);return $u;
        }
        throw new RuntimeException('missing '.$label);
    };
    $upload();$hook->drain($recognize);
    expect(!$read&&str_contains($sent['text'],'DeepSeek')&&!str_contains(json_encode($sent),'private'));
    $press('Отменить');$hook->drain($recognize);expect(!$read);
    $upload();$u=$press('Распознать с ИИ');$hook->process($u);
    $fail=true;
    $hook->drain($recognize);$fail=false;
    $hook->drain($recognize);$hook->drain($recognize);
    expect($started===1&&$read===1&&str_contains($sent['text'],'В каталоге — 3')&&!str_contains($sent['text'],'FAKE99'));
    expect(str_contains($sent['text'],'SU64596 × 2')&&str_contains($sent['text'],'1F-2771')&&str_contains($sent['text'],'ZZ000'));
    $press('Исправить');
    $hook->process(['update_type'=>'message_created','timestamp'=>1,'message'=>$msg+['body'=>['mid'=>uniqid(),'text'=>'Удалить 2']]]);
    expect(!str_contains($sent['text'],'ZZ000'));
    $press('Добавить в заявку');expect(str_contains($sent['text'],'Состав заявки'));
    $upload();$press('Распознать с ИИ');
    $hook->drain(function($sources)use($hook,$person,$recognize) {
        $hook->process(['update_type'=>'bot_stopped','timestamp'=>3,'user'=>$person]);
        return $recognize($sources);
    });
    expect(str_contains($sent['text'],'Читаю список'));
    $db=new PDO('sqlite:'.$dir.'/state.sqlite');
    foreach (['scan','session'] as $table) expect(!$db->query("SELECT COUNT(*) FROM $table")->fetchColumn());
    $bot=new Dialogue(fn($q)=>$q==='SU64596'?[['sku'=>$q,'price'=>15100]]:[],$no,$no);
    $state=[];
    $line=$bot->reply($state,"SU64596x2\nSU64596х3");
    expect(str_contains($line['text'],'75 500'));
    $state=[];
    $model=new Dialogue(fn($q)=>[['sku'=>'1F-2771','title'=>'Подшипник','price'=>null]],$no,$no);
    $pic=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9l37YAAAAASUVORK5CYII=');
    $vision=new Recognition(fn()=>$pic,fn()=>'',fn()=>[],$catalog,fn()=>'подшипник');
    $reply=$model->preview($state,$vision->run([['url'=>'example','ext'=>'']]));
    expect(str_contains($reply['text'],'подшипник')&&$state['choices'][0]['sku']==='1F-2771'&&!isset($state['items']));
    $bot=$make();$state=[];
    $bot->reply($state,"2 шт;Масло;SU64596\nR130753;шт;2");
    expect($state['mode']==='offer');
    $bot->preview($state,['rows'=>array_fill(0,55,[['sku'=>'SU64596','price'=>15100],2]),'warnings'=>[]]);
    $next=$bot->reply($state,'',array_search('next',$state['actions']));
    expect(str_contains($next['text'],'11. SU64596'));
    $bot->reply($state,'',array_search('accept',$state['actions']));
    expect(count($state['items'])===50&&count($state['scan']['rows'])===5);
    echo "PASS: private media, Excel sheets, consent, stop, retry, provenance, lookup, review, correction, pagination\n";
} finally {
    unset($hook,$press,$upload,$db);
    foreach (glob($dir.'/*') as $f) unlink($f);
    rmdir($dir);
}
