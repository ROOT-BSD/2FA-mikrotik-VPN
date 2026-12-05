<?php
/**
 * @var callable(mixed): string $e
 * @var callable(mixed, bool=): string $dt
 * @var string $base
 * @var array{from: string, to: string, generated: string,
 *     totals: array{success: int, users: int, fail: int, fail_users: int, lockouts: int, ips: int, enroll: int, revoke: int, admin_ok: int, admin_fail: int},
 *     users: list<array{user: string, success: int, fail: int, lockouts: int, ips: int, last_success: string, last_fail: string}>,
 *     ips: list<array{ip: string, success: int, fail: int, lockouts: int, users: int, users_list: string, last_seen: string}>,
 *     days: list<array{date: string, success: int, fail: int, lockouts: int, users: int}>,
 *     failures: list<array{event: string, label: string, reason: string, count: int}>} $report
 * @var string $preset
 * @var array<string, array{0: string, 1: string, 2: string}> $presets
 * @var string|null $notice
 * @var list<string> $gaps
 */
$t = $report['totals'];
$d = static fn (string $ymd): string => date('d.m.Y', (int) strtotime($ymd));
$qs = $preset !== '' ? 'preset=' . rawurlencode($preset) : 'from=' . rawurlencode($report['from']) . '&to=' . rawurlencode($report['to']);
$maxDay = max(1, ...array_map(static fn ($x) => $x['success'] + $x['fail'], $report['days'] === [] ? [['success' => 0, 'fail' => 0]] : $report['days']));
$USERS = 50;
$IPS = 30;
?>
<h3 class="mb-2">Звіти</h3>
<p class="text-muted">Входи користувачів у VPN, невдалі спроби, блокування та IP-адреси за період — з журналу аудиту (усі файли, зокрема стиснені). Успішний вхід — пароль AD і код автентифікатора прийнято, адресу додано на MikroTik.</p>

<form method="get" action="<?= $e($base) ?>/admin/reports" class="card p-3 mb-3 shadow-sm report-period">
    <div class="d-flex flex-wrap gap-2 mb-3">
<?php foreach ($presets as $key => [$label]): ?>
        <a href="<?= $e($base) ?>/admin/reports?preset=<?= $e($key) ?>" class="btn btn-sm <?= $preset === $key ? 'btn-primary' : 'btn-outline-primary' ?>"><?= $e($label) ?></a>
<?php endforeach ?>
    </div>
    <div class="row g-2 align-items-end">
        <div class="col-auto"><label for="from" class="form-label small mb-1">Від</label><input type="date" id="from" name="from" value="<?= $e($report['from']) ?>" class="form-control form-control-sm" required></div>
        <div class="col-auto"><label for="to" class="form-label small mb-1">До (включно)</label><input type="date" id="to" name="to" value="<?= $e($report['to']) ?>" class="form-control form-control-sm" required></div>
        <div class="col-auto"><button type="submit" class="btn btn-primary btn-sm">Показати</button></div>
        <div class="col-auto"><a href="<?= $e($base) ?>/admin/reports/xlsx?<?= $e($qs) ?>" class="btn btn-success btn-sm xlsx">Завантажити Excel</a></div>
    </div>
</form>
<?php if ($notice !== null): ?>
<div class="alert alert-warning py-2"><?= $e($notice) ?></div>
<?php endif ?>
<?php foreach ($gaps as $g): ?>
<div class="alert alert-warning py-2 small"><?= $e($g) ?></div>
<?php endforeach ?>

<p class="small text-muted">Період: <strong><?= $e($d($report['from'])) ?><?= $report['from'] === $report['to'] ? '' : ' – ' . $e($d($report['to'])) ?></strong> · сформовано <?= $e($dt($report['generated'])) ?></p>

<div class="row mb-4 report-tiles">
<?php foreach ([
    ['Успішних входів', $t['success'], 'користувачів: ' . $t['users'], 'text-success'],
    ['Невдалих спроб', $t['fail'], 'користувачів: ' . $t['fail_users'], $t['fail'] > 0 ? 'text-danger' : ''],
    ['Блокувань', $t['lockouts'], '', $t['lockouts'] > 0 ? 'text-warning-emphasis' : ''],
    ['Різних IP-адрес', $t['ips'], '', ''],
    ['Нових автентифікаторів', $t['enroll'], 'відключень доступу: ' . $t['revoke'], ''],
    ['Входів до панелі', $t['admin_ok'], 'невдалих: ' . $t['admin_fail'], ''],
] as [$label, $n, $sub, $cls]): ?>
    <div class="col-6 col-md-4 col-xl-2 mb-3"><div class="card text-center p-2 h-100 shadow-sm"><h3 class="mb-0 <?= $e($cls) ?>"><?= $e($n) ?></h3><div class="small text-muted"><?= $e($label) ?></div><?= $sub !== '' ? '<div class="small text-muted">' . $e($sub) . '</div>' : '' ?></div></div>
<?php endforeach ?>
</div>

<h5>По днях</h5>
<?php if ($report['days'] === []): ?>
<p class="text-muted">За період подій немає.</p>
<?php else: ?>
<div class="table-responsive mb-4">
    <table class="table table-bordered table-sm bg-white align-middle report-days">
        <thead><tr><th>Дата</th><th class="text-end">Входів</th><th class="text-end">Користувачів</th><th class="text-end">Невдалих</th><th class="text-end">Блокувань</th><th class="w-50"></th></tr></thead>
        <tbody>
