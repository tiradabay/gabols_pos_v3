<?php
declare(strict_types=1);

final class AdminSettingsController
{
    private StoreInformationService $store;
    private AdminProfileService $profile;
    private bool $rolesAvailable = true;
    public function __construct(?StoreInformationService $store = null, ?AdminProfileService $profile = null)
    {
        $this->store = $store ?? new StoreInformationService();
        $this->profile = $profile ?? new AdminProfileService();
    }

    private function guard(string $method): array
    {
        RoleMiddleware::requireAccess();
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $method) {
            header('Allow: ' . $method); http_response_code(405); exit('Method not allowed.');
        }
        try { return UserAccess::requireAccount((int)($_SESSION['user_id'] ?? 0)); }
        catch (InvalidArgumentException $e) { http_response_code(403); exit('An active account is required.'); }
    }

    private function csrf(): void
    {
        try { validate_csrf_token($this->field('csrf_token')); }
        catch (InvalidArgumentException $e) { http_response_code(403); exit('Invalid security token. Reload the page and try again.'); }
    }
    private function field(string $key): string
    {
        $value = $_POST[$key] ?? '';
        if (!is_string($value)) { throw new InvalidArgumentException('A form value is invalid.'); }
        return $value;
    }
    private function id($value, bool $allowZero = false): int
    {
        if ($allowZero && ($value === '' || $value === '0' || $value === 0)) { return 0; }
        $id = is_scalar($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;
        if ($id === false || $id < 1) { throw new InvalidArgumentException('Choose a valid user.'); }
        return $id;
    }
    private function failure(Throwable $e): string
    {
        if ($e instanceof InvalidArgumentException) { http_response_code(400); return $e->getMessage(); }
        error_log('Admin settings operation failed: ' . get_class($e));
        http_response_code(503); return 'Settings are temporarily unavailable. Please try again.';
    }
    private function view(string $page, array $actor, array $data = []): void
    {
        $titles = ['store' => 'Store Information', 'users' => 'User Management', 'roles'=>'User Management', 'security' => 'Account Security'];
        $title = $titles[$page];
        $error = $data['error'] ?? '';
        $errorForm = $data['errorForm'] ?? '';
        $values = $data['values'] ?? [];
        $users = $data['users'] ?? [];
        $roles = $data['roles'] ?? [];
        $rolesAvailable = $data['rolesAvailable'] ?? $this->rolesAvailable;
        $editingUser = $data['editingUser'] ?? null;
        $recoveryAdministrator = $data['recoveryAdministrator'] ?? null;
        $deletingUser = $data['deletingUser'] ?? null;
        $createValues = $data['createValues'] ?? ['full_name'=>'', 'username'=>'', 'role_id'=>'', 'is_active'=>1];
        $editingRole = $data['editingRole'] ?? null;
        $roleValues = $data['roleValues'] ?? ['name'=>'', 'slug'=>'', 'permissions'=>[]];
        $profile = $data['profile'] ?? ['full_name'=>$actor['full_name'], 'username'=>$actor['username'], 'picture_token'=>null];
        $csrfToken = generate_csrf_token();
        require APP_ROOT . '/app/Views/admin/settings/layout.php';
    }
    private function storeView(array $actor, array $values, string $error = '', ?string $displayName = null): void
    {
        $profile = ['full_name'=>$actor['full_name'], 'username'=>$actor['username'], 'picture_token'=>null];
        try { $profile = $this->profile->load((int)$actor['id']); }
        catch (Throwable $e) { if ($error === '') { $error = $this->failure($e); } }
        if ($displayName !== null) { $profile['full_name'] = $displayName; }
        $this->view('store', $actor, ['values'=>$values, 'profile'=>$profile, 'error'=>$error]);
    }
    private function usersView(array $actor, int $id = 0, string $error = '', ?array $values = null, string $errorForm = ''): void
    {
        $editingUser = $id > 0 ? AdminSettingsService::user((int)$actor['id'], $id) : null;
        if (!$editingUser && $errorForm !== 'create_user') { $errorForm = ''; }
        $this->view('users', $actor, ['error' => $error,
            'editingUser' => $errorForm === 'delete_user' ? null : $editingUser,
            'deletingUser' => $errorForm === 'delete_user' ? $editingUser : null,
            'errorForm'=>$errorForm, 'createValues'=>$errorForm === 'create_user' ? $values : null,
            'users' => AdminSettingsService::users((int)$actor['id']),
            'recoveryAdministrator' => AdminSettingsService::recoveryEmailAdministrator((int)$actor['id']),
            'roles' => $this->loadRoles((int)$actor['id']), 'rolesAvailable' => $this->rolesAvailable,
            'editingRole' => null, 'roleValues' => ['name'=>'','slug'=>'','permissions'=>[]],
            'values' => $values ?? $editingUser ?? ['full_name'=>'', 'username'=>'', 'role_id'=>'', 'is_active'=>1]]);
    }
    private function rolesView(array $actor, int $id = 0, string $error = '', ?array $values = null): void
    {
        $roles = $this->loadRoles((int)$actor['id']);
        $editingRole = null;
        if ($id > 0) {
            foreach ($roles as $role) { if ((int)$role['id'] === $id) { $editingRole = $role; break; } }
            if (!$editingRole) { throw new InvalidArgumentException('The selected role was not found.'); }
            $editingRole['permissions'] = json_decode((string)$editingRole['permissions'], true) ?: [];
        }
        $this->view('roles', $actor, ['error'=>$error, 'errorForm'=>'role',
            'roles'=>$roles, 'rolesAvailable'=>$this->rolesAvailable, 'editingRole'=>$editingRole, 'roleValues'=>$values ?? $editingRole ?? ['name'=>'','slug'=>'','permissions'=>[]]]);
    }
    private function loadRoles(int $actorId): array
    {
        if (!UserAccess::ready()) { $this->rolesAvailable = false; return []; }
        try { return AdminSettingsService::roles($actorId); }
        catch (PDOException $e) {
            // The User Management page predates the optional Role Management schema.
            // Keep existing user administration usable until that schema is installed.
            if ($e->getCode() === '42S02' || (int)($e->errorInfo[1] ?? 0) === 1146) {
                $this->rolesAvailable = false;
                return [];
            }
            throw $e;
        }
    }
    private function success(string $message, string $path): void
    {
        flash_message('success', $message); header('Location: ' . app_url($path), true, 303); exit;
    }
    private function requireFreshLogin(string $message = 'Your password has been changed. Please sign in again.'): never
    {
        (new AuthenticationService())->logout();
        $this->success($message, 'login');
    }
    public function index(): void
    {
        $this->guard('GET'); header('Location: ' . app_url('admin/settings/store')); exit;
    }
    public function store(): void
    {
        $actor = $this->guard('GET');
        try { $this->storeView($actor, $this->store->load((int)$actor['id'])); }
        catch (Throwable $e) { $this->storeView($actor, StoreInformationService::defaults(), $this->failure($e)); }
    }
    public function saveStore(): void
    {
        $actor = $this->guard('POST'); $this->csrf();
        try {
            $this->store->save((int)$actor['id'], $_POST);
            $this->success('Tax rate updated successfully. Store information saved.', 'admin/settings/store');
        } catch (Throwable $e) {
            $values = [];
            foreach (StoreInformationService::defaults() as $key => $default) { $values[$key] = is_string($_POST[$key] ?? null) ? mb_substr($_POST[$key], 0, 1000) : ''; }
            $this->storeView($actor, $values, $this->failure($e));
        }
    }
    public function users(): void
    {
        $actor = $this->guard('GET');
        try {
            if (isset($_GET['edit_role'])) { header('Location: '.app_url('admin/settings/roles?edit='.$this->id($_GET['edit_role'])), true, 303); return; }
            $id = isset($_GET['edit']) ? $this->id($_GET['edit']) : 0; $this->usersView($actor, $id);
        }
        catch (InvalidArgumentException $e) { http_response_code(404); $this->usersView($actor, 0, $e->getMessage()); }
    }
    public function roles(): void
    {
        $actor = $this->guard('GET');
        try { $this->rolesView($actor, isset($_GET['edit']) ? $this->id($_GET['edit']) : 0); }
        catch (InvalidArgumentException $e) { http_response_code(404); $this->rolesView($actor, 0, $e->getMessage()); }
    }
    public function saveUser(): void
    {
        $actor = $this->guard('POST'); $this->csrf(); $id = 0;
        try {
            $id = $this->id($_POST['user_id'] ?? '', true);
            $saved = AdminSettingsService::saveUser((int)$actor['id'], $id, $_POST);
            if ($saved['actor_reauth']) { $this->requireFreshLogin('Your account access has changed. Please sign in again.'); }
            if ($saved['id'] === (int)$actor['id']) { $_SESSION['user_name'] = $saved['full_name']; $_SESSION['username'] = $saved['username']; }
            $this->success($id ? 'User updated.' : 'User created.', 'admin/settings/users?edit=' . $saved['id']);
        } catch (Throwable $e) {
            $error = $this->failure($e); $values = [];
            foreach (['full_name', 'username', 'role_id', 'is_active', 'recovery_email'] as $key) { $values[$key] = is_string($_POST[$key] ?? null) ? mb_substr($_POST[$key], 0, $key === 'recovery_email' ? 254 : 150) : ''; }
            try { $this->usersView($actor, $id, $error, $values, $id === 0 ? 'create_user' : 'edit_user'); }
            catch (InvalidArgumentException $missing) { $this->usersView($actor, 0, $error); }
        }
    }
    public function saveRole(): void
    {
        $actor = $this->guard('POST'); $this->csrf();
        try {
            $id = $this->id($_POST['role_id'] ?? '', true);
            $saved = AdminSettingsService::saveRole((int)$actor['id'], $id, $_POST);
            if ($saved['actor_reauth']) { $this->requireFreshLogin('Your role permissions have changed. Please sign in again.'); }
            $this->success($id ? 'Role updated.' : 'Role created.', 'admin/settings/roles?edit=' . $saved['id']);
        } catch (Throwable $e) {
            $error = $this->failure($e); $values = ['name'=>is_string($_POST['name']??null)?mb_substr($_POST['name'],0,80):'',
                'slug'=>is_string($_POST['slug']??null)?mb_substr($_POST['slug'],0,40):'',
                'scope'=>is_string($_POST['scope']??null)?$_POST['scope']:'all',
                'permissions'=>is_array($_POST['permissions']??null)?array_values(array_filter($_POST['permissions'],'is_string')):[]];
            try { $this->rolesView($actor, isset($id)?$id:0, $error, $values); }
            catch (Throwable $missing) { $this->usersView($actor, 0, $error); }
        }
    }
    public function deleteRole(): void
    {
        $actor = $this->guard('POST'); $this->csrf();
        try { AdminSettingsService::deleteRole((int)$actor['id'], $this->id($_POST['role_id'] ?? '')); $this->success('Role deleted.', 'admin/settings/roles'); }
        catch (Throwable $e) { $this->rolesView($actor, 0, $this->failure($e)); }
    }
    public function resetPassword(): void
    {
        $actor = $this->guard('POST'); $this->csrf(); $id = 0;
        try {
            $id = $this->id($_POST['user_id'] ?? null);
            AdminSettingsService::resetPassword((int)$actor['id'], $id, $this->field('current_password'), $this->field('password'), $this->field('password_confirmation'));
            if ($id === (int)$actor['id']) { $this->requireFreshLogin(); }
            $this->success('Password updated.', 'admin/settings/users?edit=' . $id);
        } catch (Throwable $e) {
            $error = $this->failure($e);
            try { $this->usersView($actor, $id, $error, null, 'reset_password'); }
            catch (InvalidArgumentException $missing) { $this->usersView($actor, 0, $error); }
        }
    }
    public function deleteUser(): void
    {
        $actor = $this->guard('POST'); $this->csrf(); $id = 0;
        try {
            $id = $this->id($_POST['user_id'] ?? null);
            AdminSettingsService::deleteUser((int)$actor['id'], $id, $this->field('current_password'));
            $this->success('User deleted. Transaction history has been retained.', 'admin/settings/users');
        } catch (Throwable $e) {
            $error = $this->failure($e);
            try { $this->usersView($actor, $id, $error, null, 'delete_user'); }
            catch (InvalidArgumentException $missing) { $this->usersView($actor, 0, $error); }
        }
    }
    private function ownSecurityFields(array $allowed = []): void
    {
        if ($_GET || array_diff(array_keys($_POST), $allowed) || $_FILES) {
            http_response_code(403); exit('Only your own account security is available here.');
        }
    }
    public function security(): void
    {
        $actor = $this->guard('GET'); $this->ownSecurityFields();
        $this->view('security', $actor);
    }
    public function changePassword(): void
    {
        $actor = $this->guard('POST'); $this->csrf();
        $this->ownSecurityFields(['csrf_token', 'current_password', 'password', 'password_confirmation']);
        try {
            AdminSettingsService::changePassword((int)$actor['id'], $this->field('current_password'), $this->field('password'), $this->field('password_confirmation'));
            $this->requireFreshLogin();
        } catch (Throwable $e) { $this->view('security', $actor, ['error' => $this->failure($e)]); }
    }
}
