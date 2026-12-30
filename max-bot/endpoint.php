<?php
declare(strict_types=1);

use Cmteh\MaxBot\{Adviser,Dialogue,Shop,Transport,Webhook};

// Install this file alone as /max-shop.php on the configured virtual host.
ini_set('display_errors','0');
umask(0077);
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD']??'')!=='POST') { http_response_code(405); exit; }
$dir=dirname(__DIR__,2).'/.cmteh-max';
try {
    if (!is_file($dir.'/enabled') || !is_file($dir.'/settings.json')) { http_response_code(404); exit; }
    $cfg=json_decode(file_get_contents($dir.'/settings.json'),true,8,JSON_THROW_ON_ERROR);
    require_once $dir.'/current/Webhook.php';
    if (!Webhook::authorized($_SERVER['HTTP_X_MAX_BOT_API_SECRET']??'',$cfg['secret'])) { http_response_code(403); exit; }
    $raw=file_get_contents('php://input',false,null,0,524289);
    if (strlen($raw)>524288) { http_response_code(413); exit; }
    $update=json_decode($raw,true,48);
    if (!is_array($update)) { http_response_code(400); exit; }
    $send=fn($path,$body)=>Transport::max($cfg['token'],$path,$body);
    $make=static function(Closure $quota) use ($cfg): Dialogue {
        $shop=new Shop(__DIR__);
        $ai=new Adviser($cfg['ai']??[],$quota,Transport::request(...));
        return new Dialogue($shop->search(...),$shop->submit(...),$ai->infer(...));
    };
    (new Webhook($dir,$cfg['secret'],$send,$make))->process($update);
    http_response_code(200);
    echo 'ok';
} catch (Throwable $e) {
    error_log('CMTEH MAX: '.get_class($e).' at '.basename($e->getFile()).':'.$e->getLine());
    http_response_code(503);
}
