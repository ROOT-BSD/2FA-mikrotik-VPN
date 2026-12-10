<?php

declare(strict_types=1);

namespace VpnGw\Admin;

use Psr\Clock\ClockInterface;
use VpnGw\Config;
use VpnGw\Log\AuditLogger;
use VpnGw\Mail\Notifier;
use VpnGw\Storage\Database;
use VpnGw\Version;

/**
 * Daily or weekly digest e-mail to administrators: the activity report for the past day or
 * week (text in the body, the full report as an Excel attachment).
 *
 * Sent by bin/digest.php, which the hourly vpn-gw-cleanup timer runs: once DIGEST_HOUR has come
 * (and, for a weekly digest, on DIGEST_WEEKDAY), for a period not sent yet (meta
 * «digest_last»). A missed hour is caught up on the next run. Recipients: every
 * administrator with an e-mail («Адміністратори») plus DIGEST_RECIPIENTS.
 *
 * @phpstan-type Period array{anchor: string, from: string, to: string}
 */
final class Digest
{
    public const META_LAST = 'digest_last';

    public function __construct(
        private readonly Config $cfg,
        private readonly Database $db,
        private readonly LogReader $reader,
        private readonly Notifier $notifier,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * The latest period whose sending time has come; null — the digest is off.
     * daily: the previous day; weekly: the 7 days before the latest DIGEST_WEEKDAY.
     *
     * @return Period|null
     */
    public static function latest(string $schedule, int $hour, int $weekday, \DateTimeImmutable $now): ?array
    {
        if ($schedule !== 'daily' && $schedule !== 'weekly') {
            return null;
        }
        $day = $now->setTime(0, 0);
        for ($i = 0; $i < 8; $i++) {
            $d = $day->modify("-$i day");
            $sendAt = $d->setTime($hour, 0);
            if ($sendAt > $now || ($schedule === 'weekly' && (int) $d->format('N') !== $weekday)) {
                continue;
            }
            $days = $schedule === 'daily' ? 1 : 7;
            return ['anchor' => $d->format('Y-m-d'), 'from' => $d->modify("-$days day")->format('Y-m-d'), 'to' => $d->modify('-1 day')->format('Y-m-d')];
        }
        return null;
    }

    /** @return Period|null the period to send now; null — off or already sent */
    public function due(): ?array
    {
        $p = self::latest($this->cfg->get('DIGEST_SCHEDULE'), $this->cfg->int('DIGEST_HOUR'), $this->cfg->int('DIGEST_WEEKDAY'), $this->clock->now());
        return $p === null || $this->db->meta(self::META_LAST) === $p['anchor'] ? null : $p;
    }

    /**
     * Administrators' e-mails and DIGEST_RECIPIENTS, without repeats.
     *
     * @return list<string>
     */
    public function recipients(): array
    {
        $out = [];
        foreach ($this->db->listAdmins() as $a) {
            if ($a['email'] !== null) {
                $out[strtolower($a['email'])] = true;
            }
        }
        foreach (preg_split('/[\s,;]+/', $this->cfg->get('DIGEST_RECIPIENTS')) ?: [] as $m) {
            if ($m !== '' && filter_var($m, FILTER_VALIDATE_EMAIL) !== false) {
                $out[strtolower($m)] = true;
            }
        }
        return array_keys($out);
    }

    /**
     * Sends the digest for a period. $period null — the scheduled one if due (bin/digest.php);
     * «Надіслати зараз» passes the latest period of the schedule (or the past 7 days when off).
     *
     * @param Period|null $period
     * @return array{status: 'sent'|'not_due'|'no_recipients'|'mail_off'|'failed', sent: int, recipients: int, period: Period|null}
     */
    public function run(?array $period = null, string $by = 'system'): array
    {
        $scheduled = $period === null;
        $period ??= $this->due();
        if ($period === null) {
            return ['status' => 'not_due', 'sent' => 0, 'recipients' => 0, 'period' => null];
        }
        $to = $this->recipients();
        $status = match (true) {
            !$this->notifier->enabled() => 'mail_off',
            $to === [] => 'no_recipients',
            default => null,
        };
        $sent = 0;
        if ($status === null) {
            $report = ActivityReport::build($this->reader, $period['from'], $period['to'], $this->clock->now()->format('Y-m-d H:i:s'));
            $body = ReportExport::text($report, [
                'version' => Version::CURRENT,
                'lockouts' => count($this->db->activeLockouts($this->clock->now()->getTimestamp())),
                'portal' => $this->cfg->externalPortalUrl(),
            ]);
            $title = $period['from'] === $period['to'] ? date('d.m.Y', (int) strtotime($period['from']))
                : date('d.m.Y', (int) strtotime($period['from'])) . '–' . date('d.m.Y', (int) strtotime($period['to']));
            $subject = "VPN-GW: дайджест за $title — входів {$report['totals']['success']}, невдалих {$report['totals']['fail']}";
            $file = 'VPN-GW_report_' . $period['from'] . ($period['from'] === $period['to'] ? '' : '_' . $period['to']) . '.xlsx';
            $sent = $this->notifier->digest($to, $subject, $body, ReportExport::xlsx($report), $file);
            $status = $sent > 0 ? 'sent' : 'failed';
        }
        if ($scheduled) {
            // also when nothing could be sent: one attempt per period, no hourly retries
            $this->db->setMeta(self::META_LAST, $period['anchor'], $this->clock->now()->format('Y-m-d H:i:s'));
        }
        $this->audit->event($status === 'sent' ? 'digest_sent' : 'digest_skipped', $by, null, [
            'status' => $status, 'from' => $period['from'], 'to' => $period['to'], 'recipients' => count($to), 'delivered' => $sent,
        ]);
        return ['status' => $status, 'sent' => $sent, 'recipients' => count($to), 'period' => $period];
    }

    /** @return Period the period «Надіслати зараз» sends: the latest scheduled one, or the past 7 days */
    public function manualPeriod(): array
    {
        $now = $this->clock->now();
        $p = self::latest($this->cfg->get('DIGEST_SCHEDULE'), $this->cfg->int('DIGEST_HOUR'), $this->cfg->int('DIGEST_WEEKDAY'), $now);
        $today = $now->setTime(0, 0);
        return $p ?? ['anchor' => $today->format('Y-m-d'), 'from' => $today->modify('-7 day')->format('Y-m-d'), 'to' => $today->modify('-1 day')->format('Y-m-d')];
    }
}
