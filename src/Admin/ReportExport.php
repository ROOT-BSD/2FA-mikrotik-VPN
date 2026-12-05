<?php

declare(strict_types=1);

namespace VpnGw\Admin;

/**
 * An ActivityReport as an Excel workbook (for «Звіти» → «Excel» and the digest attachment)
 * and as the plain-text body of the digest e-mail.
 *
 * @phpstan-import-type Report from ActivityReport
 */
final class ReportExport
{
    /** @param Report $r */
    public static function xlsx(array $r): string
    {
        $t = $r['totals'];
        $x = new Xlsx();
        $x->sheet('Підсумок', [
            ['Показник', 'Значення'],
            ['Період', self::d($r['from']) . ' – ' . self::d($r['to'])],
            ['Сформовано', self::dt($r['generated'])],
            ['Успішних входів у VPN', $t['success']],
            ['Користувачів, що входили', $t['users']],
            ['Невдалих спроб', $t['fail']],
            ['Користувачів з невдалими спробами', $t['fail_users']],
            ['Блокувань', $t['lockouts']],
            ['Різних IP-адрес', $t['ips']],
            ['Зареєстровано автентифікаторів', $t['enroll']],
            ['Відключень доступу', $t['revoke']],
            ['Входів до панелі адміністрування', $t['admin_ok']],
            ['Невдалих входів до панелі', $t['admin_fail']],
        ], [40, 28]);
        $x->sheet('Користувачі', array_merge(
            [['Логін', 'Успішних входів', 'Невдалих спроб', 'Блокувань', 'Різних IP', 'Останній вхід', 'Остання невдала спроба']],
            array_map(static fn (array $u): array => [$u['user'], $u['success'], $u['fail'], $u['lockouts'], $u['ips'],
                self::dt($u['last_success']), self::dt($u['last_fail'])], $r['users']),
        ), [26, 16, 16, 12, 11, 20, 22]);
        $x->sheet('IP-адреси', array_merge(
            [['IP-адреса', 'Невдалих спроб', 'Блокувань', 'Успішних входів', 'Користувачів', 'Логіни', 'Остання активність']],
            array_map(static fn (array $i): array => [$i['ip'], $i['fail'], $i['lockouts'], $i['success'], $i['users'], $i['users_list'],
                self::dt($i['last_seen'])], $r['ips']),
        ), [18, 15, 11, 16, 13, 50, 20]);
        $x->sheet('Невдалі спроби', array_merge(
            [['Тип', 'Причина', 'Кількість']],
            array_map(static fn (array $f): array => [$f['label'], $f['reason'], $f['count']], $r['failures']),
        ), [36, 40, 11]);
        $x->sheet('По днях', array_merge(
            [['Дата', 'Успішних входів', 'Користувачів', 'Невдалих спроб', 'Блокувань']],
            array_map(static fn (array $d): array => [self::d($d['date']), $d['success'], $d['users'], $d['fail'], $d['lockouts']], $r['days']),
        ), [12, 16, 13, 15, 11]);
        return $x->bytes();
    }

    /**
     * Plain-text digest: totals, top-10 users, top-10 addresses by failures, failure types.
     *
     * @param Report $r
     * @param array{version: string, lockouts: int, portal: string} $extra
     */
    public static function text(array $r, array $extra): string
    {
        $t = $r['totals'];
        $l = [];
        $l[] = 'Дайджест VPN-GW за ' . ($r['from'] === $r['to'] ? self::d($r['from']) : self::d($r['from']) . ' – ' . self::d($r['to'])) . '.';
        $l[] = '';
        $l[] = 'ПІДСУМОК';
        $l[] = sprintf('  Успішних входів у VPN:      %d (користувачів: %d)', $t['success'], $t['users']);
        $l[] = sprintf('  Невдалих спроб:             %d (користувачів: %d)', $t['fail'], $t['fail_users']);
        $l[] = sprintf('  Блокувань:                  %d', $t['lockouts']);
        $l[] = sprintf('  Різних IP-адрес:            %d', $t['ips']);
        $l[] = sprintf('  Нових автентифікаторів:     %d', $t['enroll']);
        $l[] = sprintf('  Відключень доступу:         %d', $t['revoke']);
        $l[] = sprintf('  Панель: входів %d, невдалих %d', $t['admin_ok'], $t['admin_fail']);
        $l[] = sprintf('  Активних блокувань зараз:   %d', $extra['lockouts']);
        $l[] = '';
        $top = array_slice(array_values(array_filter($r['users'], static fn (array $u): bool => $u['success'] > 0)), 0, 10);
        $l[] = 'НАЙАКТИВНІШІ КОРИСТУВАЧІ (входів / невдалих)';
        foreach ($top as $u) {
            $l[] = sprintf('  %-28s %5d / %d', $u['user'], $u['success'], $u['fail']);
        }
        if ($top === []) {
            $l[] = '  —';
        }
        $l[] = '';
        $failUsers = array_values(array_filter($r['users'], static fn (array $u): bool => $u['fail'] > 0 || $u['lockouts'] > 0));
        usort($failUsers, static fn (array $a, array $b): int => [$b['fail'], $b['lockouts']] <=> [$a['fail'], $a['lockouts']]);
        $l[] = 'НЕВДАЛІ СПРОБИ ЗА ЛОГІНАМИ (спроб / блокувань)';
        foreach (array_slice($failUsers, 0, 10) as $u) {
            $l[] = sprintf('  %-28s %5d / %d', $u['user'], $u['fail'], $u['lockouts']);
        }
        if ($failUsers === []) {
            $l[] = '  —';
        }
        $l[] = '';
        $badIps = array_values(array_filter($r['ips'], static fn (array $i): bool => $i['fail'] > 0 || $i['lockouts'] > 0));
        $l[] = 'IP-АДРЕСИ З НАЙБІЛЬШОЮ КІЛЬКІСТЮ НЕВДАЛИХ СПРОБ (спроб / блокувань / логінів)';
        foreach (array_slice($badIps, 0, 10) as $i) {
            $l[] = sprintf('  %-28s %5d / %d / %d', $i['ip'], $i['fail'], $i['lockouts'], $i['users']);
        }
        if ($badIps === []) {
            $l[] = '  —';
        }
        $l[] = '';
        $l[] = 'ТИПИ НЕВДАЛИХ СПРОБ';
        foreach ($r['failures'] as $f) {
            $l[] = sprintf('  %5d  %s%s', $f['count'], $f['label'], $f['reason'] !== '' ? ' — ' . $f['reason'] : '');
        }
        if ($r['failures'] === []) {
            $l[] = '  —';
        }
        $l[] = '';
        $l[] = 'Повний звіт — у вкладенні (Excel) і в панелі: «Журнали» → «Звіти»' . ($extra['portal'] !== '' ? ' (' . $extra['portal'] . ')' : '') . '.';
        $l[] = 'VPN-GW ' . $extra['version'] . '. Лист надіслано автоматично; розклад — «Пошта» → «Дайджест».';
        return implode("\n", $l) . "\n";
    }

    private static function d(string $ymd): string
    {
        $ts = strtotime($ymd);
        return $ts === false ? $ymd : date('d.m.Y', $ts);
    }

    private static function dt(string $v): string
    {
        if ($v === '') {
            return '';
        }
        $ts = strtotime($v);
        return $ts === false ? $v : date('d.m.Y H:i:s', $ts);
    }
}
