# Gabol's Coffee & More POS v2

This project is a lightweight, XAMPP-compatible POS system built with PHP, MySQL, HTML, CSS, and vanilla JavaScript.

## Implemented

- Safe project creation in `C:\xampp\htdocs\gabols_pos_v2`
- Modular MVC-style folder layout
- Database connection setup and schema initialization
- Secure authentication with PHP sessions and password hashing
- Admin and cashier dashboard shells
- Responsive styling based on the project design direction
- Admin product and category management, product variants, and secure product image uploads
- Add-on configuration with product/category eligibility and ingredient consumption
- Ingredient stock, threshold alerts, recipe configuration, and transactional restocking
- Shared Admin/Cashier app shell with independently scrolling main content, a desktop sidebar, and a mobile navigation drawer
- Inventory page with Raw Materials, Finished Goods, available servings, integrated recipe editing, and stock summaries
- Reusable product/add-on ingredient availability and paid-order deduction services
- Database-driven Cashier POS with server-priced cart validation and cashier-owned Pending/Cancelled orders
- Phase 4A backend-only Cash and GCash payment processing with atomic inventory deduction and Admin verification
- Phase 1 smoke checks and Phase 2 service tests

## Local setup and database migration

Use [docs/installation.md](docs/installation.md) for the current complete install/upgrade process and [docs/migration-schema-map.md](docs/migration-schema-map.md) for the approved schema map. The CLI runner applies all forward migrations 001–011, verifies known schema stages and tracks each successful version. Older per-phase deployment instructions below are historical.

- Runtime remains `gabols_pos_app` with SELECT/INSERT/UPDATE/DELETE only.
- Supply separate CLI-only DB_MAINTENANCE_USERNAME and DB_MAINTENANCE_PASSWORD (or a private DB_MAINTENANCE_PASSWORD_FILE); there is no runtime/root credential fallback.
- Create an empty database, configure private runtime credentials, then use `database/init.php --database=NAME --apply --confirm=NAME --writers-stopped`.
- Use `database/migrate.php --database=NAME --status` before upgrading; apply with matching confirmation and writers stopped. Exact known legacy schemas with missing tracking require reviewed `--adopt-existing`.
- Provision the first Admin separately with the existing CLI seed and explicit secure INITIAL_ADMIN_USERNAME / INITIAL_ADMIN_PASSWORD. There are no default credentials, catalog seeds or fake transactions.
- Preserve GCash OFF. Do not run initialization against an existing installation.

See the linked guide for secure prompts, exact commands, supported MariaDB/PHP versions, backups, failure recovery and repeat-run verification.

## Current GCash counter workflow

The current Stage 1 flow uses the **physical GCash QR at the counter plus manual
reference verification in POS**. This supersedes the historical GCash instructions
below. Checkout shows the saved order, items and server-authoritative Amount Due;
it never displays a payment QR or requires a QR file/hash. Existing private QR
settings and uploads remain available as legacy/optional Admin configuration.
An optional recipient label can assist verification; no label is required.

The operator must verify external success, exact amount, recipient, full reference
and correct order before acknowledging and confirming. Auth/RBAC, CSRF, 15-minute
issued review tokens, order fingerprints, changed-total acknowledgement, reference
uniqueness, idempotency, stock validation and atomic paid-order deduction remain.
The HEAD-only `checkout/gcash/review-state` endpoint revalidates an open review
without extending an idle session; the old checkout `/qr` endpoint returns 410
when collection is enabled. Admin-only legacy QR preview remains private.

If funds were received but POS confirmation fails, reconcile merchant history and
Payment History before retrying; do not request a second payment automatically.
The existing `config/app.php` GCash flag controls collection. Controlled demo
activation is not permanent production approval. Historical receipts, references,
reports and Cash checkout are unchanged.

## Phase 2 notes

