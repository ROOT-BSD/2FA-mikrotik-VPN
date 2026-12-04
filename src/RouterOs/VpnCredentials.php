<?php

declare(strict_types=1);

namespace VpnGw\RouterOs;

/**
 * PPP → Secret accounts and the L2TP server's IPsec pre-shared key, as read from a router
 * for the panel page «Облікові записи VPN». Read on request only, never stored or logged.
 *
 * A password is null when the router did not give it: the portal's MikroTik user lacks the
 * "sensitive" policy.
 *
 * @phpstan-type Secret array{name: string, password: ?string, profile: string, service: string, disabled: bool}
 * @phpstan-type L2tp array{enabled: bool, useIpsec: string, secret: ?string, auth: string}
 * @phpstan-type Creds array{secrets: list<Secret>, l2tp: L2tp|null}
 */
final class VpnCredentials
{
    /**
     * Rows of /ppp/secret (API or REST: name, password, profile, service, disabled).
     *
     * @param array<int|string, mixed> $rows
     * @return list<Secret>
     */
    public static function secrets(array $rows): array
    {
        $out = [];
        foreach ($rows as $key => $row) {
            if (!is_int($key) || !is_array($row) || !is_string($row['name'] ?? null) || $row['name'] === '') {
                continue;
            }
            $out[] = [
                'name' => $row['name'],
                'password' => is_string($row['password'] ?? null) ? $row['password'] : null,
                'profile' => is_string($row['profile'] ?? null) ? $row['profile'] : '',
                'service' => is_string($row['service'] ?? null) ? $row['service'] : '',
                'disabled' => self::bool($row['disabled'] ?? false),
            ];
        }
        usort($out, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        return $out;
    }

    /**
     * /interface/l2tp-server/server (one settings row; REST gives an object, API a list).
     *
     * @param array<int|string, mixed> $row
     * @return L2tp|null
     */
    public static function l2tp(array $row): ?array
    {
        if (isset($row[0]) && is_array($row[0])) {
            $row = $row[0];
        }
        if (!array_key_exists('enabled', $row)) {
            return null;
        }
        $auth = $row['authentication'] ?? '';
        return [
            'enabled' => self::bool($row['enabled']),
            'useIpsec' => is_string($row['use-ipsec'] ?? null) ? $row['use-ipsec'] : '',
            'secret' => is_string($row['ipsec-secret'] ?? null) ? $row['ipsec-secret'] : null,
            'auth' => is_string($auth) ? str_replace(';', ',', $auth) : '',
        ];
    }

    /**
     * Fixed RouterOS script for SSH (no values from outside). One field per line with a
     * prefix; a value that cannot be read (no "sensitive" policy) is printed as "P?" / "LS?".
     */
    public const SSH_SCRIPT = ':foreach i in=[/ppp secret find] do={'
        . ':put ("N " . [/ppp secret get $i name]); '
        . ':do {:put ("P " . [/ppp secret get $i password])} on-error={:put "P?"}; '
        . ':put ("F " . [/ppp secret get $i profile]); '
        . ':put ("V " . [/ppp secret get $i service]); '
        . ':put ("D " . [/ppp secret get $i disabled]); '
        . ':put "X"}; '
        . ':do {:put ("LE " . [/interface l2tp-server server get enabled]); '
        . ':put ("LI " . [/interface l2tp-server server get use-ipsec]); '
        . ':do {:put ("LS " . [/interface l2tp-server server get ipsec-secret])} on-error={:put "LS?"}; '
        . ':put ("LA " . [:tostr [/interface l2tp-server server get authentication]])} on-error={}; '
        . ':put "END"';

    private const SECRET_FIELDS = ['N' => 'name', 'P' => 'password', 'F' => 'profile', 'V' => 'service', 'D' => 'disabled'];
    private const L2TP_FIELDS = ['LE' => 'enabled', 'LI' => 'use-ipsec', 'LS' => 'ipsec-secret', 'LA' => 'authentication'];

    /**
     * Parses SSH_SCRIPT output. Values keep their spaces (only the line's "\r" is cut).
     *
     * @return Creds|null null — no END marker (the script did not run through)
     */
    public static function parseSsh(string $out): ?array
    {
        $rows = [];
        $cur = [];
        $l2tp = [];
        $end = false;
        foreach (preg_split('/\n/', $out) ?: [] as $line) {
            $line = rtrim($line, "\r");
            if ($line === 'END') {
                $end = true;
            } elseif ($line === 'X') {
                $rows[] = $cur;
                $cur = [];
            } elseif ($line === 'P?') {
                $cur['password'] = null;
            } elseif ($line === 'LS?') {
                $l2tp['ipsec-secret'] = null;
            } elseif (preg_match('/^(N|P|F|V|D) (.*)$/s', $line, $m) === 1) {
                $cur[self::SECRET_FIELDS[$m[1]]] = $m[2];
            } elseif (preg_match('/^(LE|LI|LS|LA) (.*)$/s', $line, $m) === 1) {
                $l2tp[self::L2TP_FIELDS[$m[1]]] = $m[2];
            }
        }
        if (!$end) {
            return null;
        }
        return ['secrets' => self::secrets($rows), 'l2tp' => self::l2tp($l2tp)];
    }

    private static function bool(mixed $v): bool
    {
        return $v === true || (is_string($v) && in_array(strtolower($v), ['true', 'yes'], true));
    }
}
