<?php
declare(strict_types=1);

use Cmteh\MaxBot\{Dialogue,Webhook};

if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/Webhook.php';

function verifyDesk(bool $ok): void
{
    if (!$ok) throw new RuntimeException('check failed at '.debug_backtrace()[0]['line']);
}

$dir=sys_get_temp_dir().'/cm-max-desk-'.bin2hex(random_bytes(6));
mkdir($dir,0700);
try {
    $secret=bin2hex(random_bytes(32));
    $config=['bot'=>700,'chat_id'=>-123,'managers'=>[98,99],'pilot'=>[1,2]];
    $write=function(array $cfg)use($dir) {
        file_put_contents($dir.'/manager.json',json_encode($cfg));
        chmod($dir.'/manager.json',0600);
        clearstatcache();
    };
    $write($config);
    $history=[]; $seq=0; $deny=false; $members=[700,98,99];
    $send=function($path,$body=null)use(&$history,&$seq,&$deny,&$members) {
        if (str_starts_with($path,'/answers?')) return [];
        if (str_starts_with($path,'/chats/-123/members')) return ['members'=>array_map(fn($id)=>['user_id'=>$id],$members)];
        if ($path==='/chats/-123') return ['chat_id'=>-123,'type'=>'chat','is_public'=>false,'status'=>'active','participants_count'=>count($members)];
        parse_str(parse_url($path,PHP_URL_QUERY),$query);
        $target=$query['user_id']??$query['chat_id'];
        if ($deny===$target) throw new RuntimeException('synthetic offline');
        $mid='mid.'.(++$seq);
        $history[$target][]=compact('body','mid');
        return ['message'=>['body'=>['mid'=>$mid]]];
    };
    $never=fn()=>throw new LogicException('No lead or AI or search during support');
    $hook=new Webhook($dir,$secret,$send,fn()=>new Dialogue($never,$never,$never));
    $latest=function($id)use(&$history){return end($history[$id]);};
    $text=fn($id)=>$latest($id)['body']['text'];
    $say=function(int $uid,string $text='',array $attachments=[],?string $reply=null,?int $chat=null)use($hook) {
        $message=['recipient'=>$chat===null?['chat_type'=>'dialog']:['chat_type'=>'chat','chat_id'=>$chat],
            'sender'=>['user_id'=>$uid,'is_bot'=>false],
            'body'=>['mid'=>uniqid('msg',true),'text'=>$text,'attachments'=>$attachments]];
        if ($reply!==null) $message['link']=['type'=>'reply','sender'=>['user_id'=>700,'is_bot'=>true],'message'=>['mid'=>$reply]];
        $u=['update_type'=>'message_created','timestamp'=>1,'message'=>$message];
        $hook->process($u);
        return $u;
    };
    $press=function(int $uid,string $label)use($hook,$latest) {
        foreach ($latest($uid)['body']['attachments'][0]['payload']['buttons'] as $row) foreach ($row as $b) {
            if ($b['text']!==$label) continue;
            $u=['update_type'=>'message_callback','timestamp'=>1,'message'=>['recipient'=>['chat_type'=>'dialog']],
                'callback'=>['user'=>['user_id'=>$uid],'payload'=>$b['payload'],'callback_id'=>uniqid('cb',true)]];
            $hook->process($u);
            return $u;
        }
        throw new LogicException('missing '.$label);
    };
    $nonce=bin2hex(random_bytes(12));
    file_put_contents($dir.'/manager-probe.json',json_encode(['nonce'=>$nonce,'until'=>time()+600]));
    chmod($dir.'/manager-probe.json',0600);
    $candidate=$dir.'/manager-candidate-'.hash('sha256',$nonce);
    $say(99,'/cmteh_'.bin2hex(random_bytes(12)),[],null,-123);
    verifyDesk(!file_exists($candidate));
    $say(99,'/cmteh_'.$nonce,[],null,-123);
    $say(28,'/cmteh_'.$nonce,[],null,-666);
    verifyDesk(json_decode(file_get_contents($candidate),true)['chat']===-123&&$seq===0);
    $file=['type'=>'file','filename'=>'local.xlsx','payload'=>['token'=>'example-file','url'=>'https://example.invalid/signed']];
    $photo=['type'=>'image','payload'=>['token'=>'example-img']];
    foreach ([1,2] as $uid) {
        $say($uid,'/start');$press($uid,'Связь с менеджером');
        verifyDesk(str_contains($text($uid),'черновик'));
    }
    $say(1,'Есть ли в наличии SU64596 и R130753?',[$photo]);
    $say(1,'',[$file]);$say(2,'Другая деталь');
    verifyDesk(!isset($history[-123])&&str_contains($text(1),'Файлов — 1')&&!str_contains($text(1),'example'));
    $members[] = 12345;
    $press(1,'Отправить менеджеру');
    verifyDesk(!isset($history[-123])&&str_contains($text(1),'не подтверждена'));
    array_pop($members);
    $callback=$press(1,'Отправить менеджеру');$hook->process($callback);
    verifyDesk(count($history[-123])===2&&str_contains($text(1),'отправлено менеджеру'));
    [$first,$second]=$history[-123];
    verifyDesk(str_contains($first['body']['text'],'SU64596')&&$first['body']['attachments'][0]['type']==='image');
    verifyDesk($second['body']['attachments'][0]['payload']===['token'=>'example-file']);
    $press(2,'Отправить менеджеру');$other=$latest(-123);
    $before=$seq;
    $say(99,'Внутреннее обсуждение',[],null,-123);
    $say(55,'Не менеджер',[],$first['mid'],-123);
    $say(99,'Другой чат',[],$first['mid'],-789);
    $say(99,'Другое сообщение',[],'mid.unknown',-123);
    verifyDesk($seq===$before);
    $u=$say(99,'Для второго',[],$other['mid'],-123);
    $hook->process($u);
    verifyDesk($seq===$before+2&&str_contains($text(2),'Для второго')&&!str_contains($text(1),'Для второго'));
    $say(98,'Для первого',[$file],$second['mid'],-123);
    verifyDesk(str_contains($text(1),'Для первого')&&$latest(1)['body']['attachments'][0]['type']==='file');
    $say(1,'А срок?',[],$latest(1)['mid']);
    verifyDesk(str_contains($text(1),'А срок?'));
    $press(1,'Отправить менеджеру');
    verifyDesk(str_contains($text(-123),'А срок?')&&substr($text(-123),0,30)===substr($first['body']['text'],0,30));
    $press(1,'Дополнить обращение');$say(1,'Не отправлять');$press(1,'Отменить');
    verifyDesk(!str_contains($text(-123),'Не отправлять'));
    $hook->process(['update_type'=>'bot_stopped','timestamp'=>1,'user'=>['user_id'=>1]]);
    $before=$seq;
    $say(99,'Старое обращение',[],$first['mid'],-123);
    verifyDesk($seq===$before);
    $write(['bot'=>700,'user_id'=>90,'pilot'=>[1]]);
    $say(1,'/start');$press(1,'Связь с менеджером');$say(1,'В личку');
    $deny='90';$press(1,'Отправить менеджеру');
    verifyDesk(str_contains($text(1),'не подтверждена')&&!isset($history[90]));
    $deny=false;$press(1,'Отправить менеджеру');
    $card=$latest(90);
    verifyDesk(str_contains($text(90),'В личку'));
    $say(90,'Ответ в MAX',[],$card['mid']);
    verifyDesk(str_contains($text(1),'Ответ в MAX'));
    $db=new PDO('sqlite:'.$dir.'/state.sqlite');
    $db->exec('UPDATE desk_message SET expires=0');$hook->prune();
    verifyDesk((int)$db->query('SELECT COUNT(*) FROM desk_message')->fetchColumn()===0);
    echo "PASS: consent, private/group replies, two customers, attachments, retries, role and chat isolation, stop, expiry\n";
} finally {
    unset($hook,$say,$press,$db);
    foreach (glob($dir.'/*') as $f) unlink($f);
    rmdir($dir);
}
