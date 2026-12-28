<?php
declare(strict_types=1);
namespace Cmteh;

use PDO;
use RuntimeException;

/** Operate only under the worker's two MySQL advisory locks and its private file lock. */
final class MailReview
{
    /** List only technical references needed for checking the provider's submission log. */
    public static function pending(PDO $db, PDO $numbers, string $domain): \Generator
    {
        $lookup = $numbers->prepare('SELECT number FROM requests WHERE request_key=?');
        foreach (['lead','quote'] as $kind) {
            foreach (['manager'=>'outbox', 'client'=>'ack'] as $role=>$suffix) {
                $table = DB_PREFIX."cmteh_$kind";
                $rows = $db->query("SELECT q.public_id FROM {$table}_{$suffix} o JOIN $table q USING ({$kind}_id)
                    WHERE o.status='failed' AND o.last_error='smtp_unconfirmed'");
                foreach ($rows as $row) {
                    $key = $kind.'/'.$row['public_id'];
                    $lookup->execute([$key]);
                    $number = $lookup->fetchColumn();
                    $tag = $role === 'client' ? '-ack' : '';
                    yield ['number'=>$number ?: null, 'request'=>$key, 'role'=>$role,
                        'message_id'=>"<cmteh-$kind$tag-{$row['public_id']}@$domain>"];
                }
            }
        }
    }

    /** Mark received or authorize exactly one ordinary retry cycle for this one recipient role. */
    public static function resolve(PDO $db, PDO $numbers, string $reference, string $role, string $decision): void
    {
        if (preg_match('/^[1-9][0-9]{0,18}$/D',$reference)) {
            $stmt = $numbers->prepare('SELECT request_key FROM requests WHERE number=?');
            $stmt->execute([$reference]);
            $reference = (string)$stmt->fetchColumn();
        }
        if (!preg_match('~^(lead|quote)/([a-f0-9-]{36})$~D',$reference,$m)) throw new RuntimeException();
        $kind = $m[1];
        $suffix = match ($role) { 'manager'=>'outbox', 'client'=>'ack', default=>throw new RuntimeException() };
        $changes = match ($decision) {
            'sent'=>"o.status='sent',o.sent_at=UTC_TIMESTAMP()",
            'retry'=>"o.status='retry',o.attempts=0,o.available_at=UTC_TIMESTAMP()",
            default=>throw new RuntimeException(),
        };
        $table = DB_PREFIX."cmteh_$kind";
        $stmt = $db->prepare("UPDATE {$table}_{$suffix} o JOIN $table q USING ({$kind}_id)
            SET $changes,o.last_error=NULL WHERE q.public_id=? AND o.status='failed' AND o.last_error='smtp_unconfirmed'");
        $stmt->execute([$m[2]]);
        if ($stmt->rowCount() !== 1) throw new RuntimeException('No matching unresolved delivery');
    }
}
