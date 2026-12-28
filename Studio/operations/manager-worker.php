<?php
declare(strict_types=1);
use Cmteh\{ClientReceipt,Quote,Database,LeadOutbox,LeadMail,QuoteOutbox,SmtpMailer,ManagerLetter};
if (PHP_SAPI !== 'cli' || $argc !== 3 || !in_array($argv[2],['init','run','check'],true)) exit(2);
umask(0077);
ini_set('display_errors','0');
try {
    require $argv[1];
    if (HTTP_SERVER !== 'https://test.cmteh.ru/' || DB_PREFIX !== 'oc_') throw new RuntimeException();
    foreach (['Database','LeadMail','LeadOutbox','QuoteMail','QuoteOutbox'] as $class) require_once DIR_EXTENSION."cmteh/system/$class.php";
    require_once __DIR__.'/ManagerLetter.php';
    require_once __DIR__.'/ClientReceipt.php';
    $private = Database::privateDir();
    $lock = fopen($private.'/manager-mail.lock','c');
    if (!flock($lock,LOCK_EX|LOCK_NB)) exit(0);
    $s = SmtpMailer::settings(SmtpMailer::readConfig($private));
    if ($s['from'] !== 'info@cmteh.ru' || $s['to'] !== ['info@cmteh.ru'] || $s['host'] !== 'smtp.yandex.ru') throw new RuntimeException();
    $path = $private.'/manager-numbers.sqlite';
    if (is_link($path) || ($argv[2]==='init') === file_exists($path)) throw new RuntimeException();
    $numbers = new PDO('sqlite:'.$path);
    if ($argv[2]==='init') $numbers->exec('CREATE TABLE requests(number INTEGER PRIMARY KEY AUTOINCREMENT, request_key TEXT NOT NULL UNIQUE)');
    $numbers->query('SELECT number FROM requests LIMIT 1');
    $db = Database::connectFromOpenCart();
    if ($argv[2]!=='run') { echo "Ready\n"; exit; }
    $deliver = SmtpMailer::deliver($s);
    // Hold the same recursive MySQL locks across the eligibility read and single claim.
    // These are released when this short-lived CLI connection closes.
    $database = $db->query('SELECT DATABASE()')->fetchColumn();
    foreach (['lead','quote'] as $queue) {
        $mutex = hash('sha256', "cmteh-$queue-outbox:$database:".DB_PREFIX);
        $get = $db->prepare('SELECT GET_LOCK(?,0)');
        $get->execute([$mutex]);
        if ((int)$get->fetchColumn() !== 1) exit(1);
    }
    $until = time()+48;
    $fail = false;
    for ($i=0; $i<10 && time()<$until; $i++) {
        // The outboxes claim a manager notification first, then an eligible client receipt.
        $kind = $db->query("SELECT kind FROM (
            SELECT 'lead' kind,available_at FROM oc_cmteh_lead_outbox WHERE status IN ('pending','retry')
            UNION ALL SELECT 'quote',available_at FROM oc_cmteh_quote_outbox WHERE attempts<3 AND status IN ('pending','retry','sending')
            UNION ALL SELECT 'lead',available_at FROM oc_cmteh_lead_ack WHERE status IN ('pending','retry')
            UNION ALL SELECT 'quote',available_at FROM oc_cmteh_quote_ack WHERE attempts<3 AND status IN ('pending','retry')
            ) jobs WHERE available_at<=UTC_TIMESTAMP() ORDER BY available_at,kind LIMIT 1")->fetchColumn();
        if (!$kind) break;
        $worker = $kind==='lead' ? new LeadOutbox($db,DB_PREFIX) : new QuoteOutbox($db,DB_PREFIX);
        $result = $worker->run(static function(array $job) use ($kind,$numbers,$s,$deliver,$db) {
            $role = $kind==='lead' ? $job['kind'] : $job['mail_kind'];
            $data = $kind==='lead' ? $job['lead'] : $job;
            $n = ManagerLetter::number($numbers,$kind.'/'.$data['public_id']);
            if ($role===LeadMail::CLIENT_ACK) {
                if ($kind==='quote' && $data['input_kind']==='file') {
                    $data['attachment'] = (new Quote($db,DB_PREFIX))->attachment($data['public_id']);
                }
                [$to,$message] = ClientReceipt::compose($s,$data,$kind,$n);
                $deliver($to,$message);
                return;
            }
            if ($role!==($kind==='lead'?LeadMail::MANAGER:'manager_quote')) throw new RuntimeException();
            $deliver($s['to'],ManagerLetter::compose($s,$data,$kind,$n));
        },1);
        if ($result['failed'] || $result['retry']) $fail = true;
        if ($result['busy'] || !$result['sent']) break;
    }
    if ($fail) throw new RuntimeException();
} catch (Throwable $e) {
    fwrite(STDERR,"Manager mail check failed at ".basename($e->getFile())." line ".$e->getLine()."\n");
    exit(1);
}
