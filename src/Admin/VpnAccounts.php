<?php

declare(strict_types=1);

namespace VpnGw\Admin;

/**
 * Matches registered authenticators (AD logins) with PPP → Secret names.
 *
 * - exact:   the same name, case ignored (ivanenko = Ivanenko);
 * - similar: the same after dropping a domain (DOMAIN\user, user@domain) and the characters
 *            . _ - and spaces (o.ivanenko = oivanenko);
 * - translit: the same after folding Ukrainian transliteration variants (г: g/h, х: kh/h,
 *            й/і/и: y/i/j, я/ю/є: ya/ia/ja…, ц/ч: ts/ch/c, щ: shch/sch, doubled consonants):
 *            mglushak = mhlushak, hryhorenko = grigorenko;
 * - partial: one contains the other, both at least 4 characters (ivanenko ⊂ ivanenko2);
 * - close:   one letter differs (added, removed or replaced), both at least 5 characters.
 *
 * @phpstan-import-type Secret from \VpnGw\RouterOs\VpnCredentials
 * @phpstan-type Match array{secret: Secret, router: string, kind: 'exact'|'similar'|'translit'|'partial'|'close'}
 */
final class VpnAccounts
{
    public static function normalize(string $name): string
    {
        $n = strtolower($name);
        if (str_contains($n, '\\')) {
            $n = substr($n, (int) strrpos($n, '\\') + 1);
        }
        if (str_contains($n, '@')) {
            $n = substr($n, 0, (int) strpos($n, '@'));
        }
        return (string) preg_replace('/[._\s-]+/', '', $n);
    }

    /** Folds transliteration variants of Ukrainian names onto one spelling (after normalize()). */
    public static function fold(string $n): string
    {
        $n = strtr($n, [
            'shch' => 'sc', 'sch' => 'sc', 'kh' => 'h', 'gh' => 'h', 'zh' => 'z',
            'tch' => 'c', 'tsch' => 'c', 'ts' => 'c', 'tz' => 'c', 'cz' => 'c', 'ch' => 'c',
            'yu' => 'u', 'iu' => 'u', 'ju' => 'u', 'ya' => 'a', 'ia' => 'a', 'ja' => 'a',
            'ye' => 'e', 'ie' => 'e', 'je' => 'e', 'yi' => 'i', 'ji' => 'i', 'ck' => 'k', 'w' => 'v',
        ]);
        $n = strtr($n, ['g' => 'h', 'y' => 'i', 'j' => 'i', 'q' => 'k']);
        return (string) preg_replace('/([b-df-hj-np-tv-z])\1+/', '$1', $n); // doubled consonants: hanna = hana
    }

    /** @return 'exact'|'similar'|'translit'|'partial'|'close'|null */
    public static function kind(string $user, string $secret): ?string
    {
        if (strcasecmp($user, $secret) === 0) {
            return 'exact';
        }
        $u = self::normalize($user);
        $s = self::normalize($secret);
        if ($u === '' || $s === '') {
            return null;
        }
        if ($u === $s) {
            return 'similar';
        }
        $fu = self::fold($u);
        $fs = self::fold($s);
        if ($fu === $fs) {
            return 'translit';
        }
        if (strlen($u) >= 4 && strlen($s) >= 4 && (str_contains($fu, $fs) || str_contains($fs, $fu))) {
            return 'partial';
        }
        if (strlen($u) >= 5 && strlen($s) >= 5 && levenshtein($u, $s) <= 1) {
            return 'close';
        }
        return null;
    }

    /**
     * @param list<string> $users registered authenticators
     * @param array<string, list<Secret>> $secrets router => PPP secrets
     * @return array{users: array<string, list<Match>>, unmatched: list<array{secret: Secret, router: string}>}
     *         users: every user (an empty list — no PPP account found), best matches first
     */
    public static function match(array $users, array $secrets): array
    {
        $order = ['exact' => 0, 'similar' => 1, 'translit' => 2, 'partial' => 3, 'close' => 4];
        $byUser = array_fill_keys($users, []);
        $used = [];
        foreach ($secrets as $router => $list) {
            foreach ($list as $i => $s) {
                foreach ($users as $u) {
                    $k = self::kind($u, $s['name']);
                    if ($k !== null) {
                        $byUser[$u][] = ['secret' => $s, 'router' => (string) $router, 'kind' => $k];
                        $used[$router . "\0" . $i] = true;
                    }
                }
            }
        }
        foreach ($byUser as $u => $list) {
            usort($list, static fn (array $a, array $b): int => [$order[$a['kind']], $a['router'], $a['secret']['name']] <=> [$order[$b['kind']], $b['router'], $b['secret']['name']]);
            $byUser[$u] = $list;
        }
        $unmatched = [];
        foreach ($secrets as $router => $list) {
            foreach ($list as $i => $s) {
                if (!isset($used[$router . "\0" . $i])) {
                    $unmatched[] = ['secret' => $s, 'router' => (string) $router];
                }
            }
        }
        return ['users' => $byUser, 'unmatched' => $unmatched];
    }
}
