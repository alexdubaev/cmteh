<?php
declare(strict_types=1);

namespace Cmteh\MaxBot;

use PDO;

final class ManagerRelay
{
    private string $route;
    private bool $group;

    public function __construct(private PDO $db,private \Closure $send,private array $config)
    {
        $this->group=isset($config['chat_id']);
        $this->route=$this->group?'chat_id='.$config['chat_id']:'user_id='.$config['user_id'];
    }

    // A pairing message only records a candidate. It never gives anyone access to conversations.
    public static function observeRoom(string $dir,array $msg): void
    {
        $path=$dir.'/manager-probe.json';
        $chat=$msg['recipient']['chat_id']??null;
        $uid=$msg['sender']['user_id']??null;
        if (!is_int($chat)||!$chat||($msg['recipient']['chat_type']??null)!=='chat'||
            !is_int($uid)||$uid<1||($msg['sender']['is_bot']??true)||!is_file($path)||
            is_link($path)||(fileperms($path)&0077)!==0) return;
        $probe=json_decode(file_get_contents($path),true);
        if (!is_int($probe['until']??null)||$probe['until']<time()||$probe['until']>time()+900||
            !preg_match('~^[0-9a-f]{24}$~D',$probe['nonce']??'')||
            ($msg['body']['text']??null)!=='/cmteh_'.$probe['nonce']) return;
        $fingerprint=hash('sha256',$probe['nonce']);
        $fp=@fopen($dir.'/manager-candidate-'.$fingerprint,'x');
        if (!$fp) return;
        fwrite($fp,json_encode(['chat'=>$chat,'uid'=>$uid,'at'=>time()],JSON_THROW_ON_ERROR));
        fclose($fp);
    }

    public static function open(string $dir,PDO $db,\Closure $send): ?self
    {
        $path=$dir.'/manager.json';
        if (!is_file($path)||is_link($path)||(fileperms($path)&0077)!==0) return null;
        $cfg=json_decode(file_get_contents($path),true);
        if (!is_array($cfg)||!is_int($cfg['bot']??null)||$cfg['bot']<=0) return null;
        $isGroup=isset($cfg['chat_id']);
        if ($isGroup===isset($cfg['user_id'])) return null;
        $id=$isGroup?$cfg['chat_id']:$cfg['user_id'];
        if (!is_int($id)||$id===0||(!$isGroup&&$id<0)) return null;
        if ($isGroup&&(!is_array($cfg['managers']??null)||!$cfg['managers'])) return null;
        if (!is_array($cfg['pilot']??null)) return null;
        if (($cfg['enabled']??false)!==true&&!$cfg['pilot']) return null;
        return new self($db,$send,$cfg);
    }

    public static function media(array $attachments): ?array
    {
        $result=[];
        foreach ($attachments as $a) {
            $type=$a['type']??'';
            $token=$a['payload']['token']??null;
            if (!in_array($type,['image','file'],true)||!is_string($token)||$token==='') return null;
            // Do not store signed URLs, contact cards, original filenames or quoted messages.
            $result[]=['type'=>$type,'payload'=>['token'=>$token]];
        }
        return $result;
    }

    private function sql(string $query,array $params=[]): \PDOStatement
    {
        $s=$this->db->prepare($query);
        $s->execute($params);
        return $s;
    }

    public function available(int $uid): bool
    {
        return ($this->config['enabled']??false)===true||in_array($uid,$this->config['pilot'],true);
    }

    private function lookup(string $mid,string $side): ?array
    {
        return $this->sql('SELECT * FROM desk_message WHERE mid=? AND route=? AND side=? AND expires>?',
            [hash('sha256',$mid),$this->route,$side,time()])->fetch(PDO::FETCH_ASSOC)?:null;
    }

    private function origin(array $msg): ?string
    {
        $link=$msg['link']??[];
        if (($link['type']??'')!=='reply'||($link['sender']['user_id']??null)!==$this->config['bot']) return null;
        $mid=$link['message']['mid']??null;
        return is_string($mid)&&$mid!==''?$mid:null;
    }

    public function conversation(array $msg,int $uid): ?string
    {
        $original=$this->origin($msg);
        if (!$original) return null;
        $row=$this->lookup($original,'customer');
        return $row&&(int)$row['uid']===$uid?$row['ticket']:null;
    }

    private function safeRoom(): bool
    {
        if (!$this->group) return true;
        try {
            $id=$this->config['chat_id'];
            $chat=($this->send)('/chats/'.$id,null);
            if (($chat['chat_id']??null)!==$id||($chat['type']??'')!=='chat'||
                ($chat['status']??'')!=='active'||($chat['is_public']??null)!==false) return false;
            $allowed=[$this->config['bot'],...$this->config['managers']];
            $found=[]; $marker=null;
            do {
                $page=($this->send)('/chats/'.$id.'/members'.($marker===null?'':'?marker='.rawurlencode((string)$marker)),null);
                $previous=count($found);
                foreach ($page['members']??[] as $member) {
                    $uid=$member['user_id']??null;
                    if (!is_int($uid)||!in_array($uid,$allowed,true)) return false;
                    $found[$uid]=true;
                }
                if (count($found)===$previous) return false;
                $marker=$page['marker']??null;
            } while ($marker!==null);
            return count($found)===($chat['participants_count']??null)&&isset($found[$this->config['bot']])&&count($found)>1;
        } catch (\Throwable) {
            return false;
        }
    }

