<?php
declare(strict_types=1);
require_once __DIR__ . '/ProductPrice.php';
require_once __DIR__ . '/CartRowLocks.php';

/** Pending draft repricing and explicit selection integrity. No payment or stock writes. */
final class PendingOrderIntegrity
{
    public static function cents(string $amount): int
    {
        if (!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D', $amount)) { throw new InvalidArgumentException('A saved order price is invalid.'); }
        [$whole,$fraction]=array_pad(explode('.',$amount,2),2,'');return (int)$whole*100+(int)str_pad($fraction,2,'0');
    }

    /** Read only catalog entries referenced by these bounded visible orders. */
    public static function catalogForOrders(array $orders): array
    {
        $variantIds = []; $addonIds = [];
        foreach ($orders as $order) {
            foreach ($order['items'] as $item) {
                $variantIds[(int)$item['variant_id']] = (int)$item['variant_id'];
                foreach ($item['addons'] as $addon) { $addonIds[(int)$addon['addon_id']] = (int)$addon['addon_id']; }
            }
        }
        $pdo = get_db_connection();
        $load = static function (string $sql, array $ids) use ($pdo): array {
            $rows = [];
            foreach (array_chunk(array_values($ids), 500) as $chunk) {
                $q = $pdo->prepare($sql . '(' . implode(',', array_fill(0, count($chunk), '?')) . ')');
                $q->execute($chunk);
                foreach ($q->fetchAll() as $row) { $rows[] = $row; }
            }
            return $rows;
        };
        $variants = $load('SELECT v.id,v.product_id,v.size,v.flavor,v.price,v.is_active AS variant_active,
            p.name AS product_name,p.image_path,p.is_active AS product_active,p.category_id FROM product_variants v
            LEFT JOIN products p ON p.id=v.product_id WHERE v.id IN ', $variantIds);
        $addons = $load('SELECT id,name,price,is_active FROM addons WHERE id IN ', $addonIds);
        $products = array_values(array_unique(array_column($variants, 'product_id')));
        $categories = array_values(array_unique(array_filter(array_column($variants, 'category_id'), static fn($id) => $id !== null)));
        $links = static function (string $table, string $column, array $targets) use ($pdo, $addonIds): array {
            $map = [];
            foreach (array_chunk(array_values($addonIds), 500) as $extras) {
                foreach (array_chunk($targets, 500) as $ids) {
                    $q = $pdo->prepare('SELECT addon_id,' . $column . ' FROM ' . $table . ' WHERE addon_id IN ('
                        . implode(',', array_fill(0, count($extras), '?')) . ') AND ' . $column . ' IN ('
                        . implode(',', array_fill(0, count($ids), '?')) . ')');
                    $q->execute([...$extras, ...$ids]);
                    foreach ($q->fetchAll() as $row) { $map[(int)$row['addon_id']][(int)$row[$column]] = true; }
                }
            }
            return $map;
        };
        return ['variants' => array_column($variants, null, 'id'), 'addons' => array_column($addons, null, 'id'),
            'products' => $links('addon_products', 'product_id', $products),
            'categories' => $links('addon_categories', 'category_id', $categories)];
    }

    /** Current draft prices and availability. Missing selections stay visible; nothing is written here. */
    public static function review(array $order, bool $lockCatalog = false, ?array $catalog = null): array
    {
        $pdo = get_db_connection();
        if ($lockCatalog && !$pdo->inTransaction()) { throw new LogicException('Catalog locking requires a transaction.'); }
        if (!$lockCatalog && $catalog === null) { $catalog = self::catalogForOrders([$order]); }
        $lock = $lockCatalog ? ' FOR UPDATE' : '';
        if ($lockCatalog) {
            CartRowLocks::acquire($pdo, $order['items']);
            $variant = $pdo->prepare('SELECT v.id,v.product_id,v.size,v.flavor,v.price,v.is_active AS variant_active,
                p.name AS product_name,p.image_path,p.is_active AS product_active,p.category_id FROM product_variants v
                LEFT JOIN products p ON p.id=v.product_id WHERE v.id=?' . $lock);
            $addon = $pdo->prepare('SELECT a.id,a.name,a.price,a.is_active,
                (EXISTS(SELECT 1 FROM addon_products ap WHERE ap.addon_id=a.id AND ap.product_id=?)
                 OR EXISTS(SELECT 1 FROM addon_categories ac WHERE ac.addon_id=a.id AND ac.category_id=?)) AS supported
                 FROM addons a WHERE a.id=?' . $lock);
        }
        $lines = []; $unavailable = false;
        foreach ($order['items'] as $item) {
            if ($catalog !== null && !$lockCatalog) { $current = $catalog['variants'][(int)$item['variant_id']] ?? false; }
            else { $variant->execute([$item['variant_id']]); $current = $variant->fetch(); }
            $missing = !$current || (int)$current['variant_active'] !== 1 || (int)($current['product_active'] ?? 0) !== 1;
            $price = $current ? self::cents((string)$current['price']) : 0;
            $priceInvalid = $current && !ProductPrice::isPositive((string)$current['price']);
            $warnings = [];
            if ($priceInvalid) { $warnings[] = ProductPrice::ERROR; }
            if ($missing) { $warnings[] = 'This item is no longer available. Remove or replace it before checkout.'; }
            $size = $current['size'] ?? $item['size_snapshot'];
            $flavor = $current['flavor'] ?? $item['flavor_snapshot'];
            $label = implode(' / ', array_filter([$size, $flavor], static fn($s) => $s !== '')) ?: 'Standard';
            $addons = [];
            foreach ($item['addons'] as $selected) {
                if ($catalog !== null && !$lockCatalog) {
                    $now = $catalog['addons'][(int)$selected['addon_id']] ?? false;
                    if ($now) { $now['supported'] = isset($catalog['products'][(int)$selected['addon_id']][(int)($current['product_id'] ?? 0)])
                        || (($current['category_id'] ?? null) !== null && isset($catalog['categories'][(int)$selected['addon_id']][(int)$current['category_id']])); }
                } else { $addon->execute([$current['product_id'] ?? 0, $current['category_id'] ?? null, $selected['addon_id']]); $now = $addon->fetch(); }
                $bad = !$now || (int)$now['is_active'] !== 1 || (int)$now['supported'] !== 1;
                $name = $now['name'] ?? $selected['addon_name_snapshot'];
                $addons[] = ['id'=>(int)$selected['addon_id'], 'name'=>$name,
                    'priceCents'=>$now ? self::cents((string)$now['price']) : 0, 'isSaved'=>true, 'unavailable'=>$bad];
                if ($bad) { $warnings[] = 'Unavailable add-on: ' . $name . '. Remove or replace it before checkout.'; }
                $unavailable = $unavailable || $bad;
            }
            $imagePath = $current ? $current['image_path'] : $item['product_image_snapshot'];
            $lines[] = ['saved_item_id'=>(int)$item['id'], 'variant_id'=>(int)$item['variant_id'], 'quantity'=>(int)$item['quantity'],
                'addon_ids'=>array_column($addons,'id'), 'productName'=>$current['product_name'] ?? $item['product_name_snapshot'],
                'variantLabel'=>$label, 'size'=>$size, 'flavor'=>$flavor, 'imagePath'=>$imagePath,
                'unitPriceCents'=>$price, 'addons'=>$addons, 'variantUnavailable'=>$missing, 'priceInvalid'=>(bool)$priceInvalid,
                'warnings'=>$warnings, 'saved_facts'=>true, 'imageUrl'=>$imagePath ? app_url($imagePath) : ''];
            $unavailable = $unavailable || $missing || $priceInvalid;
        }
        // Compatibility flag now means unresolved availability/configuration only, never a price difference.
        return ['items'=>$lines, 'has_changes'=>$unavailable, 'has_unavailable'=>$unavailable];
    }

    /** Pure pending projection. The approved tax rate stays attached to the draft. Paid rows are never repriced. */
    public static function currentOrder(array $order, bool $lockCatalog = false, ?array $catalog = null): array
    {
        if ($order['status'] !== 'Pending') { return $order; }
        $review = self::review($order, $lockCatalog, $catalog);
        $subtotal = 0; $maximum = 999999999999;
        if ($order['items'] === [] || count($order['items']) > 50) { throw new InvalidArgumentException('The pending order items are invalid.'); }
        foreach ($review['items'] as $index => $line) {
            $unit = $line['unitPriceCents'] + array_sum(array_column($line['addons'], 'priceCents'));
            $quantity = $line['quantity'];
            if ($quantity < 1 || $quantity > 99 || $unit > intdiv($maximum - $subtotal, $quantity)) {
                throw new InvalidArgumentException('The pending order exceeds the supported amount or quantity.');
            }
            $amount = $unit * $quantity; $subtotal += $amount;
            $item = &$order['items'][$index];
            $item['product_name_snapshot'] = $line['productName']; $item['product_image_snapshot'] = $line['imagePath'];
            $item['size_snapshot'] = $line['size']; $item['flavor_snapshot'] = $line['flavor'];
            $item['unit_price_snapshot'] = self::amount($line['unitPriceCents']); $item['line_total'] = self::amount($amount);
            foreach ($line['addons'] as $i => $extra) {
                $item['addons'][$i]['addon_name_snapshot'] = $extra['name'];
                $item['addons'][$i]['unit_price_snapshot'] = self::amount($extra['priceCents']);
            }
            unset($item);
        }
        $rate = TaxService::savedRate($order); $tax = TaxService::taxCents($subtotal, $rate);
        if ($subtotal > $maximum - $tax) { throw new InvalidArgumentException('The order total exceeds the supported amount.'); }
        $order['subtotal'] = self::amount($subtotal); $order['tax_rate'] = $rate;
        $order['tax_amount'] = self::amount($tax); $order['total'] = self::amount($subtotal + $tax);
        $order['has_unavailable_components'] = $review['has_unavailable'];
        return $order;
    }

    private static function amount(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Price changes do not invalidate selections; quantity/removal/creator/tax changes still do. */
    public static function selectionFingerprint(array $order): string
    {
        $items = [];
        foreach ($order['items'] as $item) {
            $ids = array_map('intval', array_column($item['addons'], 'addon_id')); sort($ids);
            $items[] = [(int)$item['id'], (int)$item['variant_id'], (int)$item['quantity'], $ids];
        }
        return hash('sha256', json_encode([(int)$order['id'], (int)$order['cashier_id'], TaxService::savedRate($order), $items], JSON_THROW_ON_ERROR));
    }

    private static function ids(mixed $value): array
    {
        if(!is_array($value)||!array_is_list($value)||count($value)>50)throw new InvalidArgumentException('Invalid pending-order removal actions.');
        $out=[];foreach($value as$id){$n=is_int($id)||is_string($id)?filter_var($id,FILTER_VALIDATE_INT):false;
            if($n===false||$n<1||isset($out[$n]))throw new InvalidArgumentException('Invalid pending-order removal action.');$out[$n]=$n;}
        return array_values($out);
    }

    /** Match saved IDs, never client-supplied names/prices. Every omitted saved component needs an action. */
    public static function editPlan(array $order,array $items,?array $actions): array
    {
        $old=array_column($order['items'],null,'id');$used=[];$plan=[];$removed=[];$removedAddons=[];
        if($actions!==null){
            if(!is_string($actions['fingerprint']??null)||!hash_equals(self::selectionFingerprint($order),$actions['fingerprint']))throw new InvalidArgumentException('The saved pending order changed. Reload it before editing.');
            $removed=self::ids($actions['removed_item_ids']??[]);
            $removedAddons=$actions['removed_addons']??[];
            if(!is_array($removedAddons)||count($removedAddons)>50)throw new InvalidArgumentException('Invalid pending-order add-on actions.');
            foreach($removed as$id)if(!isset($old[$id]))throw new InvalidArgumentException('A removed item does not belong to this order.');
            foreach($removedAddons as$id=>$ids){if(!isset($old[$id]))throw new InvalidArgumentException('An add-on action does not belong to this order.');$removedAddons[$id]=self::ids($ids);}
        }
        foreach($items as$item){
            $id=$item['saved_item_id']??null;
            if($id===null){
                // Compatibility for unchanged legacy clients: only an unambiguous exact selection can match.
                $candidates=[];$selected=$item['addon_ids'];sort($selected);
                foreach($old as$key=>$saved){$ids=array_map('intval',array_column($saved['addons'],'addon_id'));sort($ids);
                    if(!isset($used[$key])&&!in_array((int)$key,$removed,true)&&(int)$saved['variant_id']===$item['variant_id']&&$ids===$selected)$candidates[]=$key;}
                if(count($candidates)>1)throw new InvalidArgumentException('Reload this pending order to identify its saved lines.');
                $id=$candidates[0]??null;
            }
            if($id!==null){
                if(!isset($old[$id])||isset($used[$id])||in_array((int)$id,$removed,true)||(int)$old[$id]['variant_id']!==$item['variant_id'])throw new InvalidArgumentException('A saved line is invalid. Remove it explicitly before selecting its replacement.');
                $savedIds=array_map('intval',array_column($old[$id]['addons'],'addon_id'));
                $omitted=array_values(array_diff($savedIds,$item['addon_ids']));$declared=$removedAddons[$id]??[];sort($omitted);sort($declared);
                if($omitted!==$declared)throw new InvalidArgumentException('Saved add-ons cannot be omitted silently. Reload and explicitly remove or replace them.');
                $used[$id]=true;$plan[]=$old[$id];
            }else{$plan[]=null;}
        }
        foreach($old as$id=>$saved)if(!isset($used[$id])&&!in_array((int)$id,$removed,true))throw new InvalidArgumentException('Saved items cannot be omitted silently. Reload and explicitly remove or replace them.');
        foreach($removedAddons as$id=>$ids)if(!isset($used[$id])&&$ids!==[])throw new InvalidArgumentException('An add-on action has no retained saved item.');
        return $plan;
    }

    /** Retain row identity for explicit edits; all descriptions/prices come from the current catalog. */
    public static function retainLineIds(array $priced, array $plan): array
    {
        foreach ($priced as $index => &$item) {
            if ($plan[$index] !== null) { $item['_saved_id'] = (int)$plan[$index]['id']; }
        }
        unset($item);
        return $priced;
    }
}
