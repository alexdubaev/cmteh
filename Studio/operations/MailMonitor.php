<?php
declare(strict_types=1);
namespace Cmteh;

use PDO;
use RuntimeException;

/** Report counters only. No addresses, request IDs, file names or SMTP configuration. */
final class MailMonitor
{
    private const HEARTBEAT = '/manager-mail.heartbeat';
    private const WATCH = '/manager-mail.watch.json';

    public static function heartbeat(string $private): void
    {
        $path = $private.self::HEARTBEAT;
        if (is_link($path) || !touch($path)) throw new RuntimeException('Cannot write heartbeat');
    }

    public static function inspect(PDO $db, string $prefix, string $private): array
    {
        if (!preg_match('/^[a-zA-Z0-9_]{0,40}$/D', $prefix)) throw new \InvalidArgumentException();
        $quota = $db->query("SELECT used_bytes FROM {$prefix}cmteh_quote_quota WHERE id=1")->fetchColumn();
        $beat = $private.self::HEARTBEAT;
        clearstatcache(true, $beat);
        $last = is_file($beat) && !is_link($beat) ? filemtime($beat) : false;
        $free = disk_free_space($private);
        $report = [
            'heartbeat_age_s' => $last === false ? null : time() - $last,
            'disk_free_bytes' => $free === false ? null : (int)$free,
            'quota_used_bytes' => $quota === false ? null : (int)$quota,
            'quota_bytes' => Quote::QUOTA_BYTES,
            'scanner_ready' => QuoteAttachment::scannerReady(),
            'pending' => 0, 'oldest_due_s' => 0, 'expired' => 0, 'failed' => 0, 'unconfirmed' => 0,
        ];
        foreach (['lead_outbox', 'lead_ack', 'quote_outbox', 'quote_ack'] as $suffix) {
            $queue = "{$prefix}cmteh_$suffix";
            $row = $db->query("SELECT
                SUM(status IN ('pending','retry')) pending,
                MAX(IF(status IN ('pending','retry'), TIMESTAMPDIFF(SECOND,available_at,UTC_TIMESTAMP()),0)) oldest_due_s,
                SUM((status='sending' OR (status='retry' AND last_error='smtp_unconfirmed')) AND available_at<=UTC_TIMESTAMP()) expired,
                SUM(status='failed') failed,
                SUM(status='failed' AND last_error='smtp_unconfirmed') unconfirmed
                FROM {$queue} WHERE status<>'sent'")->fetch(PDO::FETCH_ASSOC);
            foreach (['pending','expired','failed','unconfirmed'] as $key) $report[$key] += (int)$row[$key];
            $report['oldest_due_s'] = max($report['oldest_due_s'], (int)$row['oldest_due_s']);
        }
        $report['alerts'] = self::alerts($report);
        return $report;
    }

    public static function alerts(array $r): array
    {
        $alerts = [];
        if ($r['heartbeat_age_s'] === null || $r['heartbeat_age_s'] < -5 || $r['heartbeat_age_s'] > 125) $alerts[] = 'worker_missing';
        if ($r['disk_free_bytes'] === null || $r['disk_free_bytes'] < 256*1024*1024) $alerts[] = 'disk_low';
        if ($r['quota_used_bytes'] === null || $r['quota_used_bytes'] >= 0.8*$r['quota_bytes']) $alerts[] = 'quota_high';
        if ($r['quota_used_bytes'] !== null && $r['quota_bytes'] - $r['quota_used_bytes'] < QuoteInput::FILE_BYTES) $alerts[] = 'quota_critical';
        if (!$r['scanner_ready']) $alerts[] = 'scanner_unavailable';
        if ($r['pending'] >= 10 || $r['oldest_due_s'] >= 300) $alerts[] = 'queue_backlog';
        if ($r['expired']) $alerts[] = 'lease_expired';
        if ($r['failed']) $alerts[] = 'mail_failed';
        if ($r['unconfirmed']) $alerts[] = 'smtp_unconfirmed';
        return $alerts;
    }

    /** Cron emits transitions, growth and a six-hour reminder while an incident is open. */
    public static function changed(string $private, array &$report): bool
    {
        $path = $private.self::WATCH;
        if (is_link($path) || !($file = fopen($path, 'c+'))) throw new RuntimeException();
        try {
            if (!flock($file, LOCK_EX)) throw new RuntimeException();
            $prev = json_decode((string)stream_get_contents($file, 4096), true) ?: [];
            $now = time();
            $growth = $report['pending'] > ($prev['pending'] ?? $report['pending']) ? ($prev['growth'] ?? 0) + 1 : 0;
            if ($growth >= 2 || ($report['pending'] > 0 && $report['pending'] >= ($prev['pending'] ?? 0)
                && in_array('queue_growing', $prev['alerts'] ?? [], true))) $report['alerts'][] = 'queue_growing';
            $changed = $report['alerts'] !== ($prev['alerts'] ?? [])
                || $report['failed'] > ($prev['failed'] ?? 0)
                || ($report['alerts'] && $now - ($prev['notified'] ?? 0) >= 21600);
            $state = json_encode([
                'alerts' => $report['alerts'], 'pending' => $report['pending'], 'failed' => $report['failed'],
                'growth' => $growth, 'notified' => $changed ? $now : ($prev['notified'] ?? 0),
            ], JSON_THROW_ON_ERROR);
            if (!rewind($file) || !ftruncate($file, 0) || fwrite($file, $state) !== strlen($state) || !fflush($file)) {
                throw new RuntimeException();
            }
            return $changed;
        } finally {
            fclose($file);
        }
    }
}
