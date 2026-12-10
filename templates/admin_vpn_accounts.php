<?php
/**
 * @var callable(mixed): string $e
 * @var callable(mixed, bool=): string $dt
 * @var string $base
 * @var string $csrf
 * @var bool $loaded
 * @var array<string, list<array{secret: array{name: string, password: ?string, profile: string, service: string, disabled: bool}, router: string, kind: string}>> $users
 * @var array<string, array{enabled: bool, useIpsec: string, secret: ?string, auth: string}|null> $l2tp
 * @var list<array{name: string, ok: bool, message: string}> $errors
 * @var array<string, string> $emails
 * @var list<string> $routers
 */
$secret = static function (?string $v) use ($e): string {
    if ($v === null) {
        return '<span class="text-muted small" title="У користувача порталу на MikroTik немає політики sensitive">недоступно</span>';
    }
    if ($v === '') {
        return '<span class="text-muted small">порожній</span>';
    }
    return '<details class="secret"><summary>показати</summary><code class="user-select-all">' . $e($v) . '</code></details>';
};
$kinds = [
    'exact' => '<span class="badge bg-success">точний</span>',
    'similar' => '<span class="badge bg-warning text-dark">схожий</span>',
    'translit' => '<span class="badge bg-warning text-dark">транслітерація</span>',
    'partial' => '<span class="badge bg-light text-dark border">частковий</span>',
    'close' => '<span class="badge bg-light text-dark border">1 літера</span>',
];
$state = static fn (bool $disabled): string => $disabled ? '<span class="badge bg-secondary">вимкнено</span>' : '<span class="text-success">увімкнено</span>';
?>
<h3 class="mb-2">Облікові записи VPN</h3>
<p class="text-muted">Зареєстровані автентифікатори поруч з обліковими записами <strong>PPP → Secret</strong> маршрутизаторів MikroTik (ім’я, профіль, пароль) і загальним ключем IPsec з <strong>L2TP Server</strong>. Дані читаються з активних маршрутизаторів лише на ваш запит, ніде не зберігаються і не записуються в журнал (у журнал — лише факт перегляду, подія <code>admin_ppp_view</code>). Паролі приховано — «показати» біля кожного.</p>

<form method="post" action="<?= $e($base) ?>/admin/vpn-accounts" class="mb-4">
    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
    <button type="submit" class="btn btn-primary btn-sm"><?= $loaded ? 'Оновити з MikroTik' : 'Отримати з MikroTik' ?></button>
    <span class="small text-muted ms-2">Потрібна політика <code>sensitive</code> у користувача порталу на MikroTik — інакше паролі й ключ будуть «недоступно».</span>
</form>

<?php if ($loaded): ?>
<?php foreach ($errors as $err): ?>
<div class="alert alert-danger py-2"><strong><?= $e($err['name']) ?>:</strong> <?= $e($err['message']) ?></div>
<?php endforeach ?>

<h5>L2TP Server — загальний ключ</h5>
<?php if ($l2tp === []): ?>
<p class="text-muted">Жоден маршрутизатор не відповів.</p>
<?php else: ?>
<div class="table-responsive mb-4">
    <table class="table table-bordered table-sm bg-white align-middle l2tp">
        <thead><tr><th>Маршрутизатор</th><th>L2TP сервер</th><th>Use IPsec</th><th>Автентифікація</th><th>IPsec Secret (загальний ключ)</th></tr></thead>
        <tbody>
<?php foreach ($l2tp as $router => $s): ?>
            <tr>
                <td class="fw-semibold"><?= $e($router) ?></td>
<?php if ($s === null): ?>
                <td colspan="4" class="text-muted">налаштування L2TP Server не прочитано</td>
<?php else: ?>
                <td><?= $s['enabled'] ? '<span class="text-success">увімкнено</span>' : '<span class="badge bg-secondary">вимкнено</span>' ?></td>
                <td><?= $e($s['useIpsec'] !== '' ? $s['useIpsec'] : '—') ?></td>
                <td><?= $e($s['auth'] !== '' ? $s['auth'] : '—') ?></td>
                <td><?= $secret($s['secret']) ?></td>
