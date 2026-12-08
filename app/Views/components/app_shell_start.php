<?php
$layoutRole = $_SESSION['user_role'] ?? '';
if (!in_array($layoutRole, ['admin', 'cashier'], true)) {
    throw new LogicException('A valid authenticated role is required to render the application shell.');
}
?>
<div class="app-shell">
    <button class="sidebar-toggle" type="button" aria-controls="app-sidebar" aria-expanded="false" aria-label="Open navigation">
        <span aria-hidden="true">☰</span>
        <span>Menu</span>
    </button>
    <?php require APP_ROOT . '/app/Views/components/sidebar.php'; ?>
    <button class="sidebar-backdrop" type="button" aria-label="Close navigation" tabindex="-1" hidden></button>
    <main class="main-shell app-main" id="app-main" tabindex="-1">