- Sidebar-backed pages reuse `app/Views/components/app_shell_start.php` and `app_shell_end.php`. The desktop sidebar and solid, opaque page heading stay visible while `.app-page-content` scrolls independently; smaller screens use an accessible navigation drawer, and wide tables scroll inside their own containers. New shell-backed pages should place their page content inside `.app-page-content`.
- Finished Goods recipe editing uses a scrollable modal with variant details, ingredient controls, completeness validation, and an unsaved-changes warning. Save confirmation distinguishes a completed recipe from one intentionally saved as incomplete; availability is recalculated from current shared stock after reload.
- Recipe ingredient selection is unique only within the current product variant. The same active raw-material ingredient IDs can be reused by other variants with independent per-serving quantities; the recipes table primary key is `(variant_id, ingredient_id)`. The Phase 2 service regression creates two separate products with the same five ingredients and verifies independent serving calculations and shared-stock deductions.
- Product and ingredient records are retained through deactivation instead of deletion.
- Ingredient quantities can only be increased through recorded restock transactions; recipe setup never changes stock.
- Ingredient names are unique case-insensitively (`Fresh Milk` and `fresh milk` are treated as the same name). The Raw Materials table is alphabetized and searchable; Add/Edit uses one dialog, and edits do not change quantity. Initial stock on creation and every restock are attributed stock movements.
- Finished goods are derived from active product variants and complete recipes. Their low-stock warning is 5 or fewer servings.
- Recipes use the ingredient's configured unit; the application does not convert measurement units.
- `InventoryDeductionService` aggregates shared ingredients and add-ons, locks stock rows, rejects insufficient stock, records sale movements, and prevents duplicate order-reference deductions. It requires an active caller transaction.
- The Phase 3 cashier POS is available at `/cashier/pos`; Pending/Cancelled orders are managed at `/cashier/orders`. Cashiers are scoped to their own orders; Admin can manage all pending orders. Pending Orders are drafts: resume, edit, save and checkout resolve current catalog product/variant/add-on prices on the server and recalculate totals using the draft’s existing saved tax rate. Reads do not write draft rows; Save changes stores current prices without payment or deduction. Selection fingerprints and explicit removal actions prevent silent omissions while allowing normal price increases/decreases without comparisons. Missing/inactive components remain visible and block checkout. Cash payment locks the current catalog, recomputes prices, and atomically freezes item/add-on prices, subtotal, tax and total with the successful payment and inventory deduction. Paid orders, receipts, reports, cost snapshots and payment retries always use the committed historical values. An open checkout refreshes its current review before confirmation; client-supplied prices are ignored. A request token prevents duplicate order submissions. The full cart is validated against shared ingredient stock before saving; stock is checked but not reserved or deducted. Cancelling an unpaid order changes only its status.
- Phase 3 delivered pending orders only. Phase 4A adds backend payment endpoints and services, but does not connect them to Cashier POS controls. Cash/GCash/Checkout buttons remain disabled; no payment UI, receipt rendering/printing, or GCash provider integration is included.
- Cash payments require a valid cashier-owned pending order and sufficient cash. The Cashier service atomically records the successful payment, marks the order Paid, deducts recipe/add-on ingredients, and records inventory movements. GCash references remain pending until an active Admin explicitly approves them; rejection leaves the order pending and does not deduct stock. Both paths use database transactions, request idempotency, and locked shared-stock calculations.
- Backend payment routes are protected by cashier/Admin role checks and CSRF on state-changing requests: `/cashier/orders/pay-cash`, `/cashier/orders/gcash/submit`, `/admin/payments/gcash`, `/admin/payments/gcash/verify`, and cashier-owned `/cashier/payments/receipt`. The Admin queue and receipt endpoint return JSON for backend integration; the current UI does not expose these actions. See `docs/PHASE_4A_CHANGELOG.md` for the payment lifecycle and deployment notes.
- Product images accept JPG, PNG, and WebP files up to 5 MB.
- Cashier routes provide the dashboard, catalog POS, and cashier-owned order management. Management screens and actions require the Admin role.

## Tests

Live-account checks (`phase1_smoke_test.php`, `login_service_test.php`, and `password_probe.php`) require explicit `TEST_ADMIN_USERNAME` / `TEST_ADMIN_PASSWORD` and/or `TEST_CASHIER_USERNAME` / `TEST_CASHIER_PASSWORD` in their CLI environment. They have no credential fallback. Isolated legacy runners supply their own synthetic fixture credentials; never use business credentials for synthetic fixtures.

The focused `tests/admin_provisioning_test.php` regression reads a JSON object containing `admin` and `cashier` passwords from STDIN (supply them through secure prompts, never password literals in commands). It checks copied account hashes and provisioning against a connection-local temporary `users` table; persistent business records are not written.

Run PHP syntax checks on changed PHP files and the Phase 1/2/3 tests after the database is migrated and MySQL is running:

