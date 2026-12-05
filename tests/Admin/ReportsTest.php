<?php

declare(strict_types=1);

namespace VpnGw\Tests\Admin;

use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\TestCase;
use VpnGw\Admin\ActivityReport;
use VpnGw\Admin\AdminAuth;
use VpnGw\Admin\Digest;
use VpnGw\Admin\LogReader;
use VpnGw\Admin\ReportExport;
use VpnGw\Admin\Xlsx;
use VpnGw\Log\AuditLogger;
use VpnGw\Mail\Notifier;
use VpnGw\Storage\Database;
use VpnGw\Tests\Support\FrozenClock;
use VpnGw\Tests\Support\TempDir;
use VpnGw\Tests\Support\TestConfig;

/** 1.1: «Звіти» and the administrators' digest. */
final class ReportsTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = TempDir::make();
        mkdir($this->tmp . '/logs', 0700, true);
    }

    protected function tearDown(): void
    {
        TempDir::remove($this->tmp);
    }

    private static function line(string $event, string $user, string $ip, string $time, array $extra = []): string
    {
        return json_encode(['message' => $event, 'datetime' => $time, 'level_name' => 'INFO',
            'context' => ['event' => $event, 'user' => $user, 'ip' => $ip] + $extra]) . "\n";
    }

    private function writeLogs(): LogReader
    {
        $d = $this->tmp . '/logs';
        file_put_contents("$d/audit.log.2.gz", gzencode(
            self::line('mfa_ok', 'old', '10.0.0.9', '2026-11-20T10:00:00+00:00')                 // before the period
            . self::line('mfa_ok', 'ivanenko', '198.51.100.7', '2026-11-30T09:00:00+00:00')
            . self::line('login_fail', 'ivanenko', '198.51.100.7', '2026-11-30T08:59:00+00:00', ['reason' => 'bad_credentials'])
        ));
        file_put_contents("$d/audit.log.1",
            self::line('login_fail', 'petrenko', '203.0.113.5', '2026-12-01T07:00:00+00:00', ['reason' => 'bad_credentials'])
            . self::line('login_fail', 'petrenko', '203.0.113.5', '2026-12-01T07:01:00+00:00', ['reason' => 'bad_credentials'])
            . self::line('lockout', 'petrenko', '203.0.113.5', '2026-12-01T07:02:00+00:00', ['key' => 'user', 'stage' => 'login'])
            . self::line('mfa_fail', 'Ivanenko', '198.51.100.7', '2026-12-01T09:00:00+00:00')
            . self::line('mfa_ok', 'IVANENKO', '198.51.100.8', '2026-12-01T09:01:00+00:00')
            . "not json\n"
            . self::line('enroll_ok', 'sydorenko', '192.0.2.4', '2026-12-01T10:00:00+00:00')
            . self::line('mfa_ok', 'sydorenko', '192.0.2.4', '2026-12-01T10:01:00+00:00')
            . self::line('admin_login_ok', 'admin', '10.0.0.2', '2026-12-01T11:00:00+00:00')
            . self::line('admin_login_fail', 'admin', '10.0.0.2', '2026-12-01T11:01:00+00:00'));
        file_put_contents("$d/audit.log",
            self::line('enroll_fail', 'kovalenko', '203.0.113.5', '2026-12-02T08:00:00+00:00', ['reason' => 'bad_code'])
            . self::line('mfa_ok', 'ivanenko', '198.51.100.7', '2026-12-03T00:00:01+00:00'));  // after the period
        touch("$d/audit.log.2.gz", strtotime('2026-11-30 10:00:00'));
        touch("$d/audit.log.1", strtotime('2026-12-01 23:59:00'));
        return new LogReader("$d/audit.log");
    }

    public function testReport(): void
    {
        $r = ActivityReport::build($this->writeLogs(), '2026-11-30', '2026-12-02', '2026-12-05 07:00:00');
        self::assertSame(['success' => 3, 'fail' => 5, 'lockouts' => 1, 'enroll' => 1, 'revoke' => 0, 'admin_ok' => 1, 'admin_fail' => 1,
            'users' => 2, 'fail_users' => 3, 'ips' => 4], $r['totals']);
        self::assertSame('ivanenko', $r['users'][0]['user'], 'logins case-folded, most accesses first');
        self::assertSame(['success' => 2, 'fail' => 2, 'ips' => 2, 'last_success' => '2026-12-01 09:01:00'],
            array_intersect_key($r['users'][0], ['success' => 1, 'fail' => 1, 'ips' => 1, 'last_success' => 1]));
        self::assertSame('203.0.113.5', $r['ips'][0]['ip'], 'most failures first');
        self::assertSame(['fail' => 3, 'lockouts' => 1, 'users' => 2, 'users_list' => 'kovalenko, petrenko'],
            array_intersect_key($r['ips'][0], ['fail' => 1, 'lockouts' => 1, 'users' => 1, 'users_list' => 1]));
        self::assertSame(['2026-11-30', '2026-12-01', '2026-12-02'], array_column($r['days'], 'date'));
        self::assertSame([1, 2, 0], array_column($r['days'], 'success'));
        self::assertSame(['label' => 'Вхід: пароль AD або логін', 'reason' => 'невірний логін або пароль', 'count' => 3],
            array_intersect_key($r['failures'][0], ['label' => 1, 'reason' => 1, 'count' => 1]));
        self::assertContains('невірний код', array_column($r['failures'], 'reason'));

        $empty = ActivityReport::build($this->writeLogs(), '2026-10-01', '2026-10-02', '2026-12-05 07:00:00');
        self::assertSame(0, $empty['totals']['success']);
        self::assertSame([], $empty['users']);
    }

    public function testXlsxIsAValidWorkbook(): void
    {
        $r = ActivityReport::build($this->writeLogs(), '2026-11-30', '2026-12-02', '2026-12-05 07:00:00');
        $bytes = ReportExport::xlsx($r);
        self::assertSame("PK\x03\x04", substr($bytes, 0, 4));
        $file = $this->tmp . '/r.xlsx';
        file_put_contents($file, $bytes);
        if (!class_exists(\ZipArchive::class)) {
            self::markTestSkipped('php-zip is not installed');
        }
        $z = new \ZipArchive();
        self::assertTrue($z->open($file) === true);
        self::assertSame(10, $z->numFiles, 'content types, rels, workbook, styles, 5 sheets');
        $wb = (string) $z->getFromName('xl/workbook.xml');
        foreach (['Підсумок', 'Користувачі', 'IP-адреси', 'Невдалі спроби', 'По днях'] as $name) {
            self::assertStringContainsString('name="' . $name . '"', $wb);
        }
        $users = (string) $z->getFromName('xl/worksheets/sheet2.xml');
        self::assertStringContainsString('<t xml:space="preserve">ivanenko</t>', $users);
        self::assertStringContainsString('<pane ySplit="1"', $users);
        self::assertTrue(simplexml_load_string($users) !== false);
        self::assertTrue(simplexml_load_string((string) $z->getFromName('[Content_Types].xml')) !== false);
        $z->close();
        self::assertSame('A', Xlsx::col(0));
        self::assertSame('Z', Xlsx::col(25));
        self::assertSame('AA', Xlsx::col(26));
        self::assertSame('AZ', Xlsx::col(51));
    }

    public function testDigestSchedule(): void
    {
        $at = static fn (string $t): \DateTimeImmutable => new \DateTimeImmutable($t);
        self::assertNull(Digest::latest('off', 7, 1, $at('2026-12-05 08:00')));
        self::assertSame(['anchor' => '2026-12-05', 'from' => '2026-12-04', 'to' => '2026-12-04'], Digest::latest('daily', 7, 1, $at('2026-12-05 07:00')));
        self::assertSame('2026-12-04', Digest::latest('daily', 7, 1, $at('2026-12-05 06:59'))['anchor'], 'before the hour — yesterday’s anchor');
        // 2026-12-07 is a Monday
        self::assertSame(['anchor' => '2026-11-30', 'from' => '2026-11-23', 'to' => '2026-11-29'], Digest::latest('weekly', 7, 1, $at('2026-12-05 08:00')));
        self::assertSame(['anchor' => '2026-12-07', 'from' => '2026-11-30', 'to' => '2026-12-06'], Digest::latest('weekly', 7, 1, $at('2026-12-07 07:30')));
        self::assertSame('2026-11-30', Digest::latest('weekly', 7, 1, $at('2026-12-07 06:00'))['anchor']);
    }

    public function testDigestRun(): void
    {
        $reader = $this->writeLogs();
        $db = Database::inMemory();
        $clock = new FrozenClock((int) strtotime('2026-12-02 07:30:00'));
        (new AdminAuth($db, $clock))->setPassword('m.hlushak@nerc.gov.ua', 'Digest-Pass-2026');
        (new AdminAuth($db, $clock))->setPassword('admin', 'Digest-Pass-2026');
        $sent = [];
        $mk = function (array $cfg) use ($db, $reader, $clock, &$sent): Digest {
            $c = TestConfig::make($cfg + ['SMTP_HOST' => 'mail.company.ua', 'SMTP_FROM' => 'vpn-gw@company.ua', 'DIGEST_HOUR' => '7']);
            return new Digest($c, $db, $reader, new Notifier($c, AuditLogger::null(), function (PHPMailer $m) use (&$sent): void {
                $sent[] = $m;
            }), AuditLogger::null(), $clock);
        };
        self::assertSame('not_due', $mk(['DIGEST_SCHEDULE' => 'off'])->run()['status']);

        $d = $mk(['DIGEST_SCHEDULE' => 'daily', 'DIGEST_RECIPIENTS' => 'security@company.ua, M.Hlushak@nerc.gov.ua']);
        self::assertSame(['m.hlushak@nerc.gov.ua', 'security@company.ua'], $d->recipients(), 'admins’ e-mails + extra, no repeats');
        $r = $d->run();
        self::assertSame('sent', $r['status']);
        self::assertSame(['anchor' => '2026-12-02', 'from' => '2026-12-01', 'to' => '2026-12-01'], $r['period']);
        self::assertCount(2, $sent);
        self::assertSame('VPN-GW: дайджест за 01.12.2026 — входів 2, невдалих 3', $sent[0]->Subject);
        self::assertStringContainsString('Успішних входів у VPN:      2 (користувачів: 2)', $sent[0]->Body);
        self::assertStringContainsString('petrenko', $sent[0]->Body);
        self::assertStringContainsString('203.0.113.5', $sent[0]->Body);
        $att = $sent[0]->getAttachments();
        self::assertCount(1, $att);
        self::assertSame('VPN-GW_звіт_2026-12-01.xlsx', $att[0][2]);
        self::assertSame("PK\x03\x04", substr($att[0][0], 0, 4));
        self::assertSame('2026-12-02', $db->meta(Digest::META_LAST));

        $sent = [];
        self::assertSame('not_due', $d->run()['status'], 'one digest per period');
        self::assertSame([], $sent);
        self::assertSame('sent', $d->run($d->manualPeriod(), 'admin')['status'], '«Надіслати зараз» ignores the mark');

        $db->deleteAdmin('m.hlushak@nerc.gov.ua');
        $db->setMeta(Digest::META_LAST, '', '2026-12-01 00:00:00');
        self::assertSame('no_recipients', $mk(['DIGEST_SCHEDULE' => 'daily'])->run()['status']);
        self::assertSame('2026-12-02', $db->meta(Digest::META_LAST), 'not retried every hour');
        self::assertSame('mail_off', $mk(['DIGEST_SCHEDULE' => 'weekly', 'SMTP_HOST' => '', 'DIGEST_RECIPIENTS' => 'a@b.ua'])->run()['status']);
    }

    public function testDigestSettingsValidation(): void
    {
        foreach ([['DIGEST_SCHEDULE' => 'monthly'], ['DIGEST_HOUR' => '24'], ['DIGEST_WEEKDAY' => '0'], ['DIGEST_RECIPIENTS' => 'a@b.ua, not-mail']] as $bad) {
            try {
                TestConfig::make($bad);
                self::fail(json_encode($bad) ?: '');
            } catch (\VpnGw\ConfigException) {
                self::assertTrue(true);
            }
        }
        TestConfig::make(['DIGEST_SCHEDULE' => 'weekly', 'DIGEST_HOUR' => '0', 'DIGEST_WEEKDAY' => '7', 'DIGEST_RECIPIENTS' => 'a@b.ua; c@d.ua']);
        self::assertTrue(true);
    }
}
