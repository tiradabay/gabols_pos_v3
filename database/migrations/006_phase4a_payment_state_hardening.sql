-- Prepared only: requires a separately approved live migration.
-- MariaDB 10.4: add first so an invalid legacy row prevents dropping the old check.
ALTER TABLE cashier_payments
    ADD CONSTRAINT chk_cashier_payments_order_state_v2 CHECK (
        COALESCE(
            (status = 'PendingVerification' AND method = 'GCash'
             AND active_order_id IS NOT NULL AND active_order_id = order_id
             AND successful_order_id IS NULL
             AND verified_by IS NULL AND verified_at IS NULL)
            OR
            (status = 'Successful'
             AND active_order_id IS NULL
             AND successful_order_id IS NOT NULL AND successful_order_id = order_id
             AND ((method = 'Cash' AND verified_by IS NULL AND verified_at IS NULL)
                  OR (method = 'GCash' AND verified_by IS NOT NULL AND verified_at IS NOT NULL)))
            OR
            (status = 'Rejected' AND method = 'GCash'
             AND active_order_id IS NULL AND successful_order_id IS NULL
             AND verified_by IS NOT NULL AND verified_at IS NOT NULL),
            0
        )
    );

ALTER TABLE cashier_payments DROP CONSTRAINT chk_cashier_payments_order_state;
