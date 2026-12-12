<?php
/**
 * «Підключення» → «Інші VPN» (/admin/other-vpn): Linux / FreeBSD servers that the portal reaches
 * over SSH (deploy/freebsd, deploy/linux). Same cards and table as for MikroTik; «Відключити»,
 * «Включити», «Видалити» go through the MikroTik settings form actions.
 *
 * @var callable(mixed): string $e
 * @var string $base
 * @var string $csrf
 * @var list<array{name: string, host: string, version: int, port: int, transport: string, user: string, list: string, disabled: bool, os: string}> $routers
 * @var array<string, string> $hostKeys
 * @var list<string> $ownPasswords
 * @var string $defList
 * @var list<array{name: string, ok: bool, message: string}>|null $results
 */
$results ??= null;
$osLabel = ['linux' => 'Linux', 'freebsd' => 'FreeBSD'];
$servers = array_values(array_filter($routers, static fn (array $r): bool => $r['os'] !== 'routeros'));
$activeCount = count(array_filter($routers, static fn (array $r): bool => !$r['disabled']));
$settingsAction = $base . '/admin/settings/mikrotik';
?>
<h3 class="mb-2">Інші VPN</h3>
<p class="text-muted">Сервери Linux і FreeBSD з власним VPN (наприклад, WireGuard), до яких портал підключається по SSH. Після входу з 2FA портал додає IP користувача в таблицю firewall сервера (ipfw / pf / nftables) на той самий час, що й на MikroTik. На сервері мають бути встановлені скрипти з <code>deploy/freebsd/</code> (<code>install-freebsd.sh</code>) або <code>deploy/linux/</code> (<code>install-linux.sh</code>); порядок — <code>OTHER_VPN_GUIDE.md</code>.</p>
<div class="alert alert-info py-2 small">Доступ із сервера порталу до сервера за IP (порт SSH) має бути відкритий за замовчуванням: скрипти встановлення його не налаштовують. На сервері порталу адреса сервера має бути в <code>define ROUTERS</code> (<code>/etc/nftables.conf</code>).</div>
<?php if ($results !== null): ?>
    <div class="card mb-4">
        <div class="card-header">Результат перевірки</div>
        <ul class="list-group list-group-flush checks">
<?php foreach ($results as $r): ?>
            <li class="list-group-item <?= $r['ok'] ? 'ok list-group-item-success' : 'fail list-group-item-danger' ?>"><strong><?= $e($r['name']) ?>:</strong> <?= $e($r['message']) ?></li>
<?php endforeach ?>
<?php if ($results === []): ?>
            <li class="list-group-item fail list-group-item-danger">Немає активних серверів для перевірки.</li>
<?php endif ?>
        </ul>
    </div>
<?php endif ?>

<div class="row g-3 router-cards mb-4">
<?php foreach ($servers as $r): $rn = $r['name']; $off = $r['disabled']; ?>
    <div class="col-md-6 col-xl-4">
        <div class="card h-100 router-card <?= $off ? 'router-off' : 'router-on' ?>">
            <div class="card-header d-flex justify-content-between align-items-center gap-2">
                <span class="fw-semibold"><?= $e($rn) ?></span>
                <span>
<?php if (!$off): ?>
                <?= isset($hostKeys[$rn]) ? '<span class="badge bg-success">ключ підтверджено</span>' : '<span class="badge bg-warning text-dark">ключ не підтверджено</span>' ?>
<?php endif ?>
                <?= $off ? '<span class="badge bg-secondary router-state">відключено</span>' : '<span class="badge bg-success-subtle text-success-emphasis border border-success-subtle router-state">активний</span>' ?>
                </span>
            </div>
            <div class="card-body">
                <dl class="row g-2 mb-0 router-facts">
                    <dt class="col-5">Назва</dt><dd class="col-7"><?= $e($rn) ?></dd>
                    <dt class="col-5">Адреса (IP / DNS)</dt><dd class="col-7 host"><?= $e($r['host']) ?></dd>
                    <dt class="col-5">ОС</dt><dd class="col-7 os"><?= $e($osLabel[$r['os']] ?? $r['os']) ?></dd>
                    <dt class="col-5">Протокол</dt><dd class="col-7">SSH, порт <?= $e($r['port']) ?></dd>
                    <dt class="col-5">Список</dt><dd class="col-7 address-list"><strong><?= $e($r['list'] !== '' ? $r['list'] : $defList) ?></strong><?= $r['list'] === '' ? ' <span class="text-muted small fw-normal">(типовий)</span>' : '' ?></dd>
                </dl>
            </div>
            <div class="card-footer bg-transparent d-flex flex-wrap gap-2">
                <a href="<?= $e($base) ?>/admin/routers/edit/<?= $e($rn) ?>" class="btn btn-outline-primary btn-sm">Редагувати</a>
