<?php
declare(strict_types=1);

/** Exact decimal costing. Purchase inputs are pesos; quantities retain the existing stock units. */
final class IngredientCostService
{
    public static function purchase(string $input, string $quantity, bool $allowZero = false): string
    {
        $input=trim($input);
        if(!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D',$input)){
            throw new InvalidArgumentException('Purchase cost must be a non-negative peso amount with at most 2 decimals.');
        }
        $cost=bcadd($input,'0',2);
        if(bccomp($quantity,'0',3)===0 && bccomp($cost,'0',2)!==0){throw new InvalidArgumentException('Purchase cost must be zero when stock quantity is zero.');}
        if(bccomp($quantity,'0',3)>0 && bccomp($cost,'0',2)===0 && !$allowZero){throw new InvalidArgumentException('Confirm that this is intentionally zero-cost stock.');}
        return $cost;
    }

    public static function average(string $quantity, ?string $value): ?string
    {
        if($value===null || bccomp($quantity,'0',3)===0){return null;}
        return self::round(bcdiv($value,$quantity,13),12);
    }

    public static function weighted(string $stock, ?string $average, string $incoming, ?string $purchase): ?string
    {
        // Unknown legacy stock cannot be valued as zero. Configure its real value first.
        if($purchase===null || (bccomp($stock,'0',3)>0 && $average===null)){return null;}
        $value=bcadd($average===null?'0':bcmul($stock,$average,15),$purchase,15);
        return self::average(bcadd($stock,$incoming,3),$value);
    }

    public static function used(string $quantity, ?string $average): ?string
    {
        return $average===null?null:bcmul($quantity,$average,15);
    }

    public static function round(string $value, int $decimals = 2): string
    {
        if(!extension_loaded('bcmath')){throw new RuntimeException('BCMath is required for ingredient costing.');}
        $half='0.'.str_repeat('0',$decimals).'5';
        return bcadd($value,str_starts_with($value,'-')?'-'.$half:$half,$decimals);
    }

    public static function money(?string $value, bool $unit = false): string
    {
        if($value===null){return 'Cost not configured';}
        if(!preg_match('/^-?\d+(?:\.\d+)?$/D',$value)){throw new InvalidArgumentException('Invalid cost amount.');}
        $value=self::round($value,$unit?12:2);
        $negative=str_starts_with($value,'-');$value=ltrim($value,'-');
        [$whole,$fraction]=explode('.',$value,2);
        if($unit){$fraction=str_pad(rtrim($fraction,'0'),2,'0');}
        return ($negative&&bccomp($value,'0',12)!==0?'-':'').'₱'.preg_replace('/\B(?=(\d{3})+(?!\d))/',',',$whole).'.'.$fraction;
    }

    public static function assertAdmin(PDO $pdo, int $adminId): void
    {
        UserAccess::requirePermission($adminId, ['inventory','products','reports','dashboard']);
    }

    public static function inventory(int $adminId): array
    {
        $pdo=get_db_connection();self::assertAdmin($pdo,$adminId);
        $rows=$pdo->query('SELECT id, average_unit_cost, current_quantity FROM ingredients')->fetchAll();
        $out=[];foreach($rows as$r){$out[(int)$r['id']]=['average_unit_cost'=>$r['average_unit_cost'],'inventory_value'=>self::used($r['current_quantity'],$r['average_unit_cost'])];}
        return $out;
    }

    public static function recipes(int $adminId): array
    {
        $pdo=get_db_connection();self::assertAdmin($pdo,$adminId);
        $rows=$pdo->query('SELECT r.variant_id, COUNT(*) AS components,
            SUM(CASE WHEN i.average_unit_cost IS NULL THEN 1 ELSE 0 END) AS missing_costs,
            SUM(r.quantity_per_serving * i.average_unit_cost) AS ingredient_cost
            FROM recipes r INNER JOIN ingredients i ON i.id=r.ingredient_id GROUP BY r.variant_id')->fetchAll();
        $out=[];foreach($rows as$r){$out[(int)$r['variant_id']]=(int)$r['missing_costs']===0?$r['ingredient_cost']:null;}
        return $out;
    }

    /** Revalue existing stock without changing any quantity or historical sale/restock record. */
    public static function setCurrentStockCost(int $ingredientId, int $adminId, string $valueInput, bool $allowZero = false): void
    {
        $pdo=get_db_connection();self::assertAdmin($pdo,$adminId);
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) { $pdo->beginTransaction(); }
        try{
            $q=$pdo->prepare('SELECT current_quantity, average_unit_cost FROM ingredients WHERE id=? FOR UPDATE');$q->execute([$ingredientId]);$i=$q->fetch();
            if(!$i){throw new InvalidArgumentException('Select a valid ingredient.');}
            $value=self::purchase($valueInput,$i['current_quantity'],$allowZero);
            $average=self::average($i['current_quantity'],$value);
            $q=$pdo->prepare('INSERT INTO ingredient_cost_adjustments(ingredient_id, stock_quantity, previous_unit_cost, new_unit_cost, stock_value, performed_by) VALUES(?,?,?,?,?,?)');
            $q->execute([$ingredientId,$i['current_quantity'],$i['average_unit_cost'],$average,$value,$adminId]);
            $pdo->prepare('UPDATE ingredients SET average_unit_cost=? WHERE id=?')->execute([$average,$ingredientId]);
            if ($ownsTransaction) { $pdo->commit(); }
        }catch(Throwable $e){if($ownsTransaction && $pdo->inTransaction()){$pdo->rollBack();}throw $e;}
    }
}