```powershell
Get-ChildItem app,database,public,routes,tests -Recurse -Filter *.php | ForEach-Object { & "C:\xampp\php\php.exe" -l $_.FullName }
& "C:\xampp\php\php.exe" "C:\xampp\htdocs\gabols_pos_v2\tests\phase2_service_test.php"
& "C:\xampp\php\php.exe" "C:\xampp\htdocs\gabols_pos_v2\tests\phase2_concurrency_test.php"
& "C:\xampp\php\php.exe" "C:\xampp\htdocs\gabols_pos_v2\tests\phase2_access_test.php"
& "C:\xampp\php\php.exe" "C:\xampp\htdocs\gabols_pos_v2\tests\phase1_smoke_test.php"
& "C:\xampp\php\php.exe" "C:\xampp\htdocs\gabols_pos_v2\tests\phase3_schema_test.php"
& "C:\xampp\php\php.exe" "C:\xampp\htdocs\gabols_pos_v2\tests\phase3_service_test.php"
& "C:\xampp\php\php.exe" "C:\xampp\htdocs\gabols_pos_v2\tests\phase3_access_test.php"
& "C:\xampp\php\php.exe" "C:\xampp\htdocs\gabols_pos_v2\tests\phase4a_schema_test.php"
& "C:\xampp\php\php.exe" "C:\xampp\htdocs\gabols_pos_v2\tests\phase4a_payment_service_test.php"
& "C:\xampp\php\php.exe" "C:\xampp\htdocs\gabols_pos_v2\tests\phase4a_concurrency_test.php"
& "C:\xampp\php\php.exe" "C:\xampp\htdocs\gabols_pos_v2\tests\phase4a_access_test.php"
```

The Phase 2 service test uses uniquely named temporary products/ingredients and removes only those test rows. The Phase 3 service test also uses uniquely named disposable products, variants, ingredients, and an add-on; it verifies aggregate shared-stock checks, order snapshots, idempotency, pending edits/cancellation, and no stock movement. The Phase 4A service test creates disposable fixtures and verifies exact centavo change, payment idempotency, underpayment/malformed amount rejection, GCash submission/rejection/approval, duplicate reference protection, order edit/cancel locks, receipt ownership, and atomic rollback when stock is insufficient. Its concurrency test races two identical Cash requests and requires one payment plus one deduction. Tests remove their payment, order, movement, and fixture rows. Existing business orders, ingredient quantities, and movements are not test fixtures.

## Phase 3 manual verification

1. Sign in as an active cashier and open **POS** from the sidebar.
2. Confirm active menu variants display their database prices, recipe availability, and eligible add-ons. Variants with incomplete recipes or no stock cannot be added.
3. Add products with overlapping ingredients and add-ons. Save the cart as a Pending order, then resume it from **Pending orders** and verify current catalog prices and the tax-inclusive total. Pending reads do not write prices or move stock.
4. Edit a Pending order, save the change, then cancel it. Confirm the status changes to Cancelled.
5. Confirm the logged-in cashier sees only their own orders, and confirm the cashier cannot open `/admin/products` or other Admin routes.
6. Confirm ingredients and ingredient movement history remain unchanged after saving, editing, and cancelling orders.
7. The POS payment controls remain disabled after Phase 4A. The backend-only payment routes described in `docs/PHASE_4A_CHANGELOG.md` are not shown in the cashier UI.

## Phase 4A backend verification

1. Historical Phase 4A notes: use the current complete installation/upgrade process in `docs/installation.md`; do not run the old unqualified migration command.
2. Run the Phase 4A schema, payment-service, and access tests listed above.
3. Use a disposable pending order only. Cash is finalized only through the protected backend route with the cashier session, CSRF token, order ID, request token, and amount received.
4. Submit a GCash reference through the protected cashier endpoint and verify it remains pending. Inspect the Admin JSON queue, then approve or reject it with an Admin session and CSRF token.
5. Confirm that only cash success or Admin-approved GCash changes an order to Paid and deducts ingredients. Rejected/unverified references and Pending orders do not.
6. Confirm the Cash, GCash, and Checkout buttons remain disabled; Phase 4A does not add payment controls, receipt printing, or payment-provider integration.

## Project structure

See [docs/PHASE_2_CHANGELOG.md](docs/PHASE_2_CHANGELOG.md) for the inventory implementation record, [docs/PHASE_3_CHANGELOG.md](docs/PHASE_3_CHANGELOG.md) for the cashier POS and Pending-order work, and [docs/FEATURE_MAP.md](docs/FEATURE_MAP.md) for requirement-to-code ownership.

```text
gabols_pos_v2/
├── app/
├── config/
├── database/
├── docs/
├── public/
├── routes/
├── storage/
├── tests/
├── bootstrap.php
├── .env.example
├── .gitignore
└── README.md
```
