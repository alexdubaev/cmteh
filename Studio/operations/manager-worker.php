<?php
declare(strict_types=1);
use Cmteh\{MailReview,Catalog,StorefrontCopy,QuoteAttachment,MailMonitor,ClientReceipt,Quote,Database,LeadOutbox,LeadMail,QuoteOutbox,SmtpMailer,ManagerLetter};
if (PHP_SAPI !== 'cli' || !(($argc === 3 && in_array($argv[2],['init','run','check','monitor','watch','review'],true))
    || ($argc === 6 && $argv[2] === 'resolve'))) exit(2);
umask(0077);
ini_set('display_errors','0');
try {
    require $argv[1];
    if (HTTP_SERVER !== 'https://test.cmteh.ru/' || DB_PREFIX !== 'oc_') throw new RuntimeException();
    foreach (['Database','LeadMail','LeadOutbox','QuoteMail','QuoteOutbox','QuoteAttachment','StorefrontCopy'] as $class) require_once DIR_EXTENSION."cmteh/system/$class.php";
    require_once __DIR__.'/ManagerLetter.php';
    require_once __DIR__.'/ClientReceipt.php';
    require_once __DIR__.'/MailMonitor.php';
    require_once __DIR__.'/MailReview.php';
    $private = Database::privateDir();
    if (in_array($argv[2], ['monitor','watch'], true)) {
        // Independent of the delivery lock, SMTP credentials and the SQLite registry.
        $report = MailMonitor::inspect(Database::connectFromOpenCart(), DB_PREFIX, $private);
        if ($argv[2] === 'monitor' || MailMonitor::changed($private, $report)) {
            echo json_encode($report, JSON_THROW_ON_ERROR)."\n";
        }
        exit($report['alerts'] ? 1 : 0);
    }
    $lock = fopen($private.'/manager-mail.lock','c');
    if (!flock($lock,LOCK_EX|LOCK_NB)) exit($argv[2]==='run' ? 0 : 1);
    $s = SmtpMailer::settings(SmtpMailer::readConfig($private));
    if ($s['from'] !== 'info@cmteh.ru' || $s['to'] !== ['info@cmteh.ru'] || $s['host'] !== 'smtp.yandex.ru') throw new RuntimeException();
    $path = $private.'/manager-numbers.sqlite';
    if (is_link($path) || ($argv[2]==='init') === file_exists($path)) throw new RuntimeException();
    $numbers = new PDO('sqlite:'.$path);
    if ($argv[2]==='init') $numbers->exec('CREATE TABLE requests(number INTEGER PRIMARY KEY AUTOINCREMENT, request_key TEXT NOT NULL UNIQUE)');
    $numbers->query('SELECT number FROM requests LIMIT 1');
    $db = Database::connectFromOpenCart();
    if (in_array($argv[2], ['init','check'], true)) { echo "Ready\n"; exit; }
    // Hold the same recursive MySQL locks across the eligibility read and single claim.
    // These are released when this short-lived CLI connection closes.
    $database = $db->query('SELECT DATABASE()')->fetchColumn();
    foreach (['lead','quote'] as $queue) {
        $mutex = hash('sha256', "cmteh-$queue-outbox:$database:".DB_PREFIX);
        $get = $db->prepare('SELECT GET_LOCK(?,0)');
        $get->execute([$mutex]);
        if ((int)$get->fetchColumn() !== 1) exit(1);
    }
    if ($argv[2]==='review') {
        foreach (MailReview::pending($db, $numbers, explode('@', $s['from'])[1]) as $row) {
            echo json_encode($row, JSON_THROW_ON_ERROR)."\n";
        }
        exit;
    }
    if ($argv[2]==='resolve') {
        MailReview::resolve($db,$numbers,$argv[3],$argv[4],$argv[5]);
        echo "Updated\n";
        exit;
    }
    $until = time()+48;
    $workers = ['lead' => new LeadOutbox($db,DB_PREFIX), 'quote' => new QuoteOutbox($db,DB_PREFIX)];
    $fail = false;
    foreach ($workers as $worker) {
        $recovered = $worker->recover();
        if ($recovered['busy']) throw new RuntimeException();
        if ($recovered['failed']) $fail = true;
    }
    $deliver = SmtpMailer::deliver($s);
    $s['site'] = StorefrontCopy::site((new Catalog($db,DB_PREFIX))->content('site') ?? []);
    for ($i=0; $i<10 && time()<$until; $i++) {
        // The outboxes claim a manager notification first, then an eligible client receipt.
        $kind = $db->query("SELECT kind FROM (
            SELECT 'lead' kind,available_at FROM oc_cmteh_lead_outbox WHERE status IN ('pending','retry')
            UNION ALL SELECT 'quote',available_at FROM oc_cmteh_quote_outbox WHERE attempts<3 AND status IN ('pending','retry')
            UNION ALL SELECT 'lead',available_at FROM oc_cmteh_lead_ack WHERE status IN ('pending','retry')
            UNION ALL SELECT 'quote',available_at FROM oc_cmteh_quote_ack WHERE attempts<3 AND status IN ('pending','retry')
            ) jobs WHERE available_at<=UTC_TIMESTAMP() ORDER BY available_at,kind LIMIT 1")->fetchColumn();
        if (!$kind) break;
        $worker = $workers[$kind];
        $result = $worker->run(static function(array $job) use ($kind,$numbers,$s,$deliver,$db) {
            $role = $kind==='lead' ? $job['kind'] : $job['mail_kind'];
            $data = $kind==='lead' ? $job['lead'] : $job;
            $n = ManagerLetter::number($numbers,$kind.'/'.$data['public_id']);
            if ($role===LeadMail::CLIENT_ACK) {
                if ($kind==='quote' && $data['input_kind']==='file') {
                    $file = (new Quote($db,DB_PREFIX))->attachment($data['public_id']);
                    if ($file && in_array(QuoteAttachment::inspect($file), ['clean','table'], true)) $data['attachment'] = $file;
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
    MailMonitor::heartbeat($private);
    if ($fail) throw new RuntimeException();
} catch (Throwable $e) {
    fwrite(STDERR,"Manager mail check failed at ".basename($e->getFile())." line ".$e->getLine()."\n");
    exit(1);
}
