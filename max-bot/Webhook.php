<?php
declare(strict_types=1);

namespace Cmteh\MaxBot;

use PDO;
require_once __DIR__.'/Services.php';

require_once __DIR__.'/ScanQueue.php';

final class Webhook
{
    use ScanQueue;
    private PDO $db;

    public function __construct(private string $dir,private string $secret,private \Closure $send,private \Closure $handler,private ?\Closure $startWorker=null)
    {
        $this->db=new PDO('sqlite:'.$dir.'/state.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA busy_timeout=2000; PRAGMA secure_delete=ON;
            CREATE TABLE IF NOT EXISTS session(user TEXT PRIMARY KEY, expires INTEGER, data TEXT);
            CREATE TABLE IF NOT EXISTS event(id TEXT PRIMARY KEY, user TEXT, expires INTEGER, reply TEXT);
            CREATE INDEX IF NOT EXISTS event_owner ON event(user);
            CREATE TABLE IF NOT EXISTS scan(user TEXT PRIMARY KEY, uid INTEGER, id TEXT, expires INTEGER, reply TEXT);
            CREATE TABLE IF NOT EXISTS desk_attempt(operation TEXT PRIMARY KEY, owner TEXT, expires INTEGER);
            CREATE TABLE IF NOT EXISTS desk_message(mid TEXT PRIMARY KEY, operation TEXT UNIQUE, route TEXT, side TEXT,
                uid INTEGER, owner TEXT, ticket TEXT, expires INTEGER);
            CREATE INDEX IF NOT EXISTS desk_owner ON desk_message(owner);
            CREATE TABLE IF NOT EXISTS budget(scope TEXT PRIMARY KEY, expires INTEGER, hits INTEGER);');
    }

    private function sql(string $query,array $params=[]): \PDOStatement
    {
        $stmt=$this->db->prepare($query);
        $stmt->execute($params);
        return $stmt;
    }

    private function allowed(string $scope,int $window,int $limit): bool
    {
        $end=(intdiv(time(),$window)+1)*$window;
        $update=$this->sql('INSERT INTO budget VALUES(?,?,1) ON CONFLICT(scope)
            DO UPDATE SET hits=hits+1 WHERE hits<?',[$scope.':'.$end,$end,$limit]);
        return $update->rowCount()===1;
    }

    public function quota(string $user): bool
    {
        return $this->allowed('ai:'.$user,86400,10)&&$this->allowed('ai',86400,100);
    }

    public function prune(): void
    {
        foreach (['event','session','budget','scan','desk_message','desk_attempt'] as $table) $this->sql("DELETE FROM $table WHERE expires<=?",[time()]);
    }

    public static function authorized(string $key,string $secret): bool
    {
        return strlen($secret)>=32 && hash_equals($secret,$key);
    }

    public function process(array $u): void
    {
        $type=$u['update_type']??'';
        $t=$u['timestamp']??0;
        if (!is_int($t)||$t<1) return;
        $relay=ManagerRelay::open($this->dir,$this->db,$this->send);
        if ($type==='message_created') {
            ManagerRelay::observeRoom($this->dir,$u['message']??[]);
            if ($relay&&$relay->staff($u['message']??[],$this->dir)) return;
        }
        $callback=null; $payload=''; $text=''; $file=[];
        if (in_array($type,['bot_started','bot_stopped','dialog_removed','dialog_cleared'],true)) {
            $person=$u['user']??null; $id=(string)$t; $text='/start';
        } elseif (in_array($type,['message_created','message_callback'],true)) {
            $msg=$u['message']??[];
            if (($msg['recipient']['chat_type']??null)!=='dialog') return;
            if ($type==='message_callback') {
                $c=$u['callback']??[]; $person=$c['user']??null; $callback=$id=$c['callback_id']??'';
                $payload=$c['payload']??'';
                if (!is_string($payload)||!preg_match('~^[0-9a-f]{24}$~D',$payload)) return;
            } else {
                $person=$msg['sender']??null;
                $body=$msg['body']??[]; $id=$body['mid']??''; $text=$body['text']??'';
                $file=$body['attachments']??[];
            }
        } else return;
        $uid=$person['user_id']??0;
        if (!is_int($uid)||$uid<1||($person['is_bot']??false)||!is_string($id)||$id===''||!is_string($text)) return;
        $user=hash_hmac('sha256',(string)$uid,$this->secret);
        $event=hash('sha256',$user.':'.$type.':'.$id);
        $lock=fopen($this->dir.'/lock-'.$user[0],'c');
        if (!$lock || !flock($lock,LOCK_EX)) throw new \RuntimeException('busy');
        try {
            $this->prune();
            if (in_array($type,['bot_stopped','dialog_removed','dialog_cleared'],true)) {
                $this->sql('DELETE FROM desk_attempt WHERE owner=?',[$user]);
                $this->sql('DELETE FROM desk_message WHERE owner=?',[$user]);
                $this->sql('DELETE FROM session WHERE user=?',[$user]);
                $this->sql('DELETE FROM scan WHERE user=?',[$user]);
                $this->sql("UPDATE event SET reply='' WHERE user=?",[$user]);
                return;
            }
            $pending=$this->sql('SELECT reply FROM event WHERE id=?',[$event])->fetchColumn();
            if ($pending==='') return;
            if ($pending===false && !$this->allowed('user:'.$user,60,30)) return;
            if ($callback!==null) {
                try { ($this->send)('/answers?callback_id='.rawurlencode($callback),['notification'=>'Принято']); }
                catch (\Throwable) { error_log('CMTEH MAX: callback acknowledgement unavailable'); }
            }
            if ($pending===false) {
                $raw=$this->sql('SELECT data FROM session WHERE user=?',[$user])->fetchColumn();
                $state=$raw===false?[]:json_decode($raw,true,32,JSON_THROW_ON_ERROR);
                $bot=($this->handler)(fn()=>$this->quota($user));
                $previousJob=$state['job']??null;
                $online=$relay&&$relay->available($uid);
                $bot->connectManager($online?fn(array &$draft)=>$relay->deliver($uid,$user,$draft,$event):null,$relay?->route());
                $thread=$online&&$type==='message_created'?$relay->conversation($msg,$uid):null;
                $reply=$bot->reply($state,$text,$payload,$file,$thread);
                $pending=json_encode($reply,JSON_THROW_ON_ERROR);
                $this->db->beginTransaction();
                try {
                    if ($previousJob===null||$previousJob!==($state['job']??null)) $this->queue($state,$user,$uid);
                    // New actions supersede old pending responses, including any previous contact previews.
                    $this->sql("UPDATE event SET reply='' WHERE user=? AND reply<>''",[$user]);
                    $this->sql('REPLACE INTO session VALUES(?,?,?)',[$user,time()+1800,json_encode($state,JSON_THROW_ON_ERROR)]);
                    $this->sql('INSERT INTO event VALUES(?,?,?,?)',[$event,$user,time()+1800,$pending]);
                    $this->db->commit();
                } catch (\Throwable $e) {
                    $this->db->rollBack();
                    throw $e;
                }
            }
            ($this->send)('/messages?user_id='.$uid,json_decode($pending,true,32,JSON_THROW_ON_ERROR));
            $this->sql("UPDATE event SET reply='',expires=? WHERE id=?",[time()+86400,$event]);
        } finally {
            fclose($lock);
        }
        // Never let an exec child inherit the dialog lock it must reacquire to send the result.
        if (isset($state['job'])&&$previousJob!==$state['job']) {
            if ($this->startWorker) ($this->startWorker)();
            else $this->wake();
        }
    }
}
