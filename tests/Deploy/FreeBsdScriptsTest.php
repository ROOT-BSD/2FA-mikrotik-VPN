<?php

declare(strict_types=1);

namespace VpnGw\Tests\Deploy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VpnGw\RouterOs\AccessGranter;
use VpnGw\RouterOs\RouterOsException;
use VpnGw\RouterOs\SshClient;
use VpnGw\RouterOs\SshSession;

/**
 * 1.2.0: deploy/freebsd/vpngw-ssh + vpngw-fw answer the real SshClient like a MikroTik.
 * ipfw, pfctl, nft, kldstat, sudo, lockf and logger are replaced with stubs; the table is a file.
 * 1.3.0: also nftables (Linux); deploy/linux holds the same two scripts.
 */
final class FreeBsdScriptsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !is_executable('/bin/sh')) {
            self::markTestSkipped('needs /bin/sh');
        }
        $this->dir = sys_get_temp_dir() . '/vpngw-fbsd-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/bin', 0700, true);
        mkdir($this->dir . '/state', 0700);
        $d = $this->dir;
        $stubs = [
            'lockf' => "#!/bin/sh\nshift 4; exec \"\$@\"\n",
            'sudo' => "#!/bin/sh\n[ \"\$1\" = -n ] && shift; exec \"\$@\"\n",
            'kldstat' => "#!/bin/sh\n[ \"\$3\" = \"\$FAKEFW\" ]\n",
            'logger' => "#!/bin/sh\ntrue\n",
            'ipfw' => "#!/bin/sh\nDB=$d/table; touch \$DB; [ \"\$1\" = -q ] && shift\n"
                . "case \"\$3\" in add) grep -q \"^\$4/32 \" \$DB && exit 71; echo \"\$4/32 0\" >> \$DB;; "
                . "delete) grep -v \"^\$4/32 \" \$DB > \$DB.n; mv \$DB.n \$DB;; "
                . "list) echo '--- table(vpngw), set(0) ---'; cat \$DB;; esac\n",
            'pfctl' => "#!/bin/sh\nDB=$d/table; touch \$DB; [ \"\$1\" = -q ] && shift\n"
                . "case \"\$1\" in -s) echo 'Status: Enabled for 0 days';; -k) echo \"\$2\" >> $d/killed;; "
                . "-t) case \"\$4\" in add) grep -qx \"\$5\" \$DB || echo \"\$5\" >> \$DB;; "
                . "delete) grep -vx \"\$5\" \$DB > \$DB.n; mv \$DB.n \$DB;; show) sed 's/^/   /' \$DB;; esac;; esac\n",
            // nft list set inet vpngw allowed | add element inet vpngw allowed "{ IP }" | delete element …
            'nft' => "#!/bin/sh\nDB=$d/table; touch \$DB\n"
                . "case \"\$1 \$2\" in 'list set') printf 'table inet vpngw {\\n\\tset allowed {\\n\\t\\ttype ipv4_addr\\n'; "
                . "[ -s \$DB ] && printf '\\t\\telements = { %s }\\n' \"\$(paste -sd, \$DB | sed 's/,/, /g')\"; printf '\\t}\\n}\\n';; "
                . "'add element') ip=\$(echo \"\$6\" | tr -d '{} '); grep -qx \"\$ip\" \$DB || echo \"\$ip\" >> \$DB;; "
                . "'delete element') ip=\$(echo \"\$6\" | tr -d '{} '); grep -vx \"\$ip\" \$DB > \$DB.n; mv \$DB.n \$DB; echo \"\$ip\" >> $d/killed;; esac\n",
        ];
        foreach ($stubs as $name => $body) {
            file_put_contents("$d/bin/$name", $body);
            chmod("$d/bin/$name", 0755);
        }
        $src = dirname(__DIR__, 2) . '/deploy/freebsd';
        $ssh = (string) file_get_contents("$src/vpngw-ssh");
        $ssh = (string) preg_replace('/^STATE=.*$/m', "STATE=$d/state", $ssh);
        $ssh = (string) preg_replace('/^HELPER=.*$/m', "HELPER=\"$d/bin/sudo -n $d/fw\"", $ssh);
        $ssh = (string) preg_replace('/^PATH=.*$/m', "PATH=$d/bin:/bin:/usr/bin", $ssh);
        $fw = (string) preg_replace('/^PATH=.*$/m', "PATH=$d/bin:/bin:/usr/bin:/sbin", (string) file_get_contents("$src/vpngw-fw"));
        $fw = (string) preg_replace('/^FW=.*$/m', 'FW=$FAKEFW', $fw);   // the host OS must not decide in the test
        file_put_contents("$d/ssh", $ssh);
        file_put_contents("$d/fw", $fw);
        chmod("$d/ssh", 0755);
        chmod("$d/fw", 0755);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir) && is_dir($this->dir)) {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    /** @return array<string, array{string}> */
    public static function firewalls(): array
    {
        return ['ipfw' => ['ipfw'], 'pf' => ['pf'], 'nft' => ['nft']];
    }

    private function sh(string $fw, string $command, string $arg = ''): string
    {
        $env = 'FAKEFW=' . escapeshellarg($fw) . ' SSH_ORIGINAL_COMMAND=' . escapeshellarg($command);
        exec("$env {$this->dir}/ssh " . ($arg === '' ? '' : escapeshellarg($arg)) . ' 2>&1', $out);
        return implode("\n", $out) . "\n";
    }

    private function client(string $fw): SshClient
    {
        $session = new class ($this, $fw) implements SshSession {
            public function __construct(private readonly FreeBsdScriptsTest $t, private readonly string $fw)
            {
            }

            public function hostKeyFingerprint(): string
            {
                return 'SHA256:test';
            }

            public function login(string $user, string $password, string $privateKey, string $keyPassphrase): bool
            {
                return true;
            }

            public function exec(string $command): string
            {
                return $this->t->exec($this->fw, $command);
            }

            public function disconnect(): void
            {
            }
        };
        return new SshClient('freebsd', static fn (): SshSession => $session, 'vpngw', 'pw', '', '', 'SHA256:test');
    }

    /** @internal for the session above */
    public function exec(string $fw, string $command): string
    {
        return $this->sh($fw, $command);
    }

    /** @return list<string> */
    private function table(): array
    {
        $raw = is_file("{$this->dir}/table") ? (string) file_get_contents("{$this->dir}/table") : '';
        return array_values(array_filter(array_map(static fn (string $l): string => explode('/', trim($l))[0], explode("\n", $raw))));
    }

    #[DataProvider('firewalls')]
    public function testGrantRefreshRevoke(string $fw): void
    {
        $c = $this->client($fw);
        $comment = AccessGranter::comment('o.hnatiuk');
        self::assertNull($c->findEntry('vpngw', '203.0.113.5'));

        $c->addEntry('vpngw', '203.0.113.5', '10:00:00', $comment);
        $id = $c->findEntry('vpngw', '203.0.113.5');
        self::assertSame('*CB007105', $id, 'id = IP in hex');
        self::assertSame(['203.0.113.5'], $this->table());
        self::assertNull($c->findEntry('other', '203.0.113.5'), 'another list');

        $c->updateEntry($id, '08:09:09', $comment);   // 08/09 must not be read as octal
        $left = (int) explode(' ', trim((string) file_get_contents("{$this->dir}/state/203.0.113.5")))[0] - time();
        self::assertEqualsWithDelta(8 * 3600 + 9 * 60 + 9, $left, 5);

        $c->dropSessions('o.hnatiuk', '203.0.113.5');
        $c->removeEntry($id);
        self::assertNull($c->findEntry('vpngw', '203.0.113.5'));
        self::assertSame([], $this->table());
        if ($fw !== 'ipfw') {
            self::assertStringContainsString('203.0.113.5', (string) file_get_contents("{$this->dir}/killed"), 'pf states killed / nft element deleted');
        }

        $this->expectException(RouterOsException::class);
        $c->removeEntry($id);
    }

    #[DataProvider('firewalls')]
    public function testPanelCheckAndVpnAccounts(string $fw): void
    {
        $c = $this->client($fw);
        $c->addEntry('vpngw', '198.51.100.9', '01:00:00', 'User: a via VPN-2FA');
        self::assertSame(['vpngw' => ['entries' => 1, 'rules' => 1]], $c->addressLists());
        self::assertSame(['secrets' => [], 'l2tp' => null], $c->vpnCredentials());
    }

    #[DataProvider('firewalls')]
    public function testExpireAndResync(string $fw): void
    {
        $c = $this->client($fw);
        $c->addEntry('vpngw', '192.0.2.10', '01:00:00', 'User: a via VPN-2FA');
        $c->addEntry('vpngw', '192.0.2.11', '00:00:01', 'User: b via VPN-2FA');
        file_put_contents("{$this->dir}/table", $fw === 'ipfw' ? "9.9.9.9/32 0\n" : "9.9.9.9\n");  // after reboot + foreign
        sleep(2);
        $this->sh($fw, '', 'expire');
        self::assertSame(['192.0.2.10'], $this->table());
        self::assertFileDoesNotExist("{$this->dir}/state/192.0.2.11");
    }

    public function testLinuxCopiesAreIdentical(): void
    {
        $root = dirname(__DIR__, 2) . '/deploy';
        foreach (['vpngw-ssh', 'vpngw-fw'] as $f) {
            self::assertSame(file_get_contents("$root/freebsd/$f"), file_get_contents("$root/linux/$f"), "deploy/linux/$f = deploy/freebsd/$f");
        }
    }

    public function testRefusesEverythingElse(): void
    {
        foreach ([
            '',
            '/system reboot',
            '/ip firewall address-list add list="vpngw" address="1.2.3.4;id" timeout=01:00:00 comment="x"',
            '/ip firewall address-list add list="vpngw" address="1.2.3.4" timeout=01:00:00 comment="$(id)"',
            '/ip firewall address-list remove *1;id',
        ] as $cmd) {
            self::assertNotSame('', trim($this->sh('ipfw', $cmd)), $cmd);
        }
        self::assertSame([], $this->table());
    }
}
