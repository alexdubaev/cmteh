<?php

declare(strict_types=1);

namespace Cmteh;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/Lead.php';
require_once __DIR__ . '/LeadMail.php';

final class LeadOutbox
{
    private const RETRY_SECONDS = [60, 300, 1800];

    public function __construct(private readonly PDO $pdo, private readonly string $prefix)
    {
        if (!preg_match('/^[a-zA-Z0-9_]{0,40}$/D', $prefix)) {
            throw new InvalidArgumentException('Invalid lead table prefix.');
        }
    }

    public function recover(): array
    {
        return $this->process(null, 0);
    }

    /**
     * Sends due manager letters (`{table}_outbox`) and client acknowledgements (`{table}_ack`).
     * The transport receives ['kind' => manager_lead|client_ack, 'lead' => Lead::find() + public_id].
     *
     * @return array{busy: bool, sent: int, retry: int, failed: int}
     */
    public function run(callable $send, int $limit = 5): array
    {
        return $this->process($send, $limit);
    }

    private function process(?callable $send, int $limit): array
    {
        $table = $this->prefix . 'cmteh_lead';
        $database = $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $lock = hash('sha256', "cmteh-lead-outbox:$database:$this->prefix");
        $acquire = $this->pdo->prepare('SELECT GET_LOCK(?, 0)');
        $acquire->execute([$lock]);
        $acquired = $acquire->fetchColumn();
        $counts = ['busy' => false, 'sent' => 0, 'retry' => 0, 'failed' => 0];
        if ($acquired === null || $acquired === false) {
            throw new RuntimeException('Lead worker could not acquire the database lock.');
        }
        if ((int) $acquired !== 1) {
            $counts['busy'] = true;

            return $counts;
        }

        try {
            $start = hrtime(true);
            $limit = min(10, max(1, $limit));
            $leads = new Lead($this->pdo, $this->prefix);
            $queues = [LeadMail::MANAGER => "{$table}_outbox", LeadMail::CLIENT_ACK => "{$table}_ack"];
            foreach ($queues as $kind => $queue) {
                if ($kind === LeadMail::CLIENT_ACK && !$this->exists($queue)) {
                    continue;
                }
                $counts['failed'] += $this->pdo->exec("UPDATE {$queue} SET status='failed'
                    WHERE status='retry' AND last_error='smtp_unconfirmed' AND available_at<=UTC_TIMESTAMP()");
                if ($send === null) { continue; }
                $jobs = $this->pdo->query("SELECT o.lead_id, o.attempts, l.public_id
                    FROM {$queue} o INNER JOIN {$table} l ON l.lead_id = o.lead_id
                    WHERE o.status IN ('pending', 'retry') AND COALESCE(o.last_error,'') <> 'smtp_unconfirmed' AND o.available_at <= UTC_TIMESTAMP()
                    ORDER BY o.available_at, o.lead_id LIMIT $limit")->fetchAll(PDO::FETCH_ASSOC);
                $claim = $this->pdo->prepare("UPDATE {$queue}
                    SET attempts = ?, status = ?, available_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND),
                        last_error = 'smtp_unconfirmed'
                    WHERE lead_id = ?");
                $sent = $this->pdo->prepare("UPDATE {$queue}
                    SET status = 'sent', sent_at = UTC_TIMESTAMP(), last_error = NULL WHERE lead_id = ?");
                foreach ($jobs as $job) {
                    if (hrtime(true) - $start >= 15000000000) {
                        break 2;
                    }
                    $attempt = (int) $job['attempts'];
                    $delay = self::RETRY_SECONDS[$attempt] ?? null;
                    if ($delay === null) {
                        throw new RuntimeException('Invalid lead attempt count.');
                    }

                    // Persist the attempt before contacting SMTP. A crash cannot create unbounded retries.
                    $status = $attempt + 1 < count(self::RETRY_SECONDS) ? 'retry' : 'failed';
                    $claim->execute([$attempt + 1, $status, $delay, $job['lead_id']]);
                    try {
                        $lead = $leads->find($job['public_id']);
                        if ($lead === null) {
                            throw new RuntimeException('Lead unavailable.');
                        }
                        $send(['kind' => $kind, 'lead' => $lead]);
                    } catch (Throwable $error) {
                        if ($error instanceof SmtpUnconfirmed) $status = 'failed';
                        $reason = $error instanceof SmtpUnconfirmed ? 'smtp_unconfirmed' : 'delivery_not_confirmed';
                        $this->pdo->prepare("UPDATE {$queue} SET status=?,last_error=? WHERE lead_id=?")
                            ->execute([$status,$reason,$job['lead_id']]);
                        $counts[$status]++;
                        continue;
                    }
                    $sent->execute([$job['lead_id']]);
                    $counts['sent']++;
                }
                $limit -= count($jobs);
                if ($limit < 1) {
                    break;
                }
            }

            return $counts;
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lock]);
        }
    }

    /** Letters (leads, quotes, client acknowledgements) that exhausted every retry; shown on the admin panel. */
    public function failedCount(): int
    {
        $total = 0;
        foreach (['cmteh_lead_outbox', 'cmteh_lead_ack', 'cmteh_quote_outbox', 'cmteh_quote_ack'] as $suffix) {
            if ($this->exists($this->prefix . $suffix)) {
                $total += (int) $this->pdo->query("SELECT COUNT(*) FROM {$this->prefix}{$suffix} WHERE status = 'failed'")->fetchColumn();
            }
        }

        return $total;
    }

    /** Failed client acknowledgements across both request types. */
    public function failedAcknowledgementCount(): int
    {
        $total = 0;
        foreach (['cmteh_lead_ack', 'cmteh_quote_ack'] as $suffix) {
            if ($this->exists($this->prefix . $suffix)) {
                $total += (int) $this->pdo->query("SELECT COUNT(*) FROM {$this->prefix}{$suffix} WHERE status = 'failed'")->fetchColumn();
            }
        }

        return $total;
    }

    /** Returns failed lead letters and acknowledgements to the queue after the mail settings were fixed. */
    public function requeueFailed(): int
    {
        $total = 0;
        foreach (['cmteh_lead_outbox', 'cmteh_lead_ack'] as $suffix) {
            if ($this->exists($this->prefix . $suffix)) {
                $total += $this->pdo->exec("UPDATE {$this->prefix}{$suffix}
                    SET status = 'retry', attempts = 0, available_at = UTC_TIMESTAMP(), last_error = NULL WHERE status = 'failed' AND COALESCE(last_error,'') <> 'smtp_unconfirmed'");
            }
        }

        return $total;
    }

    private function exists(string $table): bool
    {
        $query = $this->pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $query->execute([$table]);

        return (int) $query->fetchColumn() === 1;
    }
}
