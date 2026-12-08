-- Run only through ingredient_costing.php --rollback; the runner backs up first.
DROP TABLE ingredient_cost_adjustments;
ALTER TABLE inventory_deduction_claims DROP COLUMN ingredient_cost, DROP COLUMN cost_recorded_at;
ALTER TABLE ingredient_movements DROP COLUMN purchase_cost, DROP COLUMN unit_cost, DROP COLUMN total_cost;
ALTER TABLE ingredients DROP COLUMN average_unit_cost;
