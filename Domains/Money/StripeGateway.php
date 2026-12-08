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
    /** Detect the installed money guard, not merely a configured gateway or an autoloadable class. */
    public static function paidGateBooted(): bool
    {
        $guard = \Paymenter\Extensions\Gateways\AeStripe\NativeMoneyGuard::class; $listener = \App\Listeners\InvoiceSettlementListener::class;
        if (!class_exists($guard,false) || !app()->bound($listener)) { return false; }
        $file = (new \ReflectionClass($guard))->getFileName();
        if ((new \ReflectionClass(app($listener)))->getFileName() !== $file) { return false; }
        foreach (app('events')->getRawListeners()['eloquent.updating: '.\App\Models\Invoice::class] ?? [] as $hook) {
            if ($hook instanceof \Closure && (new \ReflectionFunction($hook))->getFileName() === $file) { return true; }
        }
        return false;
    }
    public static function paidOwnerPresent(\App\Models\Invoice $invoice): bool
    { return Gateway::withTrashed()->where('extension','AeStripe')->useWritePdo()->exists()
        || (\Illuminate\Support\Facades\Schema::hasTable('ae_stripe_receipts')
            && \Illuminate\Support\Facades\DB::table('ae_stripe_receipts')->useWritePdo()->where('invoice_id',$invoice->id)->exists()); }
    private static function resolve(Gateway $row): object
    { return self::known($row)?ExtensionHelper::getExtension('gateway',$row->extension,$row->settings):throw new \DomainException('Unknown receipt owner.'); }
    public static function checked(Gateway $row): self
    {
        $gateway=self::resolve($row);
        foreach(['autoPayDefault','prepareReceiptReturn','withReceiptScope','allocateReceiptReturn',
            'receiptPostingFacts','receiptLedger','receiptLedgerProjection','receiptReversalProjection','lostDisputes'] as $method){
            if(!method_exists($gateway,$method)||!is_callable([$gateway,$method])){throw new \DomainException('Payment return checks are unavailable. Restore the payment gateway and reconcile the invoice before retrying.');}
        }
        return new self($gateway);
    }
    /** Only renewal clearance needs these two methods, so receipt returns keep working without them. */
    public static function clearing(Gateway $row): self
    {
        $gateway=self::resolve($row);
        foreach(['withReceiptScope','cancelInvoicePayments','invoicePaymentOpen'] as $method){
            if(!method_exists($gateway,$method)||!is_callable([$gateway,$method])){throw new \DomainException('Stripe payment owner needs review.');}
        }
        return new self($gateway);
    }
    /** Only the renewal owner needs the consent epoch and retained-debt command. */
    public static function renewal(Gateway $row): self
    {
        $gateway=self::resolve($row);
        foreach(['autoPayGeneration','chargeDomainsRenewal'] as $method){
            if(!method_exists($gateway,$method)||!is_callable([$gateway,$method])){throw new \DomainException('Stripe renewal owner needs review.');}
        }
        return new self($gateway);
    }
    public function generation($user,bool $lock): int { return $this->gateway->autoPayGeneration($user,$lock); }
    public function dispatch($invoice): void { $this->gateway->chargeDomainsRenewal($invoice); }
    /** Outside transactions: true only when no payment remains open on the invoice. False defers, even after a success. */
    public function cancel($invoice): bool { return $this->gateway->cancelInvoicePayments($invoice)===true; }
    public function open($invoice): bool { return (bool)$this->gateway->invoicePaymentOpen($invoice); }
    public function consent($user): bool { return (bool)$this->gateway->autoPayDefault($user); }
    public function prepare($invoice,$receipt): mixed { return $this->gateway->prepareReceiptReturn($invoice,$receipt); }
    public function scope($owner,$work): mixed { return $this->gateway->withReceiptScope($owner,$work); }
    public function allocate($invoice,$receipt,$key,$minor,$proof): mixed { return $this->gateway->allocateReceiptReturn($invoice,$receipt,$key,$minor,$proof); }
    public function facts($invoice,bool $locked): array { return $this->gateway->receiptPostingFacts($invoice,$locked); }
    public function ledger($invoice,bool $locked): mixed { return $locked?$this->gateway->receiptLedger($invoice):$this->gateway->receiptLedgerProjection($invoice); }
    public function reversals($invoice,$receipt): mixed { return $this->gateway->receiptReversalProjection($invoice,$receipt); }
    public static function losses(Gateway $row,int $at,string $key): array { return self::resolve($row)->lostDisputes($at,$key,100); }
}
