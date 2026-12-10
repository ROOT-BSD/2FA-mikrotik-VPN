<?php

declare(strict_types=1);

namespace VpnGw\Tests\RouterOs;

use PHPUnit\Framework\TestCase;
use VpnGw\Admin\VpnAccounts;
use VpnGw\RouterOs\RouterOsException;
use VpnGw\RouterOs\SshClient;
use VpnGw\RouterOs\VpnCredentials;
use VpnGw\Tests\Support\FakeSshSession;

/** 0.11: PPP → Secret and L2TP Server for «Облікові записи VPN». */
final class VpnCredentialsTest extends TestCase
{
    public function testApiAndRestRows(): void
    {
        $rows = [
            ['.id' => '*2', 'name' => 'petrenko', 'password' => 'P2', 'profile' => 'vpn', 'service' => 'l2tp', 'disabled' => 'true'],
            ['.id' => '*1', 'name' => 'Ivanenko', 'password' => ' spaced ', 'profile' => 'vpn', 'service' => 'l2tp', 'disabled' => 'false'],
            ['.id' => '*3', 'name' => 'nopass', 'profile' => 'default', 'service' => 'any', 'disabled' => 'no'],
            ['.id' => '*4', 'password' => 'x'],
            'after' => ['name' => 'x'],
        ];
        self::assertSame([
            ['name' => 'Ivanenko', 'password' => ' spaced ', 'profile' => 'vpn', 'service' => 'l2tp', 'disabled' => false],
            ['name' => 'nopass', 'password' => null, 'profile' => 'default', 'service' => 'any', 'disabled' => false],
            ['name' => 'petrenko', 'password' => 'P2', 'profile' => 'vpn', 'service' => 'l2tp', 'disabled' => true],
        ], VpnCredentials::secrets($rows), 'sorted by name; no password field (no "sensitive" policy) — null');

        $rest = ['enabled' => 'true', 'use-ipsec' => 'required', 'ipsec-secret' => 'Key 1', 'authentication' => 'mschap1,mschap2'];
        self::assertSame(['enabled' => true, 'useIpsec' => 'required', 'secret' => 'Key 1', 'auth' => 'mschap1,mschap2'], VpnCredentials::l2tp($rest));
        self::assertSame(['enabled' => false, 'useIpsec' => 'no', 'secret' => null, 'auth' => 'mschap2'],
            VpnCredentials::l2tp([['enabled' => 'false', 'use-ipsec' => 'no', 'authentication' => 'mschap2']]), 'API: one row in a list');
        self::assertNull(VpnCredentials::l2tp([]));
    }

    public function testSshScriptAndParsing(): void
    {
        $s = new FakeSshSession();
        $c = new SshClient('core', static fn () => $s, 'vpn_portal', 'pw', '', '', 'SHA256:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA');
        $s->answers = ["N ivanenko\r\nP my pass \r\nF vpn\r\nV l2tp\r\nD false\r\nX\r\nN guest\r\nP?\r\nF default\r\nV any\r\nD true\r\nX\r\n"
            . "LE true\r\nLI required\r\nLS Shared Key\r\nLA mschap1;mschap2\r\nEND\r\n"];
        self::assertSame([
            'secrets' => [
                ['name' => 'guest', 'password' => null, 'profile' => 'default', 'service' => 'any', 'disabled' => true],
                ['name' => 'ivanenko', 'password' => 'my pass ', 'profile' => 'vpn', 'service' => 'l2tp', 'disabled' => false],
            ],
            'l2tp' => ['enabled' => true, 'useIpsec' => 'required', 'secret' => 'Shared Key', 'auth' => 'mschap1,mschap2'],
        ], $c->vpnCredentials(), 'trailing spaces of a password are kept');
        self::assertSame([VpnCredentials::SSH_SCRIPT], $s->commands, 'fixed script, no values from outside');

        self::assertSame(['secrets' => [], 'l2tp' => null], VpnCredentials::parseSsh("END\r\n"), 'no secrets, no L2TP menu');
        self::assertNull(VpnCredentials::parseSsh("N a\r\nP secret\r\n"));
    }

