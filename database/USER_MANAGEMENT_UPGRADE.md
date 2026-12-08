# User Management upgrade - approval pending

Migration 016 remains unchanged. It creates the initial Admin and Cashier database
roles with their existing permissions. The uninstalled migration 017 has been
refined to add `roles.scope`, user role relationships, soft deletion, and recovery
invalidation metadata. No migration was applied during implementation.

017 backfills every existing user's `role_id` from the initial database roles.
It preserves account IDs, original workspace values, password hashes, profile
update timestamps, and transaction references. Initial Admin uses all-record
scope; initial Cashier retains its own-record scope and existing permissions.
The legacy `users.role` column is only a workspace projection for existing views
and record scoping; managed-role authorization uses role IDs and permissions.

Users and Roles have separate pages. Role names and keys confer no privileges.
All roles, including the initial roles, can be renamed or edited. Assigned roles
cannot be deleted. After reassignment an initial role can also be deleted.
The transactional user/role mutation guard preserves at least one active account
with a usable password and User Management permission. Permission and scope
changes revoke assigned sessions. Soft deletion retains transaction references
and releases the deleted account's role assignment.

A compatibility bridge preserves existing sign-in and module access on schema
015 while approval is pending. User and role assignment controls remain disabled
until 016-017 are installed; no hardcoded options appear in those forms. The
bridge is never used for managed roles once the migration is installed.

After explicit approval, validate MariaDB DDL/locking on an isolated staging
copy, stop application and recovery-worker writers, then use the existing
`database/migrate.php` maintenance workflow targeting
`017_user_management_access`. Use separate maintenance credentials through the
existing secure environment/file mechanism; never put passwords in commands.
The strict runner validates schema/checksums, takes a protected backup, and
checks preservation of preexisting columns. Do not initialize an existing DB.

The candidate schema fingerprint is derived from the reviewed DDL; compare it
with MariaDB SHOW CREATE TABLE in staging before applying to the business DB.
Isolated tests: `php tests/user_management_test.php` and the same command with
`--legacy`. Browser end-to-end and MariaDB concurrency checks require the staged
schema. No live records were modified by implementation or isolated tests.