<?php
/**
 * @var callable(mixed): string $e
 * @var string $base
 * @var string $csrf
 * @var string $login
 * @var string|null $error
 * @var bool|null $generate
 */
$error ??= null;
$generate ??= false;
?>
<h3 class="mb-2">Новий пароль адміністратора <?= $e($login) ?></h3>
<p class="text-muted">Після зміни пароля відкриті сесії <strong><?= $e($login) ?></strong> завершаться, увійти можна буде лише з новим паролем.</p>
<?php if ($error !== null): ?>
<div class="alert alert-danger" role="alert"><?= $e($error) ?></div>
<?php endif ?>
<form method="post" action="<?= $e($base) ?>/admin/admins/<?= $e(rawurlencode($login)) ?>/password" class="card p-4 shadow-sm form-card-sm" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
    <div class="form-check mb-3">
        <input class="form-check-input" type="checkbox" name="generate" value="1" id="generate"<?= $generate ? ' checked' : '' ?>>
        <label class="form-check-label" for="generate">Згенерувати пароль (буде показано один раз)</label>
    </div>
    <div class="mb-3">
        <label for="new" class="form-label">Новий пароль</label>
        <input id="new" name="new" type="password" class="form-control" maxlength="256" autocomplete="new-password">
    </div>
    <div class="mb-3">
        <label for="repeat" class="form-label">Повторіть пароль</label>
        <input id="repeat" name="repeat" type="password" class="form-control" maxlength="256" autocomplete="new-password">
    </div>
    <div class="d-flex gap-2">
        <button type="submit" class="btn btn-primary">Змінити пароль</button>
        <a href="<?= $e($base) ?>/admin/admins" class="btn btn-outline-secondary">Скасувати</a>
    </div>
</form>
