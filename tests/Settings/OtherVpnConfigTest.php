<?php

declare(strict_types=1);

namespace VpnGw\Tests\Settings;

use PHPUnit\Framework\TestCase;
use VpnGw\ConfigException;
use VpnGw\RouterOs\RouterOsFactory;
use VpnGw\RouterOs\SshClient;
use VpnGw\Tests\Support\FakeSshSession;
use VpnGw\Tests\Support\TestConfig;

/** 1.3.0: «Інші VPN» — Linux / FreeBSD servers in ROUTERS ("os"). */
final class OtherVpnConfigTest extends TestCase
{
    private const MIXED = '[{"name":"core","host":"10.0.10.1","version":7,"port":8443},'
        . '{"name":"wg","host":"10.0.30.1","port":22,"os":"freebsd","user":"vpngw"},'
        . '{"name":"lx","host":"10.0.40.1","port":2222,"os":"linux","transport":"ssh","user":"vpngw"}]';

    private static function cfg(string $routers = self::MIXED): \VpnGw\Config
    {
        return TestConfig::make(['ROUTERS' => $routers, 'MT_SSH_PASS' => 'Very-Long-Pass-2026', 'MT_SSH_USER' => 'vpngw']);
    }

    public function testServersNeedNoVersionAndAreSsh(): void
    {
        $r = self::cfg()->routers();
        self::assertSame('routeros', $r[0]['os'], 'old entries without "os" are MikroTik');
        self::assertSame(['version' => 7, 'transport' => 'ssh', 'os' => 'freebsd'], array_intersect_key($r[1], ['os' => 1, 'transport' => 1, 'version' => 1]));
        self::assertSame(['port' => 2222, 'transport' => 'ssh', 'os' => 'linux'], array_intersect_key($r[2], ['os' => 1, 'transport' => 1, 'port' => 1]));
    }

    /** @return array<string, array{string}> */
    public static function invalid(): array
    {
        return [
            'unknown os' => ['[{"name":"x","host":"10.0.0.1","port":22,"os":"windows"}]'],
            'server over api' => ['[{"name":"x","host":"10.0.0.1","port":22,"os":"freebsd","transport":"api"}]'],
            'mikrotik still needs version' => ['[{"name":"x","host":"10.0.0.1","port":22,"transport":"ssh"}]'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalid')]
    public function testInvalid(string $routers): void
    {
        $this->expectException(ConfigException::class);
        self::cfg($routers);
    }

    public function testServerLoginNameIsExact(): void
    {
        $s = new FakeSshSession();
        $server = new SshClient('wg', static fn () => $s, 'vpngw', 'pw', '', '', 'SHA256:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA', false, true);
        $server->findEntry('vpngw', '192.0.2.1');
        self::assertSame('vpngw', $s->loginWith[0] ?? null, 'Linux / FreeBSD: no «+cet»');

        $m = new FakeSshSession();
        $mt = new SshClient('core', static fn () => $m, 'vpn_portal', 'pw', '', '', 'SHA256:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA');
        $mt->findEntry('VPN', '192.0.2.1');
        self::assertSame('vpn_portal+cet', $m->loginWith[0] ?? null, 'RouterOS keeps «+cet»');
    }

    public function testFactoryUsesExactLoginOnlyForServers(): void
    {
        $exact = [];
        foreach (RouterOsFactory::fromConfig(self::cfg(), true) as $c) {
            if ($c instanceof SshClient) {
                $exact[$c->name()] = (new \ReflectionProperty($c, 'exactLogin'))->getValue($c);
            }
        }
        self::assertSame(['wg' => true, 'lx' => true], $exact);
    }
}
