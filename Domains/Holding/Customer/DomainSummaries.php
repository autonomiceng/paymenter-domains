<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Customer;
use App\Models\{User,Service};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations;
use Paymenter\Extensions\Servers\Domains\{Money\MoneyDisplay, Presentation\DomainSummary, Presentation\Missing, Renewal\BillingCalendar};
use Paymenter\Extensions\Servers\Domains\Support\DemoData;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop;
use Paymenter\Extensions\Servers\Domains\Staff\Access\AccountPageReads;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationProjection;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts;
/** Batched local projection. No transport, writes, locks, lazy model relations or actor cache. */
final class DomainSummaries
{
    public function one(User $owner,int $id,?int $now=null,?DomainStateInputs $inputs=null): ?DomainSummary
    { return $this->batch($owner,[$id],$now,$inputs)['managed:'.$id]??null; }
    public function services(User $owner,array $ids,?int $now=null): array
    {
        if (count($ids)>250) { throw new \InvalidArgumentException('At most 250 services per batch.'); }
        $native=Service::whereIn('id',$ids)->where('user_id',$owner->id)->whereHas('order',fn($q)=>$q->where('user_id',$owner->id))->pluck('id')->all();
        $domains=Domain::where('user_id',$owner->id)->whereIn('service_id',$native)->pluck('id','service_id')->all();
        $dtos=$this->batch($owner,array_values($domains),$now);$out=[];
        foreach ($domains as $service=>$id) { if (isset($dtos['managed:'.$id])) { $out[$service]=$dtos['managed:'.$id]; } }
        return $out;
    }
    public function listed(User $owner,int $now): array
    {
        $base=Domain::where('user_id',$owner->id)->nativeOwner($owner->id);$rows=[];
        foreach ((clone $base)->pluck('id')->chunk(250) as $ids) { $rows+=$this->batch($owner,$ids->all(),$now); }
        return array_filter($rows,fn($row)=>!$row->abandoned && !$row->neverPaidOrder());
    }
    /** $inputs: the page's own reader of these domains. */
    public function batch(User $owner,array $domainIds,?int $now=null,?DomainStateInputs $inputs=null): array
    { return AccountPageReads::during(fn()=>$this->rows($owner,$domainIds,$now,$inputs)); }
    private function rows(User $owner,array $domainIds,?int $now,?DomainStateInputs $inputs): array
    {
        $domainIds=array_unique($domainIds);
        if (count($domainIds)>250) { throw new \InvalidArgumentException('At most 250 domains per batch.'); }
        if (!$domainIds) { return []; }
        $now??=app(Clock::class)->now()->getTimestamp();
        $domains=Domain::where('user_id',$owner->id)->whereIn('id',$domainIds)->nativeOwner($owner->id)->get()->keyBy('id')->all();
        $services=Service::with('user')->whereIn('id',array_map(fn($d)=>$d->service_id,$domains))->where('user_id',$owner->id)->get()->keyBy('id')->all();
        // Status, order and renewal: the same projection the domain page reads, loaded once for the batch.
        // Billing issues renewals on the clock's own date, so the projection and the billing dates below use the clock's time zone, as the domain page does.
        $inputs??=DomainStateInputs::load($domains,$services);$at=(new \DateTimeImmutable('@'.$now))->setTimezone(app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now()->getTimezone());
        $out=[];
        foreach ($domains as $id=>$t) {
            $states=[];$invoiceCancelled=false;
            $expiry=null;$precision=null;$source=null;$order=[];$due=null;$price=null;$off=false;$reminderOff=false;$projected=false;$invoiceMissing=false;$invoiceOverdue=false;$invoicePaid=false;$invoiceReview=false;$renewalClosed=false;$goes=null;$issue=null;$waits=null;
            $state=DomainStates::project($t,$inputs,$at);$op=$state->acquisition;
            $pending=$t->adoptionPending();$registration='domain.registration.'.($pending?'unknown':(in_array($t->status,['active','expired','grace','redemption'],true)?'platform':'unknown'));
            $states[]=$pending?'adopt.pending':match($t->status){'active'=>$state->daysLeft===null?'domain.review':($state->daysLeft<0?($state->status[0]==='redemption'?'domain.redemption':'domain.expired'):'domain.active'),'expired','grace'=>'domain.expired','redemption'=>'domain.redemption','registration_pending'=>'domain.pending','transfer_pending'=>'domain.transfer','cancelled'=>'domain.cancelled',default=>'domain.review'};
            if (!$pending) { $expiry=$t->provider_expires_at?->format('Y-m-d');$precision=$expiry?'date':null;$source=$expiry?'Confirmed registration':null; }
            if(!$pending && $op && (int)$op->service_id===(int)$t->service_id && (int)$op->server_id===(int)$t->server_id && $op->registrar_key===$t->registrar_key){if(Operations::waitsForPayment($op)){$states=['domain.awaiting_payment'];}elseif(\Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus::needsStaff($op->state,$op->safe_code)){$states=[$op->action==='register' && !in_array($op->safe_code,['contact_details_required','transfer_setup_review_required','nameservers_required'],true)?'domain.processing':'domain.review'];}}
            $s=$services[$t->service_id];$off=$state->renewalOff;
            $reminderOff=RenewalStop::adopted($state->stops);
            if ($t->provenance==='adopted') { $states[]='adopt.provenance'; }
            if ($state->stops['policy']===null) { $states[]='domain.review'; } elseif ($off && !$pending) { $states[]='adopt.renewal_off'; }
            if (!$pending) { try { if ($s->currency_code==='USD') { $price=MoneyDisplay::charge($inputs->price($t,$s,(new \DateTimeImmutable)->setTimestamp($now))); } } catch (\Throwable) {} }
            if($t->price_mode==='complimentary'){$price=ComplimentaryAccounts::LABEL;}
            // The renewal invoice the page shows, in the same words; with none, the saved calendar's next one.
            if ($invoice=$state->invoice()) {
                $issued=$invoice['status']??'pending';$due=$state->due;
                $invoiceReview=$issued==='review';$renewalClosed=$issued==='closed';$invoiceCancelled=$issued==='cancelled';
                $invoiceMissing=$due===null && in_array($issued,['pending','paid'],true);
                $invoicePaid=$issued==='paid' && !$invoiceMissing;
                $goes=$invoicePaid?($invoice['goes']??null):null;
            } elseif ($expiry && !$off) { $projected=true;
                if ($state->calendar) { $due=$state->calendar['due'];$issue=$state->calendar['issue'];$invoiceMissing=BillingCalendar::passed($issue,$at); } }
            $order=$state->order;$managedStatus=$state->status;
            $url=route('domains.domains.show',$id);
            if (BillingCalendar::reached($due,$at)) { $due=null; }
            // The renewal invoice is due before expiry; once expiry has passed the list shows Expired instead. The detail page still says it was never issued.
            $invoiceOverdue=$invoiceMissing;
            if (!$expiry || $state->daysLeft<=0) { $invoiceMissing=false; }
            if (!$expiry) { $waits=$pending?'import':(['registration_pending'=>'registration','transfer_pending'=>'transfer'][$t->status]??null); }
            [$status,$reason]=$managedStatus??[null,null];
            $out['managed:'.$id]=new DomainSummary($t->domain,null,'managed',$registration,array_values(array_unique($states)),DomainSummaryStrings::all(),
                $expiry,$precision,$source,$due,$price,['detail'=>$url,'invoiceHistory'=>$pending?route('invoices'):null,'support'=>Missing::supportUrl()],
                renewalOff:$off,renewalReminderOff:$reminderOff,renewalDueProjected:$projected,testEnvironment:$inputs->account($t)?->environment==='test',
                nameservers:ObservationProjection::nameservers($t)?->toArray(),statusState:$status,statusReason:$reason,demo:DemoData::is($t),
                daysLeft:$expiry?$state->daysLeft:null,
                renewalInvoiceMissing:$invoiceMissing,expiryWaits:$waits,renewalIssueAt:$issue,order:$order,abandoned:$op && UnpaidAcquisitionProof::terminal($op,$t) && UnpaidAcquisitionProof::neverPaid($op),
                renewalInvoicePaid:$invoicePaid,renewalInvoiceReview:$invoiceReview,renewalGoesAt:$goes,renewalClosed:$renewalClosed,
                renewalInvoiceCancelled:$invoiceCancelled,renewalInvoiceOverdue:$invoiceOverdue);
        }
        return $out;
    }
}
