<?php

declare(strict_types=1);

namespace VpnGw\Admin;

/**
 * «Звіти»: user activity for a period, counted from the audit log (all files, .gz too).
 *
 * - a successful access — `mfa_ok` (password and code accepted, the IP goes to MikroTik);
 * - a failed attempt — `login_fail` (AD password), `mfa_fail` (code), `enroll_fail`
 *   (authenticator enrolment), `login_blocked`, `email_otp_limited`;
 * - a lockout — `lockout`.
 *
 * The counts are only as complete as the log: categories turned off in «Налаштування
 * журналів» or LOG_LEVEL=warning (no successful accesses) leave gaps; the page says so.
 *
 * @phpstan-type UserRow array{user: string, success: int, fail: int, lockouts: int, ips: int, last_success: string, last_fail: string}
 * @phpstan-type IpRow array{ip: string, success: int, fail: int, lockouts: int, users: int, users_list: string, last_seen: string}
 * @phpstan-type DayRow array{date: string, success: int, fail: int, lockouts: int, users: int}
 * @phpstan-type FailRow array{event: string, label: string, reason: string, count: int}
 * @phpstan-type Report array{
 *     from: string, to: string, generated: string,
 *     totals: array{success: int, users: int, fail: int, fail_users: int, lockouts: int, ips: int, enroll: int, revoke: int, admin_ok: int, admin_fail: int},
 *     users: list<UserRow>, ips: list<IpRow>, days: list<DayRow>, failures: list<FailRow>
 * }
 */
final class ActivityReport
{
    public const SUCCESS = 'mfa_ok';
    public const FAIL = ['login_fail', 'mfa_fail', 'enroll_fail', 'login_blocked', 'email_otp_limited'];

    /** Names of the failed-attempt events for people. */
    public const FAIL_LABELS = [
        'login_fail' => 'Вхід: пароль AD або логін',
        'mfa_fail' => 'Невірний код автентифікатора',
        'enroll_fail' => 'Реєстрація автентифікатора',
        'login_blocked' => 'Спроба під час блокування',
        'email_otp_limited' => 'Перевищено ліміт кодів на e-mail',
    ];

    /** Readable reasons (context «reason») of login_fail / enroll_fail. */
    private const REASONS = [
        'bad_credentials' => 'невірний логін або пароль',
        'expired' => 'пароль прострочено',
        'not_allowed' => 'не входить до групи VPN або вимкнений',
        'group_not_found' => 'групу VPN не знайдено в AD',
        'ldap_unavailable' => 'AD недоступний',
        'invalid_input' => 'некоректне введення',
        'bad_ip' => 'неприпустима IP-адреса',
        'session_invalid' => 'сесію втрачено',
        'bad_code' => 'невірний код',
        'already_enrolled' => 'автентифікатор уже зареєстровано',
    ];

