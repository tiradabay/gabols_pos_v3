<?php if (!empty($_SESSION['flash_message'])): ?>
    <?php $flash = $_SESSION['flash_message']; unset($_SESSION['flash_message']); ?>
    <div class="flash-message <?= e($flash['type']) ?>">
        <?= e($flash['text']) ?>
    </div>
<?php endif; ?>
