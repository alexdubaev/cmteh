<?php
use Cmteh\ManagerLetter;
require __DIR__.'/ManagerLetter.php';
require_once __DIR__.'/../opencart/extension/cmteh/system/QuoteAttachment.php';
require __DIR__.'/../opencart/extension/cmteh/system/SmtpMailer.php';
$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE requests(number INTEGER PRIMARY KEY AUTOINCREMENT, request_key TEXT NOT NULL UNIQUE)');
foreach (['lead/a','lead/a','quote/b','lead/c'] as $i=>$key) {
    if (ManagerLetter::number($db,$key)!==[1,1,2,3][$i]) throw new RuntimeException('number');
}
$settings = ['to'=>['receiver@example.org'],'from'=>'sender@example.org','from_name'=>'СМ ТЕХНО'];
$data = ['public_id'=>'12345678-0000-0000-0000-123456789abc','name'=>'<img src=x>', 'phone'=>'+70000000000','email'=>'client@example.org',
    'message'=>'Комплект', 'page_url'=>'hidden-value'];
$file = "Артикул;Количество\nSU64596;2";
foreach ([
    [],
    ['items'=>[['article'=>'SU64596','quantity'=>2]]],
    ['input_kind'=>'text','list_text'=>"SU64596\nTR11456"],
    ['input_kind'=>'file','attachment'=>['filename'=>'Запчасти.csv','mime'=>'text/csv','bytes'=>$file],'file_hash'=>hash('sha256',$file)]
] as $i=>$specific) {
    $msg = ManagerLetter::compose($settings,$data+$specific,$i<2?'lead':'quote',$i+1);
    echo base64_encode($msg).PHP_EOL;
}
try {
    ManagerLetter::compose($settings,$data+['input_kind'=>'file','attachment'=>['bytes'=>'bad','filename'=>'a.csv','mime'=>'text/csv'],'file_hash'=>hash('sha256',$file)],'quote',4);
    throw new LogicException('corrupt file accepted');
} catch (RuntimeException $error) { if ($error->getMessage()!=='Invalid attachment') throw $error; }