    public function testSshErrorDoesNotQuoteOutput(): void
    {
        $s = new FakeSshSession();
        $c = new SshClient('core', static fn () => $s, 'vpn_portal', 'pw', '', '', 'SHA256:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA');
        $s->answers = ["N ivanenko\r\nP TopSecret-123\r\nbad\r\n"];
        try {
            $c->vpnCredentials();
            self::fail('no END marker');
        } catch (RouterOsException $e) {
            self::assertStringNotContainsString('TopSecret', $e->getMessage());
        }
    }

    public function testMatchKinds(): void
    {
        self::assertSame('exact', VpnAccounts::kind('ivanenko', 'Ivanenko'));
        self::assertSame('similar', VpnAccounts::kind('o.ivanenko', 'oivanenko'));
        self::assertSame('similar', VpnAccounts::kind('ivanenko', 'COMPANY\\ivanenko'));
        self::assertSame('similar', VpnAccounts::kind('ivanenko', 'ivanenko@company.ua'));
        self::assertSame('partial', VpnAccounts::kind('ivanenko', 'ivanenko2'));
        self::assertSame('partial', VpnAccounts::kind('ivanenko_o', 'ivanenko'));
        self::assertSame('translit', VpnAccounts::kind('ohnatiuk', 'ognatiuk'), 'г: h / g');
        self::assertSame('translit', VpnAccounts::kind('hryhorenko', 'grigorenko'));
        self::assertSame('translit', VpnAccounts::kind('kharchenko', 'harchenko'));
        self::assertSame('translit', VpnAccounts::kind('yatsenko', 'iatsenko'));
        self::assertSame('translit', VpnAccounts::kind('tkachenko', 'tkatchenko'));
        self::assertSame('translit', VpnAccounts::kind('shchur', 'schur'));
        self::assertSame('translit', VpnAccounts::kind('hanna', 'gana'));
        self::assertSame('translit', VpnAccounts::kind('o.hnatiuk', 'OGnatiuk'));
        self::assertSame('partial', VpnAccounts::kind('ohnatiuk', 'ognatiuk2'));
        self::assertSame('close', VpnAccounts::kind('ivanenko', 'ivanenco'));
        self::assertSame('close', VpnAccounts::kind('petrenko', 'petrnko'), 'a missing letter');
        self::assertNull(VpnAccounts::kind('ivan', 'ivas'), 'too short for one-letter match');
        self::assertNull(VpnAccounts::kind('ohnatiuk', 'shevchenko'));
        self::assertNull(VpnAccounts::kind('ivan', 'petrenko'));
        self::assertNull(VpnAccounts::kind('abc', 'abcd'), 'too short for a partial match');

        $sec = static fn (string $n): array => ['name' => $n, 'password' => 'x', 'profile' => 'vpn', 'service' => 'l2tp', 'disabled' => false];
        $m = VpnAccounts::match(['ivanenko', 'petrenko', 'sydorenko'], [
            'core' => [$sec('ivanenko2'), $sec('Ivanenko'), $sec('guest')],
            'branch' => [$sec('o.petrenko')],
        ]);
        self::assertSame(['Ivanenko', 'ivanenko2'], array_map(static fn ($x) => $x['secret']['name'], $m['users']['ivanenko']), 'best match first');
        self::assertSame(['exact', 'partial'], array_column($m['users']['ivanenko'], 'kind'));
        self::assertSame('branch', $m['users']['petrenko'][0]['router']);
        self::assertSame('partial', $m['users']['petrenko'][0]['kind']);
        self::assertSame([], $m['users']['sydorenko']);
        self::assertSame([['secret' => $sec('guest'), 'router' => 'core']], $m['unmatched']);
    }
}
