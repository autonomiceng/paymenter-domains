<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. The offline card a staff refund returns money to.
declare(strict_types=1);
require __DIR__.'/money-receipt.php';
use App\Models\{Gateway, Invoice};
class StaffCard extends MoneyReceiptGateway
{
    public static bool $wrongAmount = false;
    public static int $requests = 0;
    public function receiptPostingFacts(Invoice $invoice,bool $locked=false): array
    {
        $facts=parent::receiptPostingFacts($invoice,$locked);
        foreach ($facts['receipts'] as &$r) {
            $r['refundable_minor']=$r['hold']?0:$r['gross']-$r['actual'];
            $r['refund_refusal']=null;
        }
        return $facts;
    }
    public function refundPayment(Invoice $invoice,int $transactionId,string $key,int $minor,string $reason): array
    {
        self::$requests++;
        return parent::refundPayment($invoice,$transactionId,$key,$minor+(int)self::$wrongAmount,$reason);
    }
}
class_alias(StaffCard::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
$card=Gateway::create(['extension'=>'AeStripe','name'=>'Offline card','type'=>'gateway','enabled'=>true]);
StaffCard::$lost=false;