<?php endif ?>
            </tr>
<?php endforeach ?>
        </tbody>
    </table>
</div>
<?php endif ?>

<?php
$total = count($users);
$withExact = count(array_filter($users, static fn ($l) => $l !== [] && $l[0]['kind'] === 'exact'));
$without = count(array_filter($users, static fn ($l) => $l === []));
?>
<h5>Користувачі з автентифікатором</h5>
<p class="small text-muted mb-2">Усього <?= $e($total) ?>: точний збіг імені — <?= $e($withExact) ?>, лише неточний збіг — <?= $e($total - $withExact - $without) ?>, без облікового запису PPP — <?= $e($without) ?>.</p>
<?php if ($users === []): ?>
<p class="text-muted">Ще ніхто не зареєстрував автентифікатор.</p>
<?php else: ?>
<div class="table-responsive mb-4">
    <table class="table table-bordered table-sm bg-white align-middle vpn-users">
        <thead><tr><th>Користувач (AD)</th><th>E-mail</th><th>PPP Secret</th><th>Збіг</th><th>Маршрутизатор</th><th>Профіль</th><th>Сервіс</th><th>Стан</th><th>Пароль</th></tr></thead>
        <tbody>
<?php foreach ($users as $user => $list): $user = (string) $user; $mail = $emails[$user] ?? ''; ?>
<?php if ($list === []): ?>
            <tr class="table-warning">
                <td class="fw-semibold"><?= $e($user) ?></td>
                <td><?= $mail !== '' ? $e($mail) : '<span class="text-muted">—</span>' ?></td>
                <td colspan="7" class="text-muted">немає в PPP → Secret<?= $routers === [] ? '' : ' (' . $e(implode(', ', $routers)) . ')' ?></td>
            </tr>
<?php else: foreach ($list as $i => $m): $s = $m['secret']; ?>
            <tr<?= $s['disabled'] ? ' class="text-muted"' : '' ?>>
<?php if ($i === 0): ?>
                <td class="fw-semibold" rowspan="<?= $e(count($list)) ?>"><?= $e($user) ?></td>
                <td rowspan="<?= $e(count($list)) ?>"><?= $mail !== '' ? $e($mail) : '<span class="text-muted">—</span>' ?></td>
<?php endif ?>
                <td><code><?= $e($s['name']) ?></code></td>
                <td><?= $kinds[$m['kind']] ?? $e($m['kind']) ?></td>
                <td><?= $e($m['router']) ?></td>
                <td><?= $e($s['profile']) ?></td>
                <td><?= $e($s['service']) ?></td>
                <td><?= $state($s['disabled']) ?></td>
                <td><?= $secret($s['password']) ?></td>
            </tr>
<?php endforeach; endif ?>
<?php endforeach ?>
        </tbody>
    </table>
</div>
<?php endif ?>

<p class="form-text">Збіг імені: <strong>точний</strong> — те саме ім’я без урахування регістру (ivanenko = Ivanenko); <strong>схожий</strong> — однакові після відкидання домену (DOMAIN\user, user@domain) і символів «.», «_», «-» (o.ivanenko = oivanenko); <strong>транслітерація</strong> — однакові з урахуванням різних варіантів транслітерації (г — g/h, х — kh/h, и/і/й — y/i/j, я/ю/є — ya/ia/ja, ц/ч — ts/ch, подвоєні приголосні): ognatiuk = ohnatiuk, grigorenko = hryhorenko; <strong>частковий</strong> — одне ім’я містить інше, обидва від 4 символів (ivanenko ⊂ ivanenko2); <strong>1 літера</strong> — відрізняються однією літерою (пропущена, зайва чи інша), обидва від 5 символів. Усі збіги, крім точного, перевіряйте вручну. Сторінка не кешується браузером; не залишайте її відкритою на чужому комп’ютері.</p>
<?php endif ?>
