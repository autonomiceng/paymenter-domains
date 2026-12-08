<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money;
use App\Helpers\ExtensionHelper;
use App\Models\{Gateway, Invoice};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\ReceiptPresence;
/** The configured receipt owner, not a gateway capability protocol. */
final readonly class StripeGateway
{
    /** AE install-history identities (ReceiptPresence::GATEWAY_EXTENSION, INSTALL_MIGRATION), read when AE source is missing. */
    public const EXTENSION='AeStripe', INSTALL_MIGRATION='2026_10_22_000001_create_ae_stripe_payment_fees';
    private function __construct(private object $gateway) {}
    public static function known(?Gateway $row): bool { return $row?->extension===self::EXTENSION; }
    public static function discover(bool $deleted=true): array
    { return Gateway::query()->when($deleted,fn($q)=>$q->withTrashed())->where('extension',self::EXTENSION)->orderBy('id')->with('settings')->limit(1)->get()->all(); }
    /** AE's own check of its live settlement listener and invoice hook. False when AE source is missing. */
    public static function paidGateBooted(): bool
    { return class_exists(ReceiptPresence::class) && ReceiptPresence::settlementGuardActive(); }
    /** Why native-only Paid must wait for AE, or null when no AE gateway or receipt exists. */
    public static function paidOwnerRefusal(Invoice $invoice): ?string
    {
        try { return Gateway::withTrashed()->where('extension',self::EXTENSION)->useWritePdo()->exists() || self::receipts($invoice)
            ? 'Payment return checks are unavailable. Restore the payment gateway and reconcile the invoice before trying again.' : null; }
        catch (\DomainException $refused) { return $refused->getMessage(); }
    }
    /** AE receipts on an invoice with no AE gateway row, even deleted. False only when AE holds none or was provably never installed; missing or unreadable AE refuses. */
    public static function receipts(Invoice $invoice, bool $locked=false): bool { return self::receiptReader()($invoice,$locked); }
    /** receipts() for many invoices: without AE source, one install-history read answers them all. */
    public static function receiptReader(): \Closure
    {
        if (class_exists(ReceiptPresence::class)) { return fn(Invoice $invoice,bool $locked=false): bool=>self::readable(fn()=>ReceiptPresence::hasForInvoice($invoice,locked: $locked)); }
        return self::readable(fn()=>DB::table('migrations')->useWritePdo()->where('migration',self::INSTALL_MIGRATION)->exists()) ? throw new \DomainException(
            "Card payment records can't be read because the card gateway is missing. Restore it, then reconcile the invoice before retrying.") : fn(): bool=>false;
    }
    private static function readable(\Closure $read): bool
    {
        try { return $read(); } catch (\Illuminate\Database\QueryException|\PDOException $error) {
            throw new \DomainException('Card payment records could not be read. Restore database access and reconcile the invoice before retrying.',0,$error);
        }
    }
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