    // Incoming receipts are authoritative only when MAX returns the new message ID.
    private function post(string $side,int $uid,string $owner,string $ticket,array $body,string $key): bool
    {
        $operation=hash('sha256',$this->route.':'.$side.':'.$uid.':'.$key);
        $prior=$this->sql('SELECT mid FROM desk_message WHERE operation=?',[$operation])->fetchColumn();
        if ($prior!==false) return true;
        if ($side==='staff'&&!$this->safeRoom()) return false;
        $target=$side==='staff'?$this->route:'user_id='.$uid;
        // A timeout may happen after MAX accepts a message. Replaying the same event must not resend it.
        $claim=$this->sql('INSERT OR IGNORE INTO desk_attempt VALUES(?,?,?)',[$operation,$owner,time()+86400]);
        if (!$claim->rowCount()) return false;
        try {
            $answer=($this->send)('/messages?'.$target.'&disable_link_preview=true',$body);
            $mid=$answer['message']['body']['mid']??null;
            if (!is_string($mid)||$mid==='') return false;
            $this->sql('INSERT INTO desk_message VALUES(?,?,?,?,?,?,?,?)',
                [hash('sha256',$mid),$operation,$this->route,$side,$uid,$owner,$ticket,time()+30*86400]);
            return true;
        } catch (\Throwable) {
            error_log('CMTEH MAX: manager delivery unconfirmed');
            return false;
        }
    }

    private static function packets(string $label,array $message): array
    {
        $chunks=mb_str_split($message['text'],3500);
        $packets=[];
        foreach ($message['media'] as $media) {
            $packets[]=['text'=>$label."\n".(array_shift($chunks)??''),'attachments'=>[$media]];
        }
        foreach ($chunks as $text) $packets[]=['text'=>$label."\n".$text];
        return $packets;
    }

    public function deliver(int $uid,string $owner,array &$draft,string $event): bool
    {
        if (!$this->available($uid)) return false;
        if (($draft['route']??null)!==$this->route) return false;
        $ticket=$draft['ticket'];
        $label="Обращение №$ticket · Ответьте на это сообщение, чтобы написать клиенту";
        $deadline=microtime(true)+9;
        while ($draft['messages']) {
            $message=$draft['messages'][0];
            foreach (self::packets($label,$message) as $index=>$body) {
                if ($index<($message['offset']??0)) continue;
                if (microtime(true)>$deadline) return false;
                if (!$this->post('staff',$uid,$owner,$ticket,$body,$message['id'].':'.$index.':'.$event)) return false;
                $draft['messages'][0]['offset']=$index+1;
            }
            array_shift($draft['messages']);
        }
        return true;
    }

    public function route(): string
    {
        return $this->route;
    }

    // Only replies to bot-generated cards in the configured room, from approved staff, can leave it.
    public function staff(array $msg,string $dir): bool
    {
        $recipient=$msg['recipient']??[];
        $sender=$msg['sender']??[];
        $from=$sender['user_id']??null;
        if (!is_int($from)||$from<=0||($sender['is_bot']??false)) return false;
        if ($this->group) {
            if (($recipient['chat_type']??'')!=='chat'||($recipient['chat_id']??null)!==$this->config['chat_id']
                ||!in_array($from,$this->config['managers'],true)) return false;
        } elseif (($recipient['chat_type']??'')!=='dialog'||$from!==$this->config['user_id']) return false;
        $original=$this->origin($msg);
        $mid=$msg['body']['mid']??'';
        if (!$original||!is_string($mid)||$mid==='') return false;
        $row=$this->lookup($original,'staff');
        if (!$row) return false;
        $uid=(int)$row['uid'];
        $lock=fopen($dir.'/lock-'.$row['owner'][0],'c');
        if (!$lock||!flock($lock,LOCK_EX)) throw new \RuntimeException('busy');
        try {
            if (!$this->available($uid)||!$this->lookup($original,'staff')||!$this->safeRoom()) return true;
            $id=hash('sha256','manager:'.$this->route.':'.$from.':'.$mid);
            $receipt=$this->sql('SELECT reply FROM event WHERE id=?',[$id])->fetchColumn();
            if ($receipt==='') return true;
            if ($receipt===false) {
                $media=self::media($msg['body']['attachments']??[]);
                $text=trim($msg['body']['text']??'');
                $ticket=$row['ticket'];
                $label="Менеджер СМ ТЕХНО · №$ticket\nЧтобы продолжить, используйте «Ответить» на этом сообщении.";
                $ok=$media!==null&&($text!==''||$media);
                if ($ok) foreach (self::packets($label,compact('text','media')) as $i=>$packet) {
                    if (!$this->post('customer',$uid,$row['owner'],$ticket,$packet,$id.':'.$i)) {
                        $ok=false;
                        break;
                    }
                }
                $receipt=$ok?"Ответ №$ticket отправлен клиенту.":"Ответ №$ticket не подтверждён. Проверьте вложения и повторите ответ на исходное обращение.";
                $this->sql('INSERT INTO event VALUES(?,?,?,?)',[$id,$row['owner'],time()+86400,$receipt]);
            }
            ($this->send)('/messages?'.$this->route,['text'=>$receipt,'notify'=>false]);
            $this->sql("UPDATE event SET reply='' WHERE id=?",[$id]);
        } finally { fclose($lock); }
        return true;
    }
}
