<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Http\Controllers;
use Illuminate\Http\Request;
use Paymenter\Extensions\Servers\Domains\Catalogue\TermSupport;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Operations\Work\{RuntimeIneligible, RuntimeReason};
use Paymenter\Extensions\Servers\Domains\Renewal\RenewalCode;
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerFormStale;
use Paymenter\Extensions\Servers\Domains\Presentation\DomainPage;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{DomainBilling, RenewalRedemption};
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
/** Owner renewal request: creates or returns this cycle's renewal invoice; never sends a registrar request. */
final readonly class OwnerRenewalController
{
    public const UNAVAILABLE='We couldn’t create a renewal invoice right now. Try again later. If it keeps happening, contact support.';
    public const CANCELLED='The renewal invoice for this term was cancelled. Contact support to renew this domain.';
    public const CHANGED='The expiry date or total changed. No invoice was created. Select Renew now to review the renewal.';
    public function __construct(private OwnedDomains $owners, private DomainBilling $billing) {}
    public function renew(Request $request,int $domain)
    {
        $d=$this->owners->owned($request->user(),$domain); $context='owner:'.$domain.':renew';
        FormKeys::verify($request,$context); FormKeys::consume($request,$context);
        $in=$request->request->all();$years=$in['years']??null;
        if (!is_string($years)||!preg_match('/^[1-9][0-9]?$/',$years)) { return $this->failed($domain,'Choose how many years to renew for.'); }
        try { $invoice=$this->billing->invoice((int)$d->id,$request->user(),(int)$years,['expiry'=>$in['expiry']??null,'total'=>$in['totals'][$years]??null]); }
        catch (\Throwable $e) {
            UnexpectedError::log($e,'customer renewal',$domain,self::refusal($e)===self::UNAVAILABLE);
            // Redemption: when the quote saved the read, the page already shows the restore step; a refusal notice would repeat it.
            // A read the holding no longer matches was not saved, so the refusal says it.
            if ($e instanceof \DomainException && $e->getMessage()===RenewalCode::Restore->value && RenewalRedemption::current($d->fresh())) { return redirect()->route('domains.domains.show',$domain); }
            try { $status=OwnedDomains::renewalCycle($d)['status']??null; } catch (\Throwable) { $status=null; }
            return $this->failed($domain,self::refusal($e,$status)); }
        if (!$invoice) { return $this->failed($domain,self::UNAVAILABLE); }
        return redirect()->route('invoices.show',['invoice'=>$invoice,'pay'=>1]);
    }
    /** Owner copy for billing refusals; status is this cycle's owner status. Internal reasons and messages never reach the page. */
    public static function refusal(\Throwable $e,?string $status=null): string
    {
        if ($e instanceof RuntimeIneligible) { return match($e->reason) {
            RuntimeReason::BillingOff=>'You can’t renew online right now. Contact support to renew this domain.',
            RuntimeReason::OutsideCalendar=>'This domain is too close to its expiry date to renew online. Contact support to renew it.',
            default=>self::UNAVAILABLE}; }
        return $e instanceof \DomainException ? match($e->getMessage()) {
            RenewalCode::Restore->value=>'Contact support to '.DomainPage::RESTORE,
            OwnerFormStale::REFUSAL=>self::CHANGED,
            DomainBilling::RENEWAL_OFF=>'Auto-renew is off for this domain. Contact support if you want to renew it.',
            DomainBilling::HORIZON_EXCEEDED=>'Domains can be registered for at most 10 years ahead. Choose a shorter term.',
            TermSupport::RENEWAL_TERM_UNAVAILABLE=>'Renewals longer than 1 year aren’t available for this domain yet. Renew for 1 year at a time.',
            DomainBilling::OBLIGATION_REVIEW=>match($status) { 'cancelled'=>self::CANCELLED,
                'review'=>'This renewal is under review. Contact support if you need an update on this renewal.',
                default=>'This domain already has a renewal invoice for a different term. Pay that invoice, or contact support to change it.'},
            default=>self::UNAVAILABLE} : self::UNAVAILABLE;
    }
    private function failed(int $domain,string $message)
    { return redirect()->route('domains.domains.show',$domain)->withErrors(['renew'=>$message]); }
}
