<?php
$notificationFeed = $inventoryNotifications ?? ['items' => [], 'checked_label' => '', 'checked_at' => ''];
$notificationCount = count($notificationFeed['items']);
?>
<details class="admin-notifications" data-admin-notifications data-source="<?= e(app_url('admin/notifications')) ?>">
    <summary class="admin-alert-link" aria-label="<?= e('Inventory notifications: ' . $notificationCount . ' active') ?>" aria-controls="admin-notification-panel">
        <?= $adminIcon('bell', 'admin-ui-icon') ?>
        <span class="admin-alert-count" data-notification-count <?= $notificationCount === 0 ? 'hidden' : '' ?>><?= $notificationCount ?></span>
    </summary>
    <section class="admin-notification-panel" id="admin-notification-panel" aria-labelledby="admin-notification-title">
        <div class="admin-notification-heading">
            <h2 id="admin-notification-title">Notifications</h2>
            <p>Current stock <span data-notification-checked <?= $notificationFeed['checked_label'] === '' ? 'hidden' : '' ?>>· Checked <time datetime="<?= e($notificationFeed['checked_at']) ?>" data-notification-time><?= e($notificationFeed['checked_label']) ?></time></span></p>
        </div>
        <div class="admin-notification-scroll" data-notification-content>
            <ul class="admin-notification-list" data-notification-list <?= !$notificationCount ? 'hidden' : '' ?>>
                <?php foreach ($notificationFeed['items'] as $notification): ?>
                    <li data-notification-id="<?= e($notification['id']) ?>">
                        <a class="admin-notification-row <?= $notification['status'] === 'out of stock' ? 'is-out' : 'is-low' ?>" href="<?= e($notification['url']) ?>">
                            <span class="admin-notification-symbol" aria-hidden="true">!</span>
                            <span class="admin-notification-message"><?= e($notification['message']) ?></span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
            <p class="admin-notification-empty" data-notification-empty <?= $notificationCount ? 'hidden' : '' ?>>No new inventory notifications.</p>
        </div>
        <p class="admin-notification-refresh" data-notification-refresh role="status" aria-live="polite" hidden></p>
        <div class="admin-notification-footer"><a href="<?= app_url('admin/inventory') ?>">View inventory</a></div>
    </section>
</details>
