<?php
declare(strict_types=1);

use Cmteh\MaxBot\{Dialogue,Documents,Reader,Recognition,Shop,Transport,Webhook};

if (PHP_SAPI!=='cli') exit;
ini_set('display_errors','0');
umask(0077);
$dir=dirname(__DIR__);
if (!is_file($dir.'/enabled')||realpath($dir.'/current')!==__DIR__) exit;
require_once __DIR__.'/Webhook.php';
require_once __DIR__.'/Recognition.php';
$cfg=json_decode(file_get_contents($dir.'/settings.json'),true,8,JSON_THROW_ON_ERROR);
(new Reader($cfg['ai']['key'],fn()=>false,$dir))->retryCleanup();
$shop=new Shop(dirname($dir).'/www/cmteh.ru');
$send=fn($path,$body)=>Transport::max($cfg['token'],$path,$body);
$bot=fn()=>new Dialogue($shop->search(...),static fn()=>null,static fn()=>null);
$hook=new Webhook($dir,$cfg['secret'],$send,$bot);
$hook->drain(static function(array $sources,Closure $budget,Closure $active) use ($cfg,$shop,$dir): array {
    $reader=new Reader($cfg['ai']['key'],$budget,$dir);
    $download=static function(string $url) use ($active): string {
        if (!$active()) throw new RuntimeException('cancelled');
        return Documents::download($url);
    };
    return (new Recognition($download,$reader->extract(...),$reader->parse(...),$shop->batch(...),$reader->identify(...)))->run($sources);
});
