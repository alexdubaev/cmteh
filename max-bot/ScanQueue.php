<?php
declare(strict_types=1);

namespace Cmteh\MaxBot;

use PDO;

trait ScanQueue
{
    private function queue(array $state,string $user,int $uid): void
    {
        $this->sql('DELETE FROM scan WHERE user=?',[$user]);
        if (isset($state['job'])) {
            $this->sql('INSERT INTO scan VALUES(?,?,?,?,?)',[$user,$uid,$state['job'],time()+1800,'']);
        }
    }

    private function wake(): void
    {
        if (PHP_SAPI==='cli'||!function_exists('exec')) return;
        exec('/usr/bin/php '.escapeshellarg(__DIR__.'/worker.php').' </dev/null >/dev/null 2>&1 &');
    }

    public function drain(\Closure $recognize): void
    {
        $worker=fopen($this->dir.'/worker.lock','c');
        if (!$worker||!flock($worker,LOCK_EX|LOCK_NB)) return;
        try {
            $jobs=$this->sql('SELECT user,uid,id FROM scan WHERE expires>? ORDER BY rowid',[time()])->fetchAll(PDO::FETCH_ASSOC);
            foreach ($jobs as $job) {
                try { $this->finish($job,$recognize); }
                catch (\Throwable $e) { error_log('CMTEH MAX: worker '.basename($e->getFile()).':'.$e->getLine()); }
            }
        } finally { fclose($worker); }
    }

    private function finish(array $job,\Closure $recognize): void
    {
        ['user'=>$user,'uid'=>$uid,'id'=>$id]=$job;
        if (!hash_equals($user,hash_hmac('sha256',(string)$uid,$this->secret))) return;
        $fetch=fn()=>$this->sql('SELECT s.data,q.reply FROM scan q JOIN session s ON s.user=q.user
            WHERE q.user=? AND q.id=? AND q.expires>? AND s.expires>?',[$user,$id,time(),time()])->fetch(PDO::FETCH_ASSOC);
        $current=$fetch();
        if (!$current) return;
        $state=json_decode($current['data'],true,32,JSON_THROW_ON_ERROR);
        $pending=$current['reply'];
        if ($pending==='') {
            if (($state['job']??null)!==$id) return;
            $stillActive=fn()=>!!$fetch();
            $budget=fn()=>$stillActive()&&$this->allowed('ai',86400,100);
            $result=$recognize($state['sources'],$budget,$stillActive);
            $bot=($this->handler)(fn()=>false);
            $pending=json_encode($bot->preview($state,$result),JSON_THROW_ON_ERROR);
        }
        // During OCR the customer may have cleared the chat, cancelled or replaced the list.
        $lock=fopen($this->dir.'/lock-'.$user[0],'c');
        if (!$lock||!flock($lock,LOCK_EX)) throw new \RuntimeException('busy');
        try {
            if (!$fetch()) return;
            $this->db->beginTransaction();
            try {
                $this->sql('UPDATE session SET data=?,expires=? WHERE user=?',[json_encode($state,JSON_THROW_ON_ERROR),time()+1800,$user]);
                $this->sql('UPDATE scan SET reply=? WHERE user=?',[$pending,$user]);
                $this->sql("UPDATE event SET reply='' WHERE user=? AND reply<>''",[$user]);
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
            ($this->send)('/messages?user_id='.$uid,json_decode($pending,true,32,JSON_THROW_ON_ERROR));
            $this->sql('DELETE FROM scan WHERE user=? AND id=?',[$user,$id]);
        } finally { fclose($lock); }
    }
}
