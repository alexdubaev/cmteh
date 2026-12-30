<?php
declare(strict_types=1);

use Cmteh\MaxBot\{Adviser,Dialogue,Transport};

if (PHP_SAPI!=='cli') exit;
umask(0077);
ini_set('display_errors','0');
require_once __DIR__.'/Webhook.php';
$dir=dirname(__DIR__);
$path=$dir.'/settings.json';
$mode=$argv[1]??'';
function stopSetup(string $msg): never
{
    fwrite(STDERR,$msg.PHP_EOL);
    exit(1);
}
if ($dir!=='/var/www/u2797422/data/.cmteh-max' || gethostname()!=='server37.hosting.reg.ru'
    || fileowner($dir)!==getmyuid() || (fileperms($dir)&0077)!==0 || is_link($path)) stopSetup('Private directory check failed');
$lock=fopen($dir.'/provision.lock','c');
if (!$lock||!flock($lock,LOCK_EX)) stopSetup('Busy');
try {
    if ($mode==='prune') {
        if (is_file($dir.'/state.sqlite')) (new Cmteh\MaxBot\Webhook($dir,'',static fn()=>null,static fn()=>null))->prune();
        exit;
    }
    if ($mode==='check') {
        if (trim(fgets(STDIN,128))!=='cmteh-max-probe') stopSetup('Input error');
        echo "Private SSH input OK. No changes.\n";
        exit;
    }
    $cfg=file_exists($path)?json_decode(file_get_contents($path),true,8,JSON_THROW_ON_ERROR):[];
    if ($mode==='token') {
        if (isset($cfg['token'])) stopSetup('Token already configured. No changes.');
        $token=trim(fgets(STDIN,1024));
        if (!preg_match('/^[!-~]{20,900}$/D',$token)) stopSetup('Invalid token format');
        $me=Transport::max($token,'/me');
        if (($me['username']??'')!==Dialogue::BOT || empty($me['is_bot'])) stopSetup('Different bot. No changes.');
        $hooks=Transport::max($token,'/subscriptions');
        if (($hooks['subscriptions']??null)!==[]) stopSetup('Webhook already registered or status unknown. No changes.');
        $cfg['token']=$token;
        $cfg['secret']=bin2hex(random_bytes(32));
    } elseif ($mode==='ai'||$mode==='deepseek') {
        if (isset($cfg['ai'])) stopSetup('AI already configured. No changes.');
        if ($mode==='ai') {
            $folder=trim(fgets(STDIN,100));
            if (!preg_match('/^[a-z0-9-]{8,64}$/D',$folder)) stopSetup('Invalid folder');
        }
        $key=trim(fgets(STDIN,1024));
        if (!preg_match('/^[!-~]{20,900}$/D',$key)) stopSetup('Invalid key');
        if ($mode==='deepseek'&&!preg_match('/^sk-[a-zA-Z0-9_-]+$/D',$key)) stopSetup('Expected a DeepSeek API key');
        $ai=$mode==='deepseek'?['provider'=>'deepseek','key'=>$key]:compact('folder','key');
        $test=new Adviser($ai,fn()=>true,Transport::request(...));
        if ($test->infer('Можно забрать самому?')!=='pickup') stopSetup('AI test failed. No changes.');
        $cfg['ai']=$ai;
    } elseif ($mode==='status') {
        printf("Token %s, AI %s, endpoint %s\n",isset($cfg['token'])?'ready':'missing',isset($cfg['ai'])?'ready':'missing',file_exists($dir.'/enabled')?'enabled':'disabled');
        exit;
    } else stopSetup('Unknown command');
    $tmp=tempnam($dir,'private-');
    try {
        $raw=json_encode($cfg,JSON_THROW_ON_ERROR);
        if (dirname($tmp)!==$dir||file_put_contents($tmp,$raw)!==strlen($raw)||!rename($tmp,$path)) throw new RuntimeException();
    } finally { if (is_file($tmp)) unlink($tmp); }
    echo "Verified. Saved privately. Subscription unchanged.\n";
} catch (Throwable $e) {
    stopSetup('Configuration failed. Check access and availability. No messages sent.');
}
