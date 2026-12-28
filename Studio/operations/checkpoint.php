<?php
declare(strict_types=1);
// Offline acceptance ledger. No SMTP, database writes, customer data or secrets in stdout.
use Cmteh\Database;
if (PHP_SAPI !== 'cli' || $argc !== 4 || !in_array($argv[2], ['capture','compare','exact'], true)
    || !preg_match('/^[a-z0-9][a-z0-9-]{0,47}$/D', $argv[3])) exit(2);
umask(0077);
function ensureCheckpoint(bool $ok, string $message): void
{
    if (!$ok) throw new LogicException($message);
}
try {
    require $argv[1];
    require_once DIR_EXTENSION . 'cmteh/system/Database.php';
    $private = Database::privateDir();
    $file = $private . '/checkpoint-' . $argv[3];
    $registry = $private . '/manager-numbers.sqlite';
    ensureCheckpoint(is_file($registry) && !is_link($registry) && is_writable($registry), 'Registry unavailable');
    foreach (['manager-mail.lock', 'submission.lock'] as $name) {
        $path = $private . '/' . $name;
        ensureCheckpoint(!is_link($path) && ($lock = fopen($path, 'c')) && flock($lock, LOCK_EX | LOCK_NB), 'Busy, retry checkpoint');
        $locks[] = $lock;
    }
    $numbers = new PDO('sqlite:' . $registry, null, null, [PDO::ATTR_TIMEOUT => 3]);
    ensureCheckpoint($numbers->query('PRAGMA integrity_check')->fetchColumn() === 'ok', 'Registry integrity');
    $numbers->exec('BEGIN IMMEDIATE');
    $numbers->exec('ROLLBACK');
    $map = $numbers->query('SELECT request_key, number FROM requests ORDER BY number')->fetchAll(PDO::FETCH_KEY_PAIR);
    $high = (int)$numbers->query("SELECT seq FROM sqlite_sequence WHERE name='requests'")->fetchColumn();
    ensureCheckpoint($high >= max([0,...array_values($map)]), 'Registry sequence');
    $pdo = Database::connectFromOpenCart();
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->beginTransaction();
    $records = [];
    foreach (['lead','quote'] as $kind) {
        $table = DB_PREFIX . 'cmteh_' . $kind;
        $extra = $kind === 'quote' ? ',r.file_hash,r.attachment_deleted_at,SHA2(f.bytes,256) as actual' : '';
        $join = $kind === 'quote' ? "LEFT JOIN {$table}_attachment f USING(quote_id)" : '';
        $rows = $pdo->query("SELECT r.public_id,r.fingerprint,r.email,o.status manager,a.status customer $extra
            FROM $table r LEFT JOIN {$table}_outbox o USING({$kind}_id)
            LEFT JOIN {$table}_ack a USING({$kind}_id) $join ORDER BY r.public_id");
        foreach ($rows as $row) {
            $key = $kind . '/' . $row['public_id'];
            ensureCheckpoint(isset($row['manager']), 'Missing manager job');
            if ($kind === 'quote' && !$row['attachment_deleted_at']) {
                ensureCheckpoint($row['file_hash'] === $row['actual'], 'Attachment mismatch');
            }
            $records[$key] = [
                'hash' => hash('sha256', $row['fingerprint'] . '|' . $row['email'] . '|' . ($row['actual'] ?? '')),
                'manager' => $row['manager'], 'customer' => $row['customer'],
            ];
        }
    }
    $pdo->commit();
    $manifest = compact('map', 'records', 'high');
    $unmapped = array_diff_key($records, $map);
    if ($argv[2] === 'capture') {
        ensureCheckpoint(!file_exists($file) && !is_link($file) && mkdir($file, 0700), 'Checkpoint already exists');
        $copy = $file . '/manager-numbers.sqlite';
        $source = new SQLite3($registry, SQLITE3_OPEN_READONLY);
        $destination = new SQLite3($copy);
        ensureCheckpoint($source->backup($destination), 'SQLite backup failed');
        $destination->close();
        $source->close();
        $check = new PDO('sqlite:' . $copy);
        ensureCheckpoint($check->query('PRAGMA integrity_check')->fetchColumn() === 'ok'
            && $map === $check->query('SELECT request_key, number FROM requests ORDER BY number')->fetchAll(PDO::FETCH_KEY_PAIR),
            'Registry copy failed');
        $json = json_encode($manifest, JSON_THROW_ON_ERROR);
        ensureCheckpoint(file_put_contents($file . '/manifest.json', $json) === strlen($json), 'Manifest write failed');
        $added = 0;
    } else {
        $before = json_decode(file_get_contents($file . '/manifest.json'), true, 12, JSON_THROW_ON_ERROR);
        if ($argv[2] === 'exact') ensureCheckpoint($manifest === $before, 'Snapshot differs');
        ensureCheckpoint($high >= $before['high'] && !array_diff_assoc($before['map'], $map), 'Lost or reused number');
        foreach (array_diff_key($map, $before['map']) as $key => $number) {
            ensureCheckpoint($number > $before['high'] && isset($records[$key]), 'Invalid new number');
        }
        foreach ($before['records'] as $key => $old) {
            ensureCheckpoint(isset($records[$key]) && $records[$key]['hash'] === $old['hash'], 'Lost or changed request');
            foreach (['manager','customer'] as $role) {
                if ($old[$role] !== null) ensureCheckpoint($records[$key][$role] !== null, 'Lost mail job');
                if ($old[$role] === 'sent') ensureCheckpoint($records[$key][$role] === 'sent', 'Sent job requeued');
            }
        }
        ensureCheckpoint(!array_diff_key($unmapped, $before['records']), 'New request missing number');
        $added = count($records) - count($before['records']);
    }
    echo json_encode(['requests'=>count($records),'numbers'=>count($map),'unmapped'=>count($unmapped),
        'orphan_numbers'=>count(array_diff_key($map,$records)),'high'=>$high,'added'=>$added], JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, ($e instanceof LogicException ? $e->getMessage() : 'Checkpoint failed at line ' . $e->getLine()) . PHP_EOL);
    exit(1);
}
