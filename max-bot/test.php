<?php
declare(strict_types=1);

use Cmteh\MaxBot\{Adviser,Dialogue,Webhook};
use Cmteh\LeadInput;

if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/Webhook.php';
require_once __DIR__.'/../Studio/opencart/extension/cmteh/system/LeadInput.php';

function check(bool $ok): void {
    if (!$ok) throw new RuntimeException('check failed at '.debug_backtrace()[0]['line']);
}
$dir=sys_get_temp_dir().'/cm-max-'.bin2hex(random_bytes(6));
mkdir($dir,0700);
try {
    $rows=[];
    foreach ([['SU64596',15100],['R130753',52000],['1F-2771',null]] as [$sku,$price]) {
        $rows[str_replace('-','',$sku)]=compact('sku','price')+['brand'=>'brand','slug'=>'p','title'=>'Деталь '.$sku,'availability_status'=>'on_request'];
    }
    $search=fn($q)=>$q==='фильтр'?array_values($rows):array_values(array_filter([$rows[str_replace('-','',strtoupper($q))]??null]));
    $sent=[]; $leads=[]; $failure=false;
    $submit=function($lead) use (&$leads) {
        [$key,$data]=LeadInput::parse(json_encode($lead,JSON_THROW_ON_ERROR));
        $leads[]=$data;
        return ['status'=>200,'body'=>['id'=>$key]];
    };
    $send=function($path,$body)use(&$sent,&$failure) {
        if (str_starts_with($path,'/messages')) {
            if ($failure) throw new RuntimeException('offline');
            $sent[]=$body;
        }
    };
    $bot=new Dialogue($search,$submit,fn()=>null);
    $secret=bin2hex(random_bytes(24));
    check(!Webhook::authorized('','')&&!Webhook::authorized('xyz',$secret)&&Webhook::authorized($secret,$secret));
    $hook=new Webhook($dir,$secret,$send,fn()=>$bot);
    $person=['user_id'=>123,'is_bot'=>false];
    $start=['update_type'=>'bot_started','timestamp'=>100,'user'=>$person];
    $hook->process($start); $hook->process($start);
    check(count($sent)===1&&$sent[0]['attachments'][0]['payload']['buttons'][0][0]['type']==='open_app');
    $msg=['recipient'=>['chat_type'=>'dialog'],'sender'=>$person];
    $say=function($text)use($msg,$hook) {
        $hook->process(['update_type'=>'message_created','timestamp'=>101,'message'=>$msg+['body'=>['mid'=>uniqid(),'text'=>$text]]]);
    };
    $last=function()use(&$sent){return end($sent)['text'];};
    $press=function($label)use(&$sent,$person,$msg,$hook) {
        foreach (end($sent)['attachments'][0]['payload']['buttons'] as $row) foreach ($row as $b) if ($b['text']===$label) {
            $u=['update_type'=>'message_callback','timestamp'=>102,'message'=>$msg,
                'callback'=>['user'=>$person,'callback_id'=>uniqid(),'payload'=>$b['payload']]];
            $hook->process($u);return $u;
        }
        throw new RuntimeException('missing '.$label);
    };
    $say('su64596');check(str_contains($last(),'15 100'));
    $press('2 шт.');$press('Уточнить срок и цену');
    check(count(end($sent)['attachments'][0]['payload']['buttons'])===3);
    $press('Доставка по России');$say('Казань');$press('По email');$say('bad');check(str_contains($last(),'Проверьте'));
    $say('test@example.invalid');check(!$leads&&str_contains($last(),'Казань'));
    $press('Изменить данные');$press('Самовывоз со склада в Санкт-Петербурге');$press('По телефону');$say('+70000000000');
    check(!$leads&&!str_contains($last(),'Казань'));
    $confirm=$press('Согласен, отправить');$hook->process($confirm);
    $confirm['callback']['callback_id']='another';$hook->process($confirm);
    check(count($leads)===1&&$leads[0]['items'][0]['quantity']===2&&str_contains($leads[0]['delivery_city'],'Самовывоз'));
    $say('/start');$press('Оценить список');$say("SU64596\t2\nR130753 × 1\n1F2771 x3\nJD000XYZ");
    check(str_contains($last(),'82 200')&&str_contains($last(),'проверить номер')&&str_contains($last(),'цена по запросу'));
    $press('Начать заново');$say('Подойдёт ли SU64596 на 8430?');check(str_contains($last(),'специалист'));
    $say('Где склад?');check(str_contains($last(),'Кондратьевский'));
    $say('Как оплатить?');check(str_contains($last(),'22%'));
    $say('/start');$say('фильтр');$press('3. 1F-2771');check(str_contains($last(),'цена по запросу'));
    $count=count($sent);
    $hook->process(['update_type'=>'message_created','timestamp'=>104,'message'=>['recipient'=>['chat_type'=>'chat'],'sender'=>$person,'body'=>['text'=>'test','mid'=>'mid']]]);
    check(count($sent)===$count);
    $retry=['update_type'=>'bot_started','timestamp'=>124,'user'=>['user_id'=>567]];
    $failure=true;
    try {$hook->process($retry);check(false);}catch(RuntimeException $e){check($e->getMessage()==='offline');}
    $failure=false;$hook->process($retry);$hook->process($retry);check(count($sent)===$count+1);
    $hook->process(['update_type'=>'bot_stopped','timestamp'=>125,'user'=>$person]);
    $db=new PDO('sqlite:'.$dir.'/state.sqlite');
    check($db->query('SELECT COUNT(*) FROM session')->fetchColumn()===1);
    $db->exec('UPDATE session SET expires=0');$hook->prune();
    check($db->query('SELECT COUNT(*) FROM session')->fetchColumn()===0);
    $called=0;
    $adviser=new Adviser(['folder'=>'fixture','key'=>'fixture'],fn()=>$hook->quota('test'),function($url,$key,$body)use(&$called){
        $called++;
        check(!str_contains(json_encode($body,JSON_UNESCAPED_UNICODE),'александр'));
        return ['result'=>['alternatives'=>[['message'=>['text'=>$called===1?'pickup':'free shipping']]]]];
    });
    check($adviser->infer('Как приехать Александр?')==='pickup');
    check($adviser->infer('Как приехать test@example.com?')===null&&$called===1);
    check($adviser->infer('Как приехать?')===null);
    for ($i=0;$i<8;$i++) check($hook->quota('test'));
    check(!$hook->quota('test'));
    for ($i=0;$i<90;$i++) check($hook->quota('other'.$i));
    check(!$hook->quota('final'));
    $dsCalls=0;
    $ds=new Adviser(['provider'=>'deepseek','key'=>'test-only'],fn()=>true,
        function($url,$auth,$body)use(&$dsCalls) {
            $dsCalls++;
            check($url==='https://api.deepseek.com/chat/completions'&&$auth==='Bearer test-only');
            check($body['model']==='deepseek-flash'&&$body['thinking']['type']==='disabled'&&$body['max_tokens']===24);
            check($body['messages'][1]['content']==='можно забрать самому');
            return ['choices'=>[['finish_reason'=>$dsCalls===2?'length':'stop',
                'message'=>['content'=>$dsCalls===3?'Цена 1 ₽':'pickup']]]];
        });
    $question='Александр, можно забрать самому?';
    check($ds->infer('Можно забрать самому +79110000000?')===null&&$dsCalls===0);
    check($ds->infer($question)==='pickup');
    check($ds->infer($question)===null&&$ds->infer($question)===null&&$dsCalls===3);
    $blocked=new Adviser(['provider'=>'deepseek','key'=>'fixture'],fn()=>false,fn()=>throw new RuntimeException());
    check($blocked->infer($question)===null);
    echo "PASS: DeepSeek request, filtered words, output allowlist, truncation and quota\n";
    echo "PASS: MAX events, consent and LeadInput, search, list, delivery/pickup, retries, expiry, AI boundaries\n";
} finally {
    unset($hook,$db,$adviser,$press,$say);
    foreach (glob($dir.'/*') as $f) unlink($f);
    rmdir($dir);
}
