<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Http\Controllers;
use Illuminate\Http\Request;
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{AcquisitionRetirement, UnpaidAcquisitionProof};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{OwnerAutoRenew, RenewalCycles};
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
final readonly class OwnerAutoRenewController
{
    public function __construct(private OwnedDomains $owners,private OwnerAutoRenew $preference) {}
    public function keep(Request $request,int $domain)
    {
        $this->owners->owned($request->user(),$domain);FormKeys::consume($request,"owner:$domain:keep");
        $response=redirect()->route('domains.domains.show',$domain);
        try{$this->preference->keep($request->user(),$domain);}
        catch(\Throwable $error){UnexpectedError::log($error,'keep service',$domain);return $response->withErrors(['keep'=>'We couldn’t undo the cancellation. Reload the page or contact support.']);}
        return $response;
    }
    public function cancel(Request $request,int $domain)
    {
        $this->owners->owned($request->user(),$domain);FormKeys::consume($request,"owner:$domain:cancel-order");
        $response=redirect()->route('domains.domains.show',$domain);
        if(($request->request->all()['confirmed']??null)!=='1'){return $response->with('domains_confirm','cancel-order');}
        try{app(AcquisitionRetirement::class)->retire($domain,owner:$request->user());}
        catch(\Throwable $error){
            UnexpectedError::log($error,'cancel order',$domain);
            $payment=$error->getMessage()===UnpaidAcquisitionProof::PAYMENT_SEEN;
            return $response->withErrors(['cancel-order'=>$payment?'A payment has started. Check the invoice and contact support to cancel the order.':'We couldn’t cancel the order. Reload the page or contact support.']);
        }
        return $response;
    }
    public function save(Request $request,int $domain)
    {
        $this->owners->owned($request->user(),$domain);$context='owner:'.$domain.':auto-renew';
        FormKeys::verify($request,$context);FormKeys::consume($request,$context);
        $enabled=$request->request->all()['enabled']??null;
        $response=redirect()->route('domains.domains.show',$domain);
        if(!in_array($enabled,['0','1'],true)) { return $response->withErrors(['auto-renew'=>'Auto-renew could not be changed. Reload this page and try again.']); }
        // Turning auto-renew off needs the confirm step's field; without script the step renders inline.
        if($enabled==='0'&&($request->request->all()['confirmed']??null)!=='1') { return $response->with('domains_confirm','auto-renew'); }
        try{$this->preference->set($request->user(),$domain,$enabled==='1');}
        catch(\Throwable $error){return $response->withErrors(['auto-renew'=>UnexpectedError::explain($error,'customer auto-renew',$domain,$error->getMessage()===RenewalCycles::OFF_REFUSED?null:'Auto-renew could not be changed. Reload this page and try again, or contact support.','We couldn’t change Auto-renew. Try again or contact support.')]);}
        return $response;
    }
}
