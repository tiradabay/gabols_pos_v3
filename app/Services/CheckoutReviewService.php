<?php
declare(strict_types=1);
require_once __DIR__.'/TransactionRetry.php';

/** Read-only, current locked validation before offering a changed-total acknowledgement. */
final class CheckoutReviewService
{
    public static function availableOrder(int $orderId, int $operatorId): array
    {
        $pdo=get_db_connection();
        return TransactionRetry::run($pdo, static function() use($pdo,$orderId,$operatorId): array {
            $pdo->beginTransaction();
            try {
                $order=CashierOrderService::orderForCashier($orderId,$operatorId,true);
                if($order['status']!=='Pending'){throw new InvalidArgumentException('Only Pending orders can be checked out.');}
                ProductPrice::assertCheckout($pdo,$order);
                if($order['has_unavailable_components']){throw new InvalidArgumentException('Resolve unavailable items or add-ons before payment.');}
                $items=array_map(static fn(array $i): array => ['variant_id'=>$i['variant_id'],'quantity'=>$i['quantity'],
                    'addon_ids'=>array_map('intval',array_column($i['addons'],'addon_id'))],$order['items']);
                StockAvailabilityService::validateOrderItems($items,$pdo);
                $pdo->commit();return $order;
            }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        });
    }
}
