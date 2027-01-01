<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money;
use App\Helpers\ExtensionHelper;
use App\Models\{Gateway, Invoice, User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\{AeStripe, Contracts\ReceiptOwner, Contracts\RenewalCalendar, ReceiptPresence};
/** The configured receipt owner, not a gateway capability protocol. */
final readonly class StripeGateway
{
    /** AE install-history identities (ReceiptPresence::GATEWAY_EXTENSION, INSTALL_MIGRATION), read when AE source is missing. */
    public const EXTENSION='AeStripe', INSTALL_MIGRATION='2026_10_22_000001_create_ae_stripe_payment_fees';
    private function __construct(private ReceiptOwner $gateway) {}
    public static function known(?Gateway $row): bool { return $row?->extension===self::EXTENSION; }
    public static function discover(bool $deleted=true): array
    { return Gateway::query()->when($deleted,fn($q)=>$q->withTrashed())->where('extension',self::EXTENSION)->orderBy('id')->with('settings')->limit(1)->get()->all(); }
    /** Only unpaid closure and replacement may disregard a deleted gateway whose code has also been removed. */
    public static function clearanceRow(): ?Gateway
    {
        $row = self::discover()[0] ?? null;
        if ($row?->trashed() && !interface_exists(ReceiptOwner::class) && !class_exists(AeStripe::class)) {
            // A later installation, even disabled, still needs its payment records checked.
            return self::discover(false)[0] ?? null;
        }
        return $row;
    }
    /** AE's own check of its live settlement listener and invoice hook. False when AE source is missing. */
    public static function paidGateBooted(): bool
    { return class_exists(ReceiptPresence::class) && ReceiptPresence::settlementGuardActive(); }
    /** Why native-only Paid must wait for AE, or null when no AE gateway or receipt exists. */
    public static function paidOwnerRefusal(Invoice $invoice): ?string
    {
        try { return Gateway::withTrashed()->where('extension',self::EXTENSION)->useWritePdo()->exists() || self::receipts($invoice)
            ? 'AE Stripe’s payment checks aren’t running. Get them working, compare the invoice’s payments with Stripe, then try again.' : null; }
        catch (\DomainException $refused) { return $refused->getMessage(); }
    }
    /** AE receipts on an invoice with no AE gateway row, even deleted. False only when AE holds none or was provably never installed; missing AE refuses and a database error leaves. */
    public static function receipts(Invoice $invoice, bool $locked=false): bool { return self::receiptReader()($invoice,$locked); }
    /** receipts() for many invoices: without AE source, one install-history read answers them all. */
    public static function receiptReader(): \Closure
    {
        if (class_exists(ReceiptPresence::class)) { return fn(Invoice $invoice,bool $locked=false): bool=>ReceiptPresence::hasForInvoice($invoice,locked: $locked); }
        return DB::table('migrations')->useWritePdo()->where('migration',self::INSTALL_MIGRATION)->exists() ? throw new \DomainException(
            "Card payment records can't be read because the card gateway is missing. Restore it, then reconcile the invoice before retrying.") : fn(): bool=>false;
    }
    /** The configured AE gateway, typed by AE's published contract. Any other gateway, or AE source missing, throws. */
    public static function checked(Gateway $row): self
    {
        // Without AE's source Paymenter throws its own "not found" error, so check the contract first. That is a failed read, not a refusal.
        $gateway=self::known($row)&&interface_exists(ReceiptOwner::class)?ExtensionHelper::getExtension('gateway',$row->extension,$row->settings):null;
        return $gateway instanceof ReceiptOwner ? new self($gateway)
            : throw new \RuntimeException('Payment return checks are unavailable. Restore the payment gateway and reconcile the invoice before retrying.');
    }
    /** A gateway without due-date collection keeps its immediate dispatch. */
    public function timing(Invoice $invoice): ?array
    { return method_exists($this->gateway,'autoPayTiming') ? $this->gateway->autoPayTiming($invoice) : null; }
    public function takesPayments(): bool { return $this->gateway->supportsBillingAgreements(); }
    /** Agreement id => whether the card is locally verified and usable. No contact with Stripe. */
    public function verifiedMethods(User $user, iterable $agreements): array
    {
        if (!method_exists($this->gateway,'savedCards')) { return []; }
        return array_map(static fn($card) => ($card['usable'] ?? false) && isset($card['identity']),
            $this->gateway->savedCards($user, $agreements));
    }
    public function generation($user): int { return $this->gateway->autoPayGeneration($user); }
    public function dispatch($invoice): void { $this->gateway->chargeDomainsRenewal($invoice); }
    /** Outside transactions: true only when no payment remains open on the invoice. False defers, even after a success. */
    public function cancel($invoice): bool { return $this->gateway->cancelInvoicePayments($invoice); }
    public function open($invoice): bool { return $this->gateway->invoicePaymentOpen($invoice); }
    public function consent($user): bool { return (bool)$this->gateway->autoPayDefault($user); }
    public function scope($owner,$work): mixed { return $this->gateway->withReceiptScope($owner,$work); }
    public function allocate($invoice,$receipt,$key,$minor): mixed { return $this->gateway->allocateReceiptReturn($invoice,$receipt,$key,$minor); }
    public const REFUND_UNAVAILABLE = 'Staff refunds are unavailable. Restore a compatible AE Stripe gateway, then refresh the invoice.';
    public function refundPayment(Invoice $invoice,int $paymentId,string $key,int $minor,string $reason): array
    {
        // Older installations may load a ReceiptOwner version without this command.
        if (!method_exists($this->gateway,'refundPayment')) {
            throw new \DomainException(self::REFUND_UNAVAILABLE);
        }
        return $this->gateway->refundPayment($invoice,$paymentId,$key,$minor,$reason);
    }
    public function facts($invoice,bool $locked): array { return $this->gateway->receiptPostingFacts($invoice,$locked); }
    public function ledger($invoice,bool $locked): mixed { return $locked?$this->gateway->receiptLedger($invoice):$this->gateway->receiptLedgerProjection($invoice); }
    /** facts() and ledger() of many invoices by invoice id and disputes() of many customers by user id, unlocked, in reads that
     * do not grow with the lists. A list read the installed AE Stripe lacks is left out. */
    public static function lists(?Gateway $row,iterable $invoices,iterable $owners): array
    {
        $gateway=$row?self::checked($row)->gateway:null;if(!$gateway){return [];}
        return (method_exists($gateway,'receiptPostingFactsFor')&&method_exists($gateway,'receiptLedgerProjectionFor')
            ?['facts'=>$gateway->receiptPostingFactsFor($invoices),'ledger'=>$gateway->receiptLedgerProjectionFor($invoices)]:[])
            +(method_exists($gateway,'accountDisputesFor')?['disputes'=>$gateway->accountDisputesFor($owners)]:[]);
    }
    public function reversals($invoice,$receipt): mixed { return $this->gateway->receiptReversalProjection($invoice,$receipt); }
    /** The installed gateway, null without one. An older pair may lack one of the reads below. */
    private static function installed(): ?ReceiptOwner { return ($row=self::discover()[0]??null)?self::checked($row)->gateway:null; }
    /** Null when the installed pair lacks the account dispute read; no gateway means no disputes. */
    public static function disputes(User $owner): ?array
    { $gateway=self::installed();return $gateway===null?[]:(method_exists($gateway,'accountDisputes')?$gateway->accountDisputes($owner):null); }
    /** Hosting the account's disputes keep suspended. An older pair without this read names none.
     * @return list<int> service ids */
    public static function heldServices(User $owner): array
    { $gateway=self::installed();return $gateway&&method_exists($gateway,'heldServiceIds')?$gateway->heldServiceIds($owner):[]; }
    /** The state of a sent card payment awaiting its outcome, read locally. */
    public function awaitedPayment(Invoice $invoice): ?string
    {
        if (!method_exists($this->gateway, 'cardPaymentBlocks')) {
            if ($this->open($invoice)) { throw new \DomainException('The gateway cannot report the state of an open payment.'); }
            return null;
        }
        $blocks = $this->gateway->cardPaymentBlocks([$invoice]);
        $state = $blocks['waiting'][$invoice->id] ?? null;
        return $state === 'checking' && isset($blocks['refused'][$invoice->id]) ? 'reviewing' : $state;
    }

    /** Whether the gateway still plans to charge this open invoice: false once it won't, null when it has no answer. */
    public static function covers(Invoice $invoice): ?bool
    { $gateway=self::installed();return $gateway&&method_exists($gateway,'autoPayCoversInvoice')?$gateway->autoPayCoversInvoice($invoice):null; }
    /** Whether the gateway takes no payments now. It then covers no invoice, and a try it still plans looks like one it gave up. */
    public static function paused(): bool
    { $gateway=self::installed();return $gateway!==null&&!$gateway->supportsBillingAgreements(); }
    /** Whether the gateway names the day of a first charge. One that does promises nothing while it names none. */
    public static function dates(): bool
    { $gateway=self::installed();return $gateway!==null&&method_exists($gateway,'autoPayFirstCharge'); }
    /** A saved grant alone cannot promise collection. Ask for the first charge or the next retry. */
    private static function schedule(Invoice $invoice): array|int|null
    {
        $gateway = self::installed();
        if (!$gateway) { return null; }
        if (method_exists($gateway,'autoPayFirstCharge') && ($first = $gateway->autoPayFirstCharge($invoice))) { return $first; }
        return method_exists($gateway,'autoPayRetryAt') ? $gateway->autoPayRetryAt($invoice) : null;
    }
    /** A checked cancellation shows the scheduled debit that ends with this invoice. */
    public static function scheduledCharge(Invoice $invoice): ?array
    {
        $when = self::schedule($invoice);
        return $when ? ['at'=>is_array($when) ? $when['first_at'] : $when, 'retry'=>is_int($when)] : null;
    }
    public static function collection(Invoice $invoice): ?array
    {
        $when = self::schedule($invoice);
        if (is_array($when)) { return ['day'=>$when['day'],'retry'=>false,'charge'=>$when]; }
        return $when ? ['retry_day'=>self::customerTime($invoice,$when)->format('Y-m-d'),'retry'=>true] : null;
    }
    /** The host's invoice calendar also owns retries and payment deadlines. Keep UTC on hosts without it. */
    public static function customerTime(Invoice $invoice, int $at): \DateTimeImmutable
    {
        $instant = new \DateTimeImmutable('@'.$at);
        $calendar = app()->bound(RenewalCalendar::class) ? app(RenewalCalendar::class) : null;
        return $instant->setTimezone(new \DateTimeZone($calendar?->timeZone($invoice) ?? 'UTC'));
    }
    public static function disputeReadAvailable(): bool
    {
        try { $row=self::discover()[0]??null;return !$row||method_exists(self::checked($row)->gateway,'accountDisputes'); }
        catch (\Exception) { return false; }
    }
    public static function losses(Gateway $row,int $at,string $key): array { return self::checked($row)->gateway->lostDisputes($at,$key,100); }
}
