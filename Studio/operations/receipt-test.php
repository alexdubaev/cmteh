<?php
declare(strict_types=1);
use Cmteh\ClientReceipt;
require_once __DIR__.'/ClientReceipt.php';
require_once __DIR__.'/../opencart/extension/cmteh/system/SmtpMailer.php';

$settings=['from'=>'manager@example.org','from_name'=>'СМ ТЕХНО','to'=>['manager@example.org']];
$data=['email'=>'buyer@example.org','public_id'=>'12345678-0000-0000-0000-123456789abc','phone'=>'private-phone'];
function upload(string $name,string $bytes):array {
    return ['input_kind'=>'file','attachment'=>['filename'=>$name,'bytes'=>$bytes],'file_hash'=>hash('sha256',$bytes)];
}
$file=tempnam(sys_get_temp_dir(),'receipt');
register_shutdown_function(static fn()=>unlink($file));
$z=new ZipArchive();
$z->open($file,ZipArchive::CREATE|ZipArchive::OVERWRITE);
$z->addFromString('xl/sharedStrings.xml','<sst><si><t>Артикул</t></si><si><t>SU64596</t></si></sst>');
$z->addFromString('xl/worksheets/sheet1.xml','<worksheet><sheetData>
<row><c r="B1" t="s"><v>0</v></c><c r="C1" t="inlineStr"><is><t>Количество</t></is></c></row>
<row><c r="A2" t="inlineStr"><is><t>secret</t></is></c><c r="B2" t="s"><v>1</v></c><c r="C2"><v>2</v></c></row>
</sheetData></worksheet>');
$z->close();
$cases=[
    ['message'=>'secret'],
    ['message'=>"Артикул: SU64596\n\nsecret"],
    ['items'=>[['article'=>'SU64596','quantity'=>2,'product_title'=>'<img>']]],
    ['input_kind'=>'text','list_text'=>"Артикул;Количество;Деталь\nSU64596;2;secret\nTR11456;3;secret"],
    upload('part.csv',"Артикул;Количество\nSU64596;2"),
    upload('part.xlsx',file_get_contents($file)),
    upload('part.txt',"SU64596 2"),
    upload('part.pdf','secret'),
    ['input_kind'=>'text','list_text'=>implode("\n",array_map(fn($n)=>"JD$n;2",range(1,100)))],
];
foreach ($cases as $i=>$case) {
    [$to,$mime]=ClientReceipt::compose($settings,$data+$case,$i<3?'lead':'quote',42);
    if ($to!==['buyer@example.org']) throw new RuntimeException('Wrong recipient');
    echo base64_encode($mime).PHP_EOL;
}
