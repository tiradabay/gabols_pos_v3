<?php
declare(strict_types=1);
require_once __DIR__.'/GCashMerchantService.php';
require_once __DIR__.'/../Helpers/CashCheckoutAccess.php';

/** Stage 1 verification boundary; future provider verification can replace confirmManual. */
final class GCashPaymentService
{
    public static function ready(): array
    {
        if (!CashCheckoutAccess::gcashEnabled()) { throw new InvalidArgumentException('GCash payments are not activated.'); }
        return (new GCashMerchantService())->verificationInformation();
    }
    public static function review(int $orderId, int $operatorId, ?string $expectedFingerprint = null): array
    {
        self::ready();
        $pdo=get_db_connection();
        $pdo->beginTransaction();
        try {
            $order=CashierOrderService::orderForCashier($orderId,$operatorId,true);
            if ($order['status']!=='Pending') { throw new InvalidArgumentException('Only Pending orders can be checked out.'); }
            if ($order['has_unavailable_components']) { throw new InvalidArgumentException('Resolve unavailable items or add-ons before payment.'); }
            ProductPrice::assertCheckout($pdo,$order);
            $fingerprint = CashierOrderService::paymentFingerprint($order);
            if ($expectedFingerprint !== null && !hash_equals($fingerprint, $expectedFingerprint)) {
                throw new InvalidArgumentException('The amount changed before transfer. Review the updated amount before paying.');
            }
            $q=$pdo->prepare('SELECT 1 FROM cashier_payments WHERE active_order_id=?');$q->execute([$orderId]);
            if($q->fetchColumn()) { throw new InvalidArgumentException('This order already has a payment awaiting verification.'); }
            $pdo->commit();return $order;
        } catch(Throwable $e) { if($pdo->inTransaction()){$pdo->rollBack();}throw $e; }
    }
    public static function confirmManual(int $orderId,int $operatorId,string $reference,string $token,string $fingerprint):array
    {
        self::ready();
        return CashierPaymentService::payVerifiedGcash($orderId,$operatorId,$reference,$token,$fingerprint);
    }
}
