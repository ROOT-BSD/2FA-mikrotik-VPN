<?php
/**
 * @var callable(mixed): string $e
 * @var callable(mixed, bool=): string $dt
 * @var string $base
 * @var string $csrf
 * @var string $me
 * @var list<array{username: string, created_at: string, updated_at: string, last_login_at: string|null, last_login_ip: string|null, email: string|null}> $admins
 * @var string|null $error
 * @var array{login: string, password: string, created: bool}|null $generated
 * @var array{login: string, email?: string, generate: bool} $form
 */
?>
<h3 class="mb-2">Адміністратори</h3>
<p class="text-muted">Локальні облікові записи панелі адміністрування (не залежать від AD). Усі адміністратори мають однакові права. Вхід — лише з внутрішньої мережі. Видалення облікового запису або зміна його пароля одразу завершує його відкриті сесії.</p>

<?php if ($generated !== null): ?>
<div class="alert alert-warning generated-password" role="alert">
    <?= $generated['created'] ? 'Створено адміністратора' : 'Новий пароль адміністратора' ?> <strong><?= $e($generated['login']) ?></strong>.
    Пароль: <code class="user-select-all fs-6"><?= $e($generated['password']) ?></code><br>
    <span class="small">Пароль показано <strong>один раз</strong> — передайте його адміністратору захищеним способом; він може змінити його в «Мій пароль».</span>
</div>
<?php endif ?>

<div class="table-responsive mb-4">
    <table class="table table-bordered table-sm bg-white align-middle admins">
        <thead><tr><th>Логін</th><th>E-mail</th><th>Створено</th><th>Пароль змінено</th><th>Останній вхід</th><th></th></tr></thead>
        <tbody>
<?php foreach ($admins as $a): $self = $a['username'] === $me; ?>
            <tr>
                <td class="fw-semibold"><?= $e($a['username']) ?><?= $self ? ' <span class="badge bg-primary-subtle text-primary-emphasis border border-primary-subtle">ви</span>' : '' ?></td>
                <td><?= $a['email'] !== null ? $e($a['email']) : '<span class="text-muted">—</span>' ?></td>
                <td class="text-nowrap"><?= $e($dt($a['created_at'], false)) ?></td>
                <td class="text-nowrap"><?= $e($dt($a['updated_at'], false)) ?></td>
                <td class="text-nowrap"><?= $a['last_login_at'] !== null ? $e($dt($a['last_login_at'], false)) . ($a['last_login_ip'] !== null ? ' <span class="small text-muted">з</span> <code>' . $e($a['last_login_ip']) . '</code>' : '') : '<span class="text-muted">не входив</span>' ?></td>
                <td class="text-end text-nowrap">
<?php if ($self): ?>
                    <a href="<?= $e($base) ?>/admin/password" class="btn btn-outline-primary btn-sm py-0">Змінити пароль</a>
<?php else: ?>
                    <a href="<?= $e($base) ?>/admin/admins/<?= $e(rawurlencode($a['username'])) ?>/password" class="btn btn-outline-primary btn-sm py-0">Пароль</a>
                    <button type="submit" form="admin-delete" name="login" value="<?= $e($a['username']) ?>" class="btn btn-outline-danger btn-sm py-0">Видалити</button>
<?php endif ?>
                </td>
            </tr>
<?php endforeach ?>
        </tbody>
    </table>
</div>
<form method="post" action="<?= $e($base) ?>/admin/admins/delete" id="admin-delete" class="d-none">
    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
</form>

<h5>Новий адміністратор</h5>
<?php if ($error !== null): ?>
<div class="alert alert-danger" role="alert"><?= $e($error) ?></div>
<?php endif ?>
<form method="post" action="<?= $e($base) ?>/admin/admins/create" class="card p-4 shadow-sm form-card-md" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
    <div class="mb-3">
        <label for="login" class="form-label">Логін</label>
        <input id="login" name="login" class="form-control" required maxlength="254" value="<?= $e($form['login']) ?>" autocomplete="off">
        <div class="form-text">Ім’я (2–32 символи: латинські літери, цифри, «.», «_», «-») або адреса e-mail — тоді вона запам’ятовується як пошта адміністратора.</div>
    </div>
    <div class="mb-3">
        <label for="email" class="form-label">E-mail <span class="text-muted small">(необов’язково)</span></label>
        <input id="email" name="email" type="email" class="form-control" maxlength="254" value="<?= $e($form['email'] ?? '') ?>" autocomplete="off">
        <div class="form-text">Для логіна-імені. Якщо логін — адреса e-mail, поле можна не заповнювати.</div>
    </div>
    <div class="form-check mb-3">
        <input class="form-check-input" type="checkbox" name="generate" value="1" id="generate"<?= $form['generate'] ? ' checked' : '' ?>>
        <label class="form-check-label" for="generate">Згенерувати пароль (20 символів, буде показано один раз)</label>
    </div>
    <div class="row g-3 mb-3">
        <div class="col-md-6">
            <label for="new" class="form-label">Пароль</label>
            <input id="new" name="new" type="password" class="form-control" maxlength="256" autocomplete="new-password">
        </div>
        <div class="col-md-6">
            <label for="repeat" class="form-label">Повторіть пароль</label>
            <input id="repeat" name="repeat" type="password" class="form-control" maxlength="256" autocomplete="new-password">
        </div>
        <div class="form-text mt-1">Мінімум 10 символів, не містить логін. Не потрібен, якщо вибрано «Згенерувати пароль».</div>
    </div>
    <div><button type="submit" class="btn btn-primary">Створити</button></div>
</form>
<p class="form-text mt-3">З консолі сервера: <code>sudo -u vpngw php bin/admin.php list | create &lt;логін&gt; | passwd &lt;логін&gt; | delete &lt;логін&gt;</code>.</p>
