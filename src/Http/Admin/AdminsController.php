<?php

declare(strict_types=1);

namespace VpnGw\Http\Admin;

use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use VpnGw\Admin\AdminAuth;
use VpnGw\Config;
use VpnGw\Http\Session;
use VpnGw\Http\View;
use VpnGw\Log\AuditLogger;
use VpnGw\Storage\Database;

/**
 * «Адміністратори»: local accounts of the admin panel — list, create, set a new password
 * for another administrator, delete. All administrators have the same rights. One cannot
 * delete oneself (so at least one account always stays) or set one's own password here
 * (that is «Змінити пароль», which asks for the current one). Deleting an account or
 * setting its password ends its open sessions (AdminController::withAccountCheck).
 * A generated password is shown once, in the response itself, and is not logged.
 */
final class AdminsController extends AdminController
{
    private const LOGIN_RULE = 'Логін: 2–32 символи a-z 0-9 . _ - (починається з літери або цифри) або адреса e-mail.';

    public function __construct(
        Config $cfg,
        Session $session,
        View $view,
        ClockInterface $clock,
        AuditLogger $audit,
        private readonly AdminAuth $auth,
        private readonly Database $db,
    ) {
        parent::__construct($cfg, $session, $view, $clock, $audit);
    }

    public function list(Request $request, Response $response): Response
    {
        return $this->guarded($request, $response, fn (string $admin): Response => $this->listPage($response, $admin));
    }

    public function create(Request $request, Response $response): Response
    {
        return $this->guarded($request, $response, function (string $admin) use ($request, $response): Response {
            $login = strtolower(trim($this->field($request, 'login', 254)));
            $email = strtolower(trim($this->field($request, 'email', 254)));
            $generate = $this->field($request, 'generate', 1) === '1';
            if ($email === '' && AdminAuth::isEmail($login)) {
                $email = $login;
            }
            $error = match (true) {
                !AdminAuth::isValidUsername($login) => self::LOGIN_RULE,
                $this->auth->exists($login) => "Адміністратор «{$login}» уже існує.",
                $email !== '' && !AdminAuth::isEmail($email) => 'Неправильна адреса e-mail.',
                default => null,
            };
            [$password, $error] = $error === null ? $this->newPassword($request, $login, $generate) : ['', $error];
            if ($error !== null) {
                return $this->listPage($response, $admin, ['error' => $error, 'form' => ['login' => $login, 'email' => $email, 'generate' => $generate]], 422);
            }
            $this->auth->setPassword($login, $password);
            if ($email !== '') {
                $this->auth->setEmail($login, $email);
            }
            $this->audit->event('admin_user_created', $admin, $this->remote($request), ['login' => $login, 'email' => $email, 'by' => $admin, 'generated' => $generate]);
            if ($generate) {
                return $this->listPage($response, $admin, ['generated' => ['login' => $login, 'password' => $password, 'created' => true]]);
            }
            $this->flash("Адміністратора «{$login}» створено.");
            return $this->redirect($response, '/admin/admins');
        });
    }

    /** GET / POST /admin/admins/{login}/password: a new password for another administrator. */
    public function password(Request $request, Response $response, string $login): Response
    {
        return $this->guarded($request, $response, function (string $admin) use ($request, $response, $login): Response {
            if ($login === $admin) {
                return $this->redirect($response, '/admin/password');
            }
            if (!AdminAuth::isValidUsername($login) || !$this->auth->exists($login)) {
                $this->flash('Такого адміністратора немає.', 'warning');
                return $this->redirect($response, '/admin/admins');
            }
            if ($request->getMethod() !== 'POST') {
                return $this->page($response, 'admin_admin_password', 'admins', ['login' => $login]);
            }
            $generate = $this->field($request, 'generate', 1) === '1';
            [$password, $error] = $this->newPassword($request, $login, $generate);
            if ($error !== null) {
                return $this->page($response, 'admin_admin_password', 'admins', ['login' => $login, 'error' => $error, 'generate' => $generate], 422);
            }
            $this->auth->setPassword($login, $password);
            $this->audit->event('admin_user_password_reset', $admin, $this->remote($request), ['login' => $login, 'by' => $admin, 'generated' => $generate]);
            if ($generate) {
                return $this->listPage($response, $admin, ['generated' => ['login' => $login, 'password' => $password, 'created' => false]]);
            }
            $this->flash("Пароль адміністратора «{$login}» змінено; його відкриті сесії завершено.");
            return $this->redirect($response, '/admin/admins');
        });
    }

    public function delete(Request $request, Response $response): Response
    {
        return $this->guarded($request, $response, function (string $admin) use ($request, $response): Response {
            $login = strtolower(trim($this->field($request, 'login', 254)));
            if ($login === $admin) {
                $this->flash('Не можна видалити власний обліковий запис.', 'error');
                return $this->redirect($response, '/admin/admins');
            }
            if (!AdminAuth::isValidUsername($login) || !$this->db->deleteAdmin($login)) {
                $this->flash('Такого адміністратора вже немає.', 'warning');
                return $this->redirect($response, '/admin/admins');
            }
            $this->audit->event('admin_user_deleted', $admin, $this->remote($request), ['login' => $login, 'by' => $admin]);
            $this->flash("Адміністратора «{$login}» видалено; його відкриті сесії завершено.");
            return $this->redirect($response, '/admin/admins');
        });
    }

    /**
     * The password from the form (new + repeat) or a generated one.
     *
     * @return array{0: string, 1: ?string} [password, error]
     */
    private function newPassword(Request $request, string $login, bool $generate): array
    {
        if ($generate) {
            return [AdminAuth::generatePassword(), null];
        }
        $new = $this->field($request, 'new', 257);
        $error = hash_equals($new, $this->field($request, 'repeat', 257))
            ? AdminAuth::passwordProblem($new, $login)
            : 'Паролі не збігаються.';
        return [$new, $error];
    }

    /** @param array<string, mixed> $vars */
    private function listPage(Response $response, string $admin, array $vars = [], int $status = 200): Response
    {
        return $this->page($response, 'admin_admins', 'admins', $vars + [
            'admins' => $this->db->listAdmins(),
            'me' => $admin,
            'error' => null,
            'generated' => null,
            'form' => ['login' => '', 'email' => '', 'generate' => false],
        ], $status);
    }
}
