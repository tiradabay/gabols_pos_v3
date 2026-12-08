<?php

declare(strict_types=1);

class AuthController
{
    public function showLogin(): void
    {
        if (!empty($_SESSION['user_id'])) {
            try { $account = SessionSecurity::currentAccount(); }
            catch (Throwable $e) {
                error_log('Login session validation failed: ' . get_class($e));
                http_response_code(503); exit('Login is temporarily unavailable. Please try again.');
            }
            if ($account !== null) { $this->redirectToWorkspace(); }
        }

        SessionSecurity::start();
        $csrfToken = generate_csrf_token();
        require APP_ROOT . '/app/Views/auth/login.php';
    }

    public function handleLogin(): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect('/login');
        }

        try {
            validate_csrf_token(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '');
        } catch (InvalidArgumentException $exception) {
            flash_message('error', $exception->getMessage());
            redirect('/login');
        }

        $username = is_string($_POST['username'] ?? null) ? $_POST['username'] : '';
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

        $result = (new AuthenticationService())->login($username, $password);

        if (!$result['success']) {
            flash_message('error', $result['message']);
            redirect('/login');
        }

        $this->redirectToWorkspace();
    }

    public function logout(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            http_response_code(405);
            exit('Method not allowed.');
        }

        try {
            validate_csrf_token(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '');
        } catch (InvalidArgumentException $exception) {
            http_response_code(403);
            exit('Invalid security token. Reload the page and try again.');
        }

        (new AuthenticationService())->logout();
        flash_message('success', 'You have been logged out.');
        redirect('/login');
    }

    private function redirectToWorkspace(): void
    {
        $account = UserAccess::account((int)($_SESSION['user_id'] ?? 0));
        redirect($account ? UserAccess::landing($account) : '/login');
    }
}