<?php if ($off): ?>
                <button type="submit" form="router-toggle" name="router" value="<?= $e($rn) ?>" class="btn btn-outline-success btn-sm">Включити</button>
<?php else: ?>
                <button type="submit" form="router-toggle" name="router" value="<?= $e($rn) ?>" class="btn btn-outline-secondary btn-sm"<?= $activeCount < 2 ? ' disabled title="Єдиний увімкнений сервер відключити не можна"' : '' ?>>Відключити</button>
<?php endif ?>
                <button type="submit" form="router-delete" name="router" value="<?= $e($rn) ?>" class="btn btn-outline-danger btn-sm ms-auto"<?= count($routers) < 2 || (!$off && $activeCount < 2) ? ' disabled title="Єдиний увімкнений сервер видалити не можна"' : '' ?>>Видалити</button>
            </div>
        </div>
    </div>
<?php endforeach ?>
    <div class="col-md-6 col-xl-4">
        <a href="<?= $e($base) ?>/admin/routers/add?os=freebsd" class="card h-100 router-card border-dashed text-decoration-none d-flex align-items-center justify-content-center add-router add-server">
            <span class="py-4 text-primary">+ Додати сервер</span>
        </a>
    </div>
</div>

<?php if ($servers !== []): ?>
<div class="card mb-4">
    <div class="card-header">Підключені сервери</div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 connected-servers">
            <thead class="table-light"><tr><th>Назва</th><th>Адреса</th><th>ОС</th><th>Користувач</th><th>Список</th><th>Ключ SSH</th><th>Стан</th></tr></thead>
            <tbody>
<?php foreach ($servers as $r): $rn = $r['name']; ?>
                <tr<?= $r['disabled'] ? ' class="table-secondary text-muted"' : '' ?>>
                    <td class="fw-semibold"><?= $e($rn) ?></td>
                    <td><code><?= $e($r['host']) ?>:<?= $e($r['port']) ?></code></td>
                    <td><?= $e($osLabel[$r['os']] ?? $r['os']) ?></td>
                    <td><?= $r['user'] !== '' ? $e($r['user']) : '<span class="text-muted">типовий</span>' ?><?= in_array($rn, $ownPasswords, true) ? ' <span class="badge bg-light text-dark border">свій пароль</span>' : '' ?></td>
                    <td><?= $r['list'] !== '' ? $e($r['list']) : '<span class="text-muted">' . $e($defList) . '</span>' ?></td>
                    <td><?= isset($hostKeys[$rn]) ? '<span class="badge bg-success">підтверджено</span>' : '<span class="badge bg-warning text-dark">не підтверджено</span>' ?></td>
                    <td><?= $r['disabled'] ? 'відключено' : 'активний' ?></td>
                </tr>
<?php endforeach ?>
            </tbody>
        </table>
    </div>
    <div class="card-footer small text-muted">«Відключити» тимчасово виключає сервер з роботи, зберігаючи налаштування; «Включити» повертає. Увага: поки сервер активний і недоступний, портал не видає доступ нікому (і на MikroTik теж) — на час робіт відключайте його.</div>
</div>
<?php endif ?>

<form method="post" action="<?= $e($settingsAction) ?>" id="router-delete" class="d-none">
    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="action" value="delete_router">
</form>
<form method="post" action="<?= $e($settingsAction) ?>" id="router-toggle" class="d-none">
    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="action" value="toggle_router">
</form>

<div class="card mb-4">
    <div class="card-header">Перевірка з’єднання</div>
    <div class="card-body">
        <p class="small text-muted">Підключається до кожного активного сервера зі збереженими налаштуваннями (під час першої перевірки зберігає ключ хоста SSH). Нічого не змінює.</p>
        <form method="post" action="<?= $e($base) ?>/admin/other-vpn">
            <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
            <button type="submit" name="action" value="test" class="btn btn-outline-primary btn-sm">Перевірити VPN сервер</button>
        </form>
    </div>
</div>
