<?php
declare(strict_types=1);

use Cmteh\{ClientReceipt,Database,Lead,LeadInput,LeadOutbox,MailMonitor,MailReview,ManagerLetter,Quote,QuoteAttachment,QuoteOutbox,SmtpUnconfirmed};

if (PHP_SAPI !== 'cli' || getenv('CMTEH_LOCAL_SMOKE') !== '1') exit(2);
require '/var/www/html/config.php';
if (DB_DATABASE !== 'cmteh_dev' || DB_HOSTNAME !== 'db' || DB_PREFIX !== 'oc_') exit(2);
foreach (['LeadOutbox','QuoteOutbox','QuoteAttachment'] as $class) require_once __DIR__."/../opencart/extension/cmteh/system/$class.php";
foreach (['MailMonitor','MailReview','ManagerLetter','ClientReceipt'] as $class) require_once __DIR__."/$class.php";

function ok(bool $pass, string $test): void
{
    if (!$pass) throw new RuntimeException($test);
    echo "PASS: $test\n";
}

// Temporary copies are connection-local. Do not write to the installed queues or SMTP.
$db = Database::connectFromOpenCart();
foreach (['lead','lead_rate','lead_item','lead_ack','lead_outbox','quote','quote_rate','quote_ack','quote_attachment','quote_outbox','quote_quota'] as $suffix) {
    $db->exec("CREATE TEMPORARY TABLE mail_template_$suffix LIKE oc_cmteh_$suffix");
    $db->exec("CREATE TEMPORARY TABLE oc_cmteh_$suffix LIKE mail_template_$suffix");
}
$db->exec('INSERT INTO oc_cmteh_quote_quota VALUES (1,0)');
$numbers = new PDO('sqlite::memory:');
$numbers->exec('CREATE TABLE requests(number INTEGER PRIMARY KEY AUTOINCREMENT, request_key TEXT NOT NULL UNIQUE)');
$dir = sys_get_temp_dir().'/mail-'.bin2hex(random_bytes(12));
if (!mkdir($dir, 0700)) throw new RuntimeException();
try {
    $common = ['consent'=>true,'name'=>'Test','email'=>'client@example.test','request_key'=>LeadInput::uuid()];
    $q = new Quote($db,DB_PREFIX);
    $submit = static fn($service, $fields) => $service->submit(json_encode($fields, JSON_THROW_ON_ERROR),'192.0.2.1',['content-type'=>'application/json'])['body']['id'];
    $qid = $submit($q,$common+['input_kind'=>'text','list_text'=>'DZ123;2']);
    $quote = new QuoteOutbox($db,DB_PREFIX);
    $lead = new LeadOutbox($db,DB_PREFIX);
    $db->exec("UPDATE oc_cmteh_quote_outbox SET status='sending',attempts=3,available_at=UTC_TIMESTAMP()");
    $db->exec("UPDATE oc_cmteh_quote_ack SET available_at=UTC_TIMESTAMP()+INTERVAL 1 DAY");
    $report = MailMonitor::inspect($db,DB_PREFIX,$dir);
    ok($report['expired']===1 && in_array('worker_missing',$report['alerts'],true), 'Missing heartbeat and expired last attempt are visible');
    ok($quote->recover()['failed']===1 && $lead->failedCount()===1 && $q->retry($qid), 'Idle recovery exposes the terminal claim and preserves manual retry');
    MailMonitor::heartbeat($dir);
    $db->exec('UPDATE oc_cmteh_quote_quota SET used_bytes=268435455');
    $report = MailMonitor::inspect($db,DB_PREFIX,$dir);
    ok($report['heartbeat_age_s']<5 && in_array('quota_critical',$report['alerts'],true)
        && in_array('disk_low', MailMonitor::alerts(['disk_free_bytes'=>1]+$report),true), 'Heartbeat, quota and local disk thresholds');
    ok(MailMonitor::changed($dir,$report) && !MailMonitor::changed($dir,$report), 'Cron suppresses repeated alerts');
    for ($i=0; $i<2; $i++) { $report['pending']++; MailMonitor::changed($dir,$report); }
    ok(in_array('queue_growing',$report['alerts'],true), 'Growth across consecutive cycles is reported');

    $lid = $submit(new Lead($db,DB_PREFIX),$common+['request_items'=>[['article'=>'001A','quantity'=>2]]]);
    $qn = ManagerLetter::number($numbers,'quote/'.$qid);
    $ln = ManagerLetter::number($numbers,'lead/'.$lid);
    $db->exec('UPDATE oc_cmteh_quote_ack SET available_at=UTC_TIMESTAMP()');
    $accepted = 0;
    $lost = static function() use (&$accepted): void { $accepted++; throw new SmtpUnconfirmed(); };
    foreach ([$quote,$lead] as $worker) {
        ok($worker->run($lost)['failed']===2 && $worker->run($lost)['failed']===0, 'Lost manager and client replies block automatic retries');
    }
    ok($accepted===4 && $lead->requeueFailed()===0 && !$q->retry($qid), 'Unconfirmed sends are excluded from generic retries');
    $review = iterator_to_array(MailReview::pending($db,$numbers,'example.test'));
    ok(count($review)===4 && count(array_unique(array_column($review,'message_id')))===4, 'Separate Message-ID for each request and recipient role');
    MailReview::resolve($db,$numbers,(string)$qn,'manager','sent');
    MailReview::resolve($db,$numbers,(string)$ln,'client','retry');
    ok($q->find($qid)['status']==='sent' && $lead->failedCount()===2 && $lead->run(static function(){})['sent']===1, 'Reconciliation affects only the selected role');
    $db->exec("UPDATE oc_cmteh_quote_outbox SET status='sending',attempts=1,last_error='smtp_unconfirmed',available_at=UTC_TIMESTAMP()");
    ok($quote->recover()['failed']===1 && !$q->retry($qid), 'Crash after transport requires provider reconciliation');

    $settings = ['from'=>'sender@example.test','to'=>['receiver@example.test'],'from_name'=>'Test',
        'site'=>['phone'=>'+7 (921) 000-00-11','email'=>'cms@example.test']];
    $file = static fn($bytes,$name) => ['filename'=>$name,'bytes'=>$bytes,'mime'=>'text/csv','file_hash'=>hash('sha256',$bytes)];
    $safe = $file("Артикул;Количество\nDZ123;3",'list.csv');
    $unsafe = $file("Артикул;Количество\n=FORMULA;3",'list.csv');
    ok(QuoteAttachment::inspect($safe)==='table' && QuoteAttachment::inspect($unsafe)==='unavailable','Offline CSV fallback excludes formulas');
    foreach ([$safe,$unsafe] as $i=>$f) {
        $data = $common+['public_id'=>$qid,'input_kind'=>'file','attachment'=>$f,'file_hash'=>$f['file_hash']];
        $message = ManagerLetter::compose($settings,$data,'quote',$qn);
        preg_match('~base64\r\n\r\n([a-z0-9+/=\r\n]+)--~i',$message,$match);
        $plain = base64_decode($match[1],true);
        ok(!str_contains($message,'Content-Disposition: attachment') && str_contains($plain,"СМТ-$qn")
            && str_contains($plain,$i?'Карантин':'DZ123;3') && !str_contains($plain,'FORMULA'), 'Offline notice keeps number without forwarding unchecked file');
    }
    [, $message] = ClientReceipt::compose($settings,$common+['public_id'=>$qid],'quote',$qn);
    preg_match('~base64\r\n\r\n([a-z0-9+/=\r\n]+)--~i',$message,$match);
    ok(str_contains(base64_decode($match[1],true),$settings['site']['phone']) && str_contains($message,'Reply-To: <cms@example.test>'), 'Client receipt uses current storefront contacts');
} finally {
    foreach (['manager-mail.heartbeat','manager-mail.watch.json'] as $name) if (is_file("$dir/$name")) unlink("$dir/$name");
    rmdir($dir);
}