    /**
     * @param string $from 'Y-m-d' (inclusive), server time zone
     * @param string $to   'Y-m-d' (inclusive)
     * @return Report
     */
    public static function build(LogReader $reader, string $from, string $to, string $generated): array
    {
        $start = $from . ' 00:00:00';
        $end = $to . ' 23:59:59';
        $users = [];
        $ips = [];
        $days = [];
        $fails = [];
        $t = ['success' => 0, 'fail' => 0, 'lockouts' => 0, 'enroll' => 0, 'revoke' => 0, 'admin_ok' => 0, 'admin_fail' => 0];
        $okUsers = [];
        $failUsers = [];
        $allIps = [];
        $since = strtotime($start);
        $reader->scan(static function (string $time, string $event, string $user, string $ip, array $ctx) use (
            $start, $end, &$users, &$ips, &$days, &$fails, &$t, &$okUsers, &$failUsers, &$allIps
        ): void {
            if ($time < $start || $time > $end) {
                return;
            }
            $kind = match (true) {
                $event === self::SUCCESS => 'success',
                in_array($event, self::FAIL, true) => 'fail',
                $event === 'lockout' => 'lockouts',
                default => null,
            };
            match ($event) {
                'enroll_ok' => $t['enroll']++,
                'admin_revoke', 'revoke_self' => $t['revoke']++,
                'admin_login_ok' => $t['admin_ok']++,
                'admin_login_fail', 'admin_login_blocked' => $t['admin_fail']++,
                default => null,
            };
            if ($kind === null) {
                return;
            }
            $t[$kind]++;
            $user = strtolower($user);
            $date = substr($time, 0, 10);
            $days[$date] ??= ['date' => $date, 'success' => 0, 'fail' => 0, 'lockouts' => 0, 'u' => []];
            $days[$date][$kind]++;
            if ($user !== '') {
                $users[$user] ??= ['user' => $user, 'success' => 0, 'fail' => 0, 'lockouts' => 0, 'ip' => [], 'last_success' => '', 'last_fail' => ''];
                $users[$user][$kind]++;
                if ($ip !== '') {
                    $users[$user]['ip'][$ip] = true;
                }
                if ($kind === 'success') {
                    $users[$user]['last_success'] = max($users[$user]['last_success'], $time);
                    $okUsers[$user] = true;
                    $days[$date]['u'][$user] = true;
                } elseif ($kind === 'fail') {
                    $users[$user]['last_fail'] = max($users[$user]['last_fail'], $time);
                    $failUsers[$user] = true;
                }
            }
            if ($ip !== '') {
                $allIps[$ip] = true;
                $ips[$ip] ??= ['ip' => $ip, 'success' => 0, 'fail' => 0, 'lockouts' => 0, 'u' => [], 'last_seen' => ''];
                $ips[$ip][$kind]++;
                $ips[$ip]['last_seen'] = max($ips[$ip]['last_seen'], $time);
                if ($user !== '') {
                    $ips[$ip]['u'][$user] = true;
                }
            }
            if ($kind === 'fail') {
                $reason = is_string($ctx['reason'] ?? null) ? $ctx['reason'] : '';
                $k = $event . "\0" . $reason;
                $fails[$k] ??= ['event' => $event, 'label' => self::FAIL_LABELS[$event] ?? $event,
                    'reason' => $reason === '' ? '' : (self::REASONS[$reason] ?? $reason), 'count' => 0];
                $fails[$k]['count']++;
            }
        }, $since === false ? null : $since);

        $userRows = array_map(static fn (array $u): array => [
            'user' => $u['user'], 'success' => $u['success'], 'fail' => $u['fail'], 'lockouts' => $u['lockouts'],
            'ips' => count($u['ip']), 'last_success' => $u['last_success'], 'last_fail' => $u['last_fail'],
        ], array_values($users));
        usort($userRows, static fn (array $a, array $b): int => [$b['success'], $b['fail'], $a['user']] <=> [$a['success'], $a['fail'], $b['user']]);

        $ipRows = array_map(static function (array $r): array {
            $list = array_keys($r['u']);
            sort($list);
            return ['ip' => $r['ip'], 'success' => $r['success'], 'fail' => $r['fail'], 'lockouts' => $r['lockouts'],
                'users' => count($list), 'users_list' => implode(', ', array_slice($list, 0, 10)) . (count($list) > 10 ? ', …' : ''),
                'last_seen' => $r['last_seen']];
        }, array_values($ips));
        usort($ipRows, static fn (array $a, array $b): int => [$b['fail'] + $b['lockouts'], $b['success'], $a['ip']] <=> [$a['fail'] + $a['lockouts'], $a['success'], $b['ip']]);

        ksort($days);
        $dayRows = array_map(static fn (array $d): array => [
            'date' => $d['date'], 'success' => $d['success'], 'fail' => $d['fail'], 'lockouts' => $d['lockouts'], 'users' => count($d['u']),
        ], array_values($days));

        $failRows = array_values($fails);
        usort($failRows, static fn (array $a, array $b): int => [$b['count'], $a['label']] <=> [$a['count'], $b['label']]);

        return [
            'from' => $from, 'to' => $to, 'generated' => $generated,
            'totals' => $t + ['users' => count($okUsers), 'fail_users' => count($failUsers), 'ips' => count($allIps)],
            'users' => $userRows, 'ips' => $ipRows, 'days' => $dayRows, 'failures' => $failRows,
        ];
    }
}
