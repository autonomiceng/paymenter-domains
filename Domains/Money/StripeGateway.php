<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money;
use App\Helpers\ExtensionHelper;
use App\Models\Gateway;
/** The configured receipt owner, not a gateway capability protocol. */
final readonly class StripeGateway
{
    private function __construct(private object $gateway) {}
    public static function known(?Gateway $row): bool { return $row?->extension==='AeStripe'; }
    public static function discover(bool $deleted=true): array
    { return Gateway::query()->when($deleted,fn($q)=>$q->withTrashed())->where('extension','AeStripe')->orderBy('id')->with('settings')->limit(1)->get()->all(); }
    private static function resolve(Gateway $row): object
    { return ExtensionHelper::getExtension('gateway',$row->extension,$row->settings); }
    public static function checked(Gateway $row): self
    {
        if(!self::known($row)){throw new \DomainException('Unknown receipt owner.');}
        $gateway=self::resolve($row);
        foreach(['autoPayDefault','prepareReceiptReturn','withReceiptScope','allocateReceiptReturn','receiptReturnStatus',
            'receiptLedger','receiptLedgerProjection','receiptReversalProjection','lostDisputes'] as $method){
            if(!method_exists($gateway,$method)||!is_callable([$gateway,$method])){throw new \DomainException('Stripe receipt owner needs review.');}
        }
        return new self($gateway);
    }
    public function consent($user): bool { return (bool)$this->gateway->autoPayDefault($user); }
    public function prepare($invoice,$receipt): mixed { return $this->gateway->prepareReceiptReturn($invoice,$receipt); }
    public function scope($owner,$work): mixed { return $this->gateway->withReceiptScope($owner,$work); }
    public function allocate($invoice,$receipt,$key,$minor,$proof): mixed { return $this->gateway->allocateReceiptReturn($invoice,$receipt,$key,$minor,$proof); }
    public function status($invoice,$receipt,$key): mixed { return $this->gateway->receiptReturnStatus($invoice,$receipt,$key); }
    public function ledger($invoice,bool $locked): mixed { return $locked?$this->gateway->receiptLedger($invoice):$this->gateway->receiptLedgerProjection($invoice); }
    public function reversals($invoice,$receipt): mixed { return $this->gateway->receiptReversalProjection($invoice,$receipt); }
    public static function losses(Gateway $row,int $at,string $key): array { return self::resolve($row)->lostDisputes($at,$key,100); }
}
