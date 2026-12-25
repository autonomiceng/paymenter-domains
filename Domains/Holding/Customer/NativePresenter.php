<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Customer;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionRetryProof, OperationEvent};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Presentation\{CustomerValues, DomainListRow, Fact};
use App\Models\{CartItem,Invoice,Service,User};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,NativeIntent,Operation};
use Paymenter\Extensions\Servers\Domains\{Money\InvoiceMoney, Money\MoneyDisplay, Money\Returns\ReturnOutcome, Presentation\InvoiceOutcome, Presentation\OwnedDomain};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{AcquisitionLateMoney, PayCheck, UnpaidAcquisitionProof};
use Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryInvoices;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{HolderPricing, NativeCatalogue, PricingRule};
/** Read-only ownership-scoped adapter for themes. No provider I/O, locks or cached actor state. */
final readonly class NativePresenter
{
    public function __construct(private OwnedDomains $owned,private NativeCatalogue $catalogue,private HolderPricing $prices) {}
    public function service(User $owner,int $serviceId): ?OwnedDomain { return $this->services($owner,[$serviceId])[$serviceId]??null; }
    /** Bounded batch keyed by native service ID. Both native and ledger ownership must match. */
    public function services(User $owner,array $ids): array
    {
        if(count($ids)>250){throw new \InvalidArgumentException('At most 250 services per batch.');}
        $result=[];$domains=Domain::whereIn('service_id',$ids)->where('user_id',$owner->id)->whereHas('service',fn($q)=>$q->where('user_id',$owner->id))
            ->with(['service.cancellation','service.user','service.billingAgreement.gateway'])->get()->keyBy('id');
        foreach($this->owned->pages($domains) as $id=>$dto){$d=$domains[$id];
                // Service rows offer setup only when the order waits for it. An optional nameserver choice stays on the domain page,
                // so a paid registration that goes ahead on its own reads as pending, not as waiting for the customer.
                $actions=\Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::optionalSetup($dto)?array_diff_key($dto->actions,['setup'=>true]):$dto->actions;
                $result[(int)$d->service_id]=new OwnedDomain(...[...get_object_vars($dto),'actions'=>$actions,'serviceStatus'=>$d->service->status==='cancelled'?'Cancelled':null]);}
        return $result;
    }
    /** Ownership-checked registration summaries keyed by native service ID. */
    public function domainSummaries(User $owner,array $serviceIds): array
    { return (new DomainSummaries())->services($owner,$serviceIds); }
    /** Current rows of the owner's Domains list, keyed by domain ID. No domain pages or registrar reads. */
    public function listed(User $owner): array
    {
        $rows = [];
        foreach ((new DomainSummaries)->listed($owner, app(Clock::class)->now()->getTimestamp()) as $key => $domain) {
            if (!DomainListRow::current($domain)) { continue; }
            $id = (int) substr($key, strlen('managed:'));
            $status = CustomerValues::status($domain->statusState, $domain->statusReason);
            $expires = DomainListRow::expires($domain);
            $day = Fact::day($domain->expiry);
            $missing = $expires['missing'] ? CustomerValues::unread($expires['cause'], $expires['calm'] ?? false) : null;
            $rows[$id] = [
                'id' => $id, 'name' => $domain->name, 'url' => $domain->urls['detail'], 'demo' => $domain->demo, 'testEnvironment' => $domain->testEnvironment,
                'status' => $status ? ['key' => $status->state->value, 'label' => $status->word, 'tone' => $status->tone->value] : null,
                'expires' => ['day' => $day?->datetime, 'text' => $day?->text ?? $missing?->word ?? $expires['value'] ?? null,
                    'tone' => $missing?->tone->value ?? $expires['tone'] ?? null, 'note' => $missing?->sub ?? $expires['note'] ?? null,
                    'daysLeft' => $domain->daysLeft],
            ];
        }
        return $rows;
    }
    /** Exact invoice-item binding; a current service alone cannot impersonate an issued domain line. */
    public function invoice(User $owner,int $invoiceId): array
    {
        $invoice=Invoice::find($invoiceId);if($invoice?->currency_code!=='USD'){return [];}
        $ops=$this->boundLines($owner,$invoice);$dtos=$this->services($owner,array_unique(array_map(fn(Operation $op)=>(int)$op->service_id,$ops)));$result=[];
        foreach($ops as $itemId=>$op){$dto=$dtos[(int)$op->service_id]??null;if(!$dto){continue;}
            if($op->action!=='renew'||$invoice->status!=='pending'||($dto->renewNow['invoice']??null)!==route('invoices.show',$invoice)){
                $dto=new OwnedDomain(...[...get_object_vars($dto),'renewalDue'=>null,'renewalPastDue'=>false]);
            }
            $result[$itemId]=$dto;
        }
        return $result;
    }
    /** The customer's History of each domain bound to the owner's invoice, keyed by invoice item ID. It reads every request, so invoice() leaves it out. */
    public function invoiceHistory(User $owner,int $invoiceId): array
    {
        $ops=$this->boundLines($owner,Invoice::find($invoiceId));
        $domains=Domain::whereIn('service_id',array_map(fn(Operation $op)=>(int)$op->service_id,$ops))->where('user_id',$owner->id)->get()->keyBy('service_id');
        return array_map(fn(Operation $op)=>($d=$domains->get($op->service_id))===null?[]:OwnedDomains::history($d),$ops);
    }
    /** Native service ID of each domain line bound to the owner's invoice, keyed by invoice item ID. */
    public function invoiceServices(User $owner,int $invoiceId): array
    { return array_map(fn(Operation $op)=>(int)$op->service_id,$this->boundLines($owner,Invoice::find($invoiceId))); }
    /** Operations bound to an issued line of the owner's invoice, keyed by invoice item ID; holding, service and authority must all match. */
    private function boundLines(User $owner,?Invoice $invoice): array
    {
        if(!$invoice||(int)$invoice->user_id!==(int)$owner->id){return [];}
        $items=\App\Models\InvoiceItem::where('invoice_id',$invoice->id)->get()->keyBy('id');$bound=[];
        $ops=Operation::where('invoice_id',$invoice->id)->whereIn('invoice_item_id',$items->keys())->with('item')->orderBy('id')->limit(250)->get();
        foreach($ops as $op){if(isset($items[$op->invoice_item_id])&&$this->line($items[$op->invoice_item_id],$op)
                &&Domain::whereKey($op->domain_id)->where('service_id',$op->service_id)->where('user_id',$owner->id)->whereHas('service',fn($q)=>$q->where('user_id',$owner->id))
                    ->where('server_id',$op->server_id)->where('registrar_key',$op->registrar_key)->where('account_fingerprint',$op->account_fingerprint)->where('authority_generation',$op->authority_generation)->exists()){
                $bound[(int)$op->invoice_item_id]=$op;
            }}
        return $bound;
    }
    /** The closed-order notice for the owner's cancelled invoice, for its page (PayCheck::closedOrder). */
    public function closedOrder(User $owner,Invoice $invoice): ?array { return PayCheck::closedOrder($owner,$invoice); }
    /** Closed line facts are available at Paid/afterCommit, before any money-return sweep. */
    public function invoiceOutcome(User $owner,int $invoiceId): ?InvoiceOutcome
    {
        $invoice=Invoice::whereKey($invoiceId)->where('user_id',$owner->id)->first();if($invoice?->currency_code!=='USD'){return null;}
        $items=$invoice->items()->get()->keyBy('id');$closed=[];$lines=[];$pending=false;
        $ops=Operation::where('invoice_id',$invoiceId)->where(fn($q)=>$q->whereIn('safe_code',
            ['renewal_cancelled_unpaid',FundsWaits::RENEWAL_CLOSED,UnpaidAcquisitionProof::CODE])->orWhereIn('action',['register','transfer']))->with(['item','domain.service.order','domain.service.cancellation'])->orderBy('id')->limit(251)->get();
        if($ops->count()>250){throw new \DomainException('Invoice domain history needs review.');}
        $renewals=RenewalAttempt::loaded($ops->where('action','renew'));
        foreach($ops as $op){
            $d=$op->domain;$item=$items[$op->invoice_item_id]??null;
            if(!$d||(int)$d->user_id!==(int)$owner->id||(int)$d->service?->user_id!==(int)$owner->id
                ||(int)$d->service?->order?->user_id!==(int)$owner->id||!$item||!$this->line($item,$op)){continue;}
            if($op->waiver_note_id!==null){
                // An unreadable record keeps the line; outcomeMoney then says pending.
                try{$projection??=InvoiceMoney::project($invoice);}catch(\Exception){$projection=[];}
                if(AcquisitionLateMoney::paidOtherLines($op,$projection)){continue;}
            }
            $terminal=$this->closedLine($op,$d,$renewals[$op->id]??null);$native=!$terminal&&$this->nativeAcquisitionClosed($op,$d);
            if(!$terminal&&!$native){continue;}
            $pending=$pending||$native;$closed[]=$op;$lines[]=['kind'=>$native?UnpaidAcquisitionProof::CODE:$op->safe_code,'domain'=>$d->domain];
        }
        if(!$closed){return null;}
        [$money,$amount]=$pending?['pending',null]:$this->outcomeMoney($closed,$invoice);
        $kinds=array_unique(array_column($lines,'kind'));
        return new InvoiceOutcome(count($kinds)===1?reset($kinds):'mixed',$money,$amount,array_values(array_unique(array_column($lines,'domain'))),$lines);
    }
    /** An unfinished native cancellation counts only while a retained lifecycle fence prevents the unsent purchase. */
    private function nativeAcquisitionClosed(Operation $op,Domain $d): bool
    {
        if(!in_array($op->action,['register','transfer'],true)||!in_array($op->state,OperationEvent::UNSENT,true)
            ||$op->funding_basis!=='paid_invoice'||$op->domain_id!==$d->id||$op->service_id!==$d->service_id
            ||$op->authority_generation!==$d->authority_generation||$op->account_fingerprint!==$d->account_fingerprint
            ||!in_array($d->status,[...Domain::PENDING,'cancelled'],true)
            ||$d->provider_domain_id!==null||$d->provider_expires_at!==null
            ||!AcquisitionRetryProof::virgin($op)||$op->completed_at!==null||$op->closeAuthority()!==null){return false;}
        if($d->service->status==='cancelled'||$d->service->cancellation){return true;}
        $intent=NativeIntent::where('service_id',$op->service_id)->value('kind');
        return $intent==='cancellation'||($intent!==null&&isset($op->policy['native_acquisition_closure']));
    }
    /** Historical display follows the issued operation, even after the domain moves to another authority. No refund authority is granted. */
    private function closedLine(Operation $op,Domain $d,?RenewalAttempt $renewal=null): bool
    {
        if($op->state!=='rejected'||!$op->completed_at||$op->funding_basis!=='paid_invoice'||$op->domain_id!==$d->id||$op->service_id!==$d->service_id
            ||$op->authority_generation<1||$op->provider_order_id!==null||$op->confirmed_expires_at!==null
            ||array_intersect(array_keys($op->cost??[]),['actual','execution'])||array_key_exists('dispatch_attempted_at',$op->policy??[])){return false;}
        // A renewal closure is read through the renewal attempt facts: closed unsent before any seal, for this generation and invoice.
        if($op->action==='renew'){return ($renewal??RenewalAttempt::of($op))->closedBeforeSeal($op);}
        return in_array($op->action,['register','transfer'],true) && $op->safe_code===UnpaidAcquisitionProof::CODE
            && OperationTerminalProof::acquisitionAuditMatches($op, 'unpaid_closed', UnpaidAcquisitionProof::terminalEvidence($op)) === true;
    }
    /** Return states come from the one outcome read over the owner's plain ledger, read once per invoice. A missing row stays pending, never assumed credit. */
    private function outcomeMoney(array $ops,Invoice $invoice): array
    {
        $minor=0;$states=[];$covered=[];$money=null;
        foreach($ops as $op){
            // An unreadable money record is under review: pending with no total.
            $outcome=ReturnOutcome::of($op,$money);if($outcome->problem){return ['pending',null];}
            $minor+=$outcome->amount();
            foreach($outcome->plans as $p){
                foreach($p['payments']??[] as $payment){$covered[$payment['id']]=($covered[$payment['id']]??0)+max(0,$payment['amount_minor']);}
                if(($p['to']??null)==='account_credit'){$states[]='credit';continue;}
                if($p['bridge_minor']>0){$states[]='credit';}
            }
            foreach($outcome->states() as $state){$states[]=match($state){'refunded'=>'returned','credited'=>'credit',default=>'pending'};}
        }
        foreach($invoice->transactions()->where('status',\App\Enums\InvoiceTransactionStatus::Succeeded)->get() as $row){
            if(PricingRule::minor($row->amount)>($covered[$row->id]??0)){$states[]='pending';}
        }
        $states=array_unique($states);
        $money=!$states||in_array('pending',$states,true)?'pending':(count($states)===1?reset($states):'mixed');
        return [$money,$minor>0?MoneyDisplay::charge($minor):null];
    }
    private function line(\App\Models\InvoiceItem $item,Operation $op): bool
    {
        $service=$item->reference_type===(new Service)->getMorphClass()&&(int)$item->reference_id===(int)$op->service_id;
        $retained=$op->action==='renew'&&$item->reference_type===null&&$item->reference_id===null;
        if($op->funding_basis==='complimentary'){return ($service||$retained)&&ComplimentaryInvoices::receipt($op,$item->invoice,$item,$item->invoice->items,$item->invoice->transactions);}
        try{return ($service||$retained)&&(string)$item->quantity==='1'&&PricingRule::minor($op->amount)>0;}catch(\Exception){return false;}
    }
    /** Neutral owner-scoped edit target; no receipt or provider identity enters the URL. */
    public function checkout(User $owner,CartItem $item): ?array
    {
        if((int)$item->cart->user_id!==(int)$owner->id){return null;}
        $mapping=$this->catalogue->mapping($item->product,$item->plan);if(!$mapping){return null;}
        $name=$item->checkout_config['domain']??null;
        try{$name=\Paymenter\Extensions\Servers\Domains\Registrars\Contract\CanonicalName::parse((string)$name,[$mapping['tld']->tld])['domain'];}catch(\Throwable){return null;}
        $renewal=null;$t=$mapping['tld'];
        try{$price=$this->prices->renewal(new Domain(['server_id'=>$t->server_id,'registrar_key'=>$t->registrar_key,'account_fingerprint'=>$t->account_fingerprint,'tld'=>$t->tld]),'USD',app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now());$renewal=MoneyDisplay::perYear(MoneyDisplay::charge($price->retail));}catch(\Throwable){}
        return ['name'=>$name,'action'=>$mapping['action']==='transfer'?'Transfer':'Registration','years'=>$mapping['term'],
            'renewalPrice'=>$renewal,'editUrl'=>route('domains.cart.edit',['item'=>$item->id])];
    }
}
