<?php
declare(strict_types=1);

/** Session-owned profile only: no request field or URL may select an account. */
final class CashierProfileController
{
    private AdminProfileService $profile;
    public function __construct(?AdminProfileService $profile = null) { $this->profile = $profile ?? new AdminProfileService(); }
    private function guard(string $method, array $queryKeys = []): array
    {
        RoleMiddleware::requireAccess();
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $method) {
            header('Allow: ' . $method); http_response_code(405); exit('Method not allowed.');
        }
        if (array_diff(array_keys($_GET), $queryKeys)) { http_response_code(403); exit('Only your own profile is available.'); }
        try { return UserAccess::requireAccount((int)($_SESSION['user_id'] ?? 0)); }
        catch (InvalidArgumentException $e) { http_response_code(403); exit('An active account is required.'); }
    }
    private function page(array $user, string $error = '', ?string $name = null): void
    {
        $title = 'Edit Profile';
        $cashierProfile = ['full_name'=>$user['full_name'], 'username'=>$user['username'], 'picture_token'=>null];
        try { $cashierProfile = $this->profile->load((int)$user['id']); }
        catch (Throwable $e) { error_log('Profile unavailable: ' . get_class($e)); if ($error === '') { http_response_code(503); $error = 'Your profile is temporarily unavailable.'; } }
        $values = $cashierProfile;
        if ($name !== null) { $values['full_name'] = $name; }
        require APP_ROOT . '/app/Views/cashier/profile.php';
    }
    public function index(): void { $this->page($this->guard('GET')); }
    public function save(): void
    {
        $user = $this->guard('POST');
        try {
            $csrf = $_POST['csrf_token'] ?? null;
            if (!is_string($csrf)) { throw new InvalidArgumentException('Invalid security token.'); }
            validate_csrf_token($csrf);
        } catch (InvalidArgumentException $e) { http_response_code(403); exit('Invalid security token. Reload the page and try again.'); }
        // Reject attempts to target another account or write privileged/unsupported fields.
        if (array_diff(array_keys($_POST), ['csrf_token','full_name','remove_picture'])
            || array_diff(array_keys($_FILES), ['profile_picture'])) { http_response_code(403); exit('Only your own display name and profile picture can be changed here.'); }
        try {
            $file = $_FILES['profile_picture'] ?? [];
            if (!is_array($file)) { throw new InvalidArgumentException('The profile picture upload is invalid.'); }
            $saved = $this->profile->save((int)$user['id'], $_POST, $file);
            $_SESSION['user_name'] = $saved['full_name'];
            flash_message('success', 'Your profile has been updated.');
            header('Location: ' . app_url('account/profile'), true, 303); exit;
        } catch (Throwable $e) {
            if ($e instanceof InvalidArgumentException) { http_response_code(400); $error = $e->getMessage(); }
            else { error_log('Profile save failed: ' . get_class($e)); http_response_code(503); $error = 'Your profile could not be saved. Please try again.'; }
            $name = is_string($_POST['full_name'] ?? null) ? mb_substr($_POST['full_name'],0,150) : '';
            $this->page($user, $error, $name);
        }
    }
    public function picture(): void
    {
        $user = $this->guard('GET', ['v']);
        try {
            $image = $this->profile->picture((int)$user['id']);
            $version = $_GET['v'] ?? null;
            if (!$image || ($version !== null && (!is_string($version) || !hash_equals($image['token'], $version)))) { http_response_code(404); exit('Profile picture not found.'); }
            $stream = @fopen($image['path'], 'rb');
            if (!$stream) { throw new RuntimeException('Profile image unavailable.'); }
            header('Content-Type: ' . $image['mime']); header('Content-Length: ' . $image['size']);
            header('Content-Disposition: inline; filename="profile.' . pathinfo($image['path'],PATHINFO_EXTENSION) . '"');
            header("Content-Security-Policy: default-src 'none'; sandbox");
            fpassthru($stream); fclose($stream); exit;
        } catch (Throwable $e) { error_log('Profile image failed: ' . get_class($e)); http_response_code(503); exit('Profile picture is temporarily unavailable.'); }
    }
}
