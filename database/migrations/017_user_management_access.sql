-- Apply only after 016, with writers stopped and an approved backup.
-- Keep existing role namespaces and all transaction foreign keys unchanged.
-- Role names/keys are used once to migrate legacy assignments, never for authorization.
ALTER TABLE roles ADD COLUMN scope ENUM('all','own') NOT NULL DEFAULT 'all' AFTER permissions;
UPDATE roles SET scope='own', updated_at=updated_at WHERE slug='cashier' AND is_system=1;
ALTER TABLE users
    ADD COLUMN role_id INT UNSIGNED NULL AFTER role,
    ADD COLUMN deleted_at DATETIME NULL AFTER is_active,
    ADD COLUMN recovery_invalidated_at DATETIME(6) NULL AFTER auth_version,
    ADD KEY idx_users_role_id (role_id),
    ADD CONSTRAINT fk_users_role FOREIGN KEY (role_id) REFERENCES roles(id);

UPDATE users u INNER JOIN roles r ON r.slug=u.role AND r.is_system=1 SET u.role_id=r.id, u.updated_at=u.updated_at;
