<?php
declare(strict_types=1);
namespace Cmteh;
use PDO;
use RuntimeException;
use Throwable;
require_once __DIR__ . '/Quote.php';

final class QuoteOutbox
{
    public function __construct(private readonly PDO $pdo, private readonly string $prefix)
    {
        if (!preg_match('/^[a-zA-Z0-9_]{0,40}$/D', $prefix)) { throw new \InvalidArgumentException('Invalid quote prefix.'); }
    }

    /** Recovery and delivery share the advisory lock, including the idle-queue path. */
    public function recover(): array
    {
        return $this->process(null, 0);
    }

    public function run(callable $send, int $limit = 5): array
    {
        return $this->process($send, $limit);
    }

    private function process(?callable $send, int $limit): array
    {
        $t = $this->prefix . 'cmteh_quote';
        $lock = hash('sha256', 'cmteh-quote-outbox:' . $this->pdo->query('SELECT DATABASE()')->fetchColumn() . ':' . $this->prefix);
        $stmt = $this->pdo->prepare('SELECT GET_LOCK(?,0)'); $stmt->execute([$lock]); $acquired = $stmt->fetchColumn();
        if ($acquired === null || $acquired === false) { throw new RuntimeException('Quote worker lock unavailable.'); }
        $counts = ['busy' => (int) $acquired !== 1, 'sent' => 0, 'retry' => 0, 'failed' => 0];
        if ($counts['busy']) { return $counts; }
        try {
            // A lost SMTP confirmation needs reconciliation, even when the process died before
            // saving 'sent'. A legacy claim that never reached SMTP keeps its retry budget.
            $counts['failed'] = $this->pdo->exec("UPDATE {$t}_outbox SET status='failed'
                WHERE status='sending' AND available_at<=UTC_TIMESTAMP()
                AND (attempts>=3 OR last_error='smtp_unconfirmed')");
            $this->pdo->exec("UPDATE {$t}_outbox SET status='retry',last_error='delivery_not_confirmed'
                WHERE status='sending' AND available_at<=UTC_TIMESTAMP()");
            if ($this->hasAcknowledgements($t)) {
                $counts['failed'] += $this->pdo->exec("UPDATE {$t}_ack SET status='failed'
                    WHERE status='retry' AND last_error='smtp_unconfirmed' AND available_at<=UTC_TIMESTAMP()");
            }
            if ($send === null) { return $counts; }
            $limit = max(1, min(10, $limit));
            $jobs = $this->pdo->query("SELECT q.public_id,o.quote_id,o.attempts FROM {$t}_outbox o
                JOIN {$t} q ON q.quote_id=o.quote_id WHERE o.status IN ('pending','retry')
                AND o.available_at<=UTC_TIMESTAMP() AND o.attempts<3 ORDER BY o.available_at,o.quote_id LIMIT $limit")->fetchAll(PDO::FETCH_ASSOC);
            $service = new Quote($this->pdo, $this->prefix); $start = hrtime(true);
            foreach ($jobs as $job) {
                if (hrtime(true) - $start > 15000000000) { break; }
                $attempt = (int) $job['attempts'] + 1;
                $this->pdo->prepare("UPDATE {$t}_outbox SET status='sending',attempts=?,
                    available_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 300 SECOND),last_error='smtp_unconfirmed' WHERE quote_id=?")
                    ->execute([$attempt,$job['quote_id']]);
                try {
                    $quote = $service->find($job['public_id']);
                    $quote['attachment'] = $service->attachment($job['public_id']);
                    $quote['mail_kind'] = 'manager_quote';
                    if ($quote['input_kind'] === 'file' && $quote['attachment'] === null) { throw new RuntimeException('Original unavailable.'); }
                    $send($quote);
                } catch (Throwable $e) {
                    $status = $attempt < 3 && !($e instanceof SmtpUnconfirmed) ? 'retry' : 'failed';
                    $reason = $e instanceof SmtpUnconfirmed ? 'smtp_unconfirmed' : 'delivery_not_confirmed';
                    $this->pdo->prepare("UPDATE {$t}_outbox SET status=?,last_error=?,available_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL ? SECOND)
                        WHERE quote_id=?")->execute([$status,$reason,[60,300,1800][$attempt-1],$job['quote_id']]);
                    $counts[$status]++; continue;
                }
                // If this write fails after DATA, the claim will be held for reconciliation.
                $this->pdo->prepare("UPDATE {$t}_outbox SET status='sent',sent_at=UTC_TIMESTAMP(),last_error=NULL WHERE quote_id=?")
                    ->execute([$job['quote_id']]);
                $counts['sent']++;
            }
            $this->acknowledgements($t, $send, $limit - count($jobs), $start, $service, $counts);
            return $counts;
        } finally { $this->pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]); }
    }

    private function hasAcknowledgements(string $t): bool
    {
        $exists = $this->pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
        $exists->execute([$t . '_ack']);
        return (int)$exists->fetchColumn() === 1;
    }

    /** Client acknowledgements (ADR 0009): claim before transport, three attempts, no attachment loaded. */
    private function acknowledgements(string $t, callable $send, int $limit, int $start, Quote $service, array &$counts): void
    {
        if ($limit < 1 || !$this->hasAcknowledgements($t)) { return; }
        $jobs = $this->pdo->query("SELECT q.public_id,a.quote_id,a.attempts FROM {$t}_ack a JOIN {$t} q ON q.quote_id=a.quote_id
            WHERE a.status IN ('pending','retry') AND COALESCE(a.last_error,'')<>'smtp_unconfirmed' AND a.available_at<=UTC_TIMESTAMP() AND a.attempts<3
            ORDER BY a.available_at,a.quote_id LIMIT $limit")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($jobs as $job) {
            if (hrtime(true) - $start > 15000000000) { break; }
            $attempt = (int) $job['attempts'] + 1; $status = $attempt < 3 ? 'retry' : 'failed';
            $this->pdo->prepare("UPDATE {$t}_ack SET status=?,attempts=?,available_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL ? SECOND),
                last_error='smtp_unconfirmed' WHERE quote_id=?")->execute([$status,$attempt,[60,300,1800][$attempt-1],$job['quote_id']]);
            try {
                $quote = $service->find($job['public_id']);
                if ($quote === null) { throw new RuntimeException('Quote unavailable.'); }
                $send($quote + ['mail_kind' => 'client_ack']);
            } catch (Throwable $e) {
                if ($e instanceof SmtpUnconfirmed) $status = 'failed';
                $reason = $e instanceof SmtpUnconfirmed ? 'smtp_unconfirmed' : 'delivery_not_confirmed';
                $this->pdo->prepare("UPDATE {$t}_ack SET status=?,last_error=? WHERE quote_id=?")
                    ->execute([$status,$reason,$job['quote_id']]);
                $counts[$status]++; continue;
            }
            $this->pdo->prepare("UPDATE {$t}_ack SET status='sent',sent_at=UTC_TIMESTAMP(),last_error=NULL WHERE quote_id=?")->execute([$job['quote_id']]);
            $counts['sent']++;
        }
    }
}