<?php foreach ($report['days'] as $day): ?>
            <tr>
                <td class="text-nowrap"><?= $e($d($day['date'])) ?></td>
                <td class="text-end"><?= $e($day['success']) ?></td>
                <td class="text-end"><?= $e($day['users']) ?></td>
                <td class="text-end<?= $day['fail'] > 0 ? ' text-danger' : '' ?>"><?= $e($day['fail']) ?></td>
                <td class="text-end"><?= $e($day['lockouts']) ?></td>
                <?php $ok = round($day['success'] / $maxDay * 100, 1); $bad = round($day['fail'] / $maxDay * 100, 1); ?>
                <td><svg class="report-bar" width="100%" height="12" aria-hidden="true"><rect x="0" y="1" width="<?= $e($ok) ?>%" height="10" class="ok"/><rect x="<?= $e($ok) ?>%" y="1" width="<?= $e($bad) ?>%" height="10" class="bad"/></svg></td>
            </tr>
<?php endforeach ?>
        </tbody>
    </table>
</div>
<?php endif ?>

<h5>Користувачі</h5>
<?php if ($report['users'] === []): ?>
<p class="text-muted">Немає.</p>
<?php else: ?>
<?php if (count($report['users']) > $USERS): ?><p class="small text-muted mb-2">Показано <?= $e($USERS) ?> з <?= $e(count($report['users'])) ?> — повний перелік у Excel.</p><?php endif ?>
<div class="table-responsive mb-4">
    <table class="table table-bordered table-sm bg-white align-middle report-users">
        <thead><tr><th>Логін</th><th class="text-end">Входів</th><th class="text-end">Невдалих</th><th class="text-end">Блокувань</th><th class="text-end">Різних IP</th><th>Останній вхід</th><th>Остання невдала спроба</th></tr></thead>
        <tbody>
<?php foreach (array_slice($report['users'], 0, $USERS) as $u): ?>
            <tr<?= $u['success'] === 0 ? ' class="table-warning"' : '' ?>>
                <td class="fw-semibold"><?= $e($u['user']) ?></td>
                <td class="text-end"><?= $e($u['success']) ?></td>
                <td class="text-end<?= $u['fail'] > 0 ? ' text-danger' : '' ?>"><?= $e($u['fail']) ?></td>
                <td class="text-end"><?= $e($u['lockouts']) ?></td>
                <td class="text-end"><?= $e($u['ips']) ?></td>
                <td class="text-nowrap"><?= $u['last_success'] !== '' ? $e($dt($u['last_success'])) : '<span class="text-muted">—</span>' ?></td>
                <td class="text-nowrap"><?= $u['last_fail'] !== '' ? $e($dt($u['last_fail'])) : '<span class="text-muted">—</span>' ?></td>
            </tr>
<?php endforeach ?>
        </tbody>
    </table>
</div>
<?php endif ?>

<h5>IP-адреси</h5>
<p class="small text-muted mb-2">Спочатку адреси з найбільшою кількістю невдалих спроб і блокувань.<?= count($report['ips']) > $IPS ? ' Показано ' . $e($IPS) . ' з ' . $e(count($report['ips'])) . ' — повний перелік у Excel.' : '' ?></p>
<?php if ($report['ips'] === []): ?>
<p class="text-muted">Немає.</p>
<?php else: ?>
<div class="table-responsive mb-4">
    <table class="table table-bordered table-sm bg-white align-middle report-ips">
        <thead><tr><th>IP-адреса</th><th class="text-end">Невдалих</th><th class="text-end">Блокувань</th><th class="text-end">Входів</th><th>Логіни</th><th>Остання активність</th></tr></thead>
        <tbody>
<?php foreach (array_slice($report['ips'], 0, $IPS) as $i): ?>
            <tr>
                <td><code><?= $e($i['ip']) ?></code></td>
                <td class="text-end<?= $i['fail'] > 0 ? ' text-danger' : '' ?>"><?= $e($i['fail']) ?></td>
                <td class="text-end"><?= $e($i['lockouts']) ?></td>
                <td class="text-end"><?= $e($i['success']) ?></td>
                <td class="small"><?= $e($i['users_list']) ?><?= $i['users'] > 1 ? ' <span class="badge bg-light text-dark border">' . $e($i['users']) . '</span>' : '' ?></td>
                <td class="text-nowrap"><?= $e($dt($i['last_seen'])) ?></td>
            </tr>
<?php endforeach ?>
        </tbody>
    </table>
</div>
<?php endif ?>

<h5>Невдалі спроби за типами</h5>
<?php if ($report['failures'] === []): ?>
<p class="text-muted">Немає.</p>
<?php else: ?>
<div class="table-responsive mb-4">
    <table class="table table-bordered table-sm bg-white align-middle report-failures form-card-lg">
        <thead><tr><th>Тип</th><th>Причина</th><th class="text-end">Кількість</th></tr></thead>
        <tbody>
<?php foreach ($report['failures'] as $f): ?>
            <tr><td><?= $e($f['label']) ?></td><td><?= $f['reason'] !== '' ? $e($f['reason']) : '<span class="text-muted">—</span>' ?></td><td class="text-end"><?= $e($f['count']) ?></td></tr>
<?php endforeach ?>
        </tbody>
    </table>
</div>
<?php endif ?>
<p class="form-text">Дайджест цих даних можна отримувати поштою щодня або щотижня: «Пошта» → «Дайджест адміністраторам».</p>
