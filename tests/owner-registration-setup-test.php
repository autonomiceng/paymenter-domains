<?php
// Native owner POSTs need real checkout, encrypted payloads, native sessions and Blade.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
require_once __DIR__.'/Support/site-dns-default.php';
require __DIR__.'/Support/owner-actions.php';
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Cache};
use Paymenter\Extensions\Servers\Domains\Http\{FormKeys};
use Paymenter\Extensions\Servers\Domains\Http\Controllers\{OwnedDomainController, OwnerActionController};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\OwnerSetup;
use Paymenter\Extensions\Servers\Domains\Management\Changes\DomainManagement;
foreach([0,1]as$i){
    $newTransfer('owner-register-route-'.$i.'-placeholder.com',$i,false,false); // choose the account through native seller policy
    $registerName=placeholderComFixtureName('owner-register-'.$i.'-placeholder.com');
    $cart=commerceCart($user);commerceAdd($cart,$native->product($tlds[$i],'register'),$registerName);
    checkedAttempt([1],fn()=>commerceCheckout($user,$cart)->assertHasNoErrors(),fn()=>[Domain::where('domain',$registerName)->count()],'Checkout reserves the owner registration');
    $registration=Domain::where('domain',$registerName)->sole()->operations()->sole();
    same([(bool)$i,(bool)$i,1],[$registration->payload['privacy']??null,$registration->domain->renewal_policy['privacy']??null,
        App\Models\Invoice::findOrFail($registration->invoice_id)->items()->count()],'One domain line with the registrar default frozen');
    foreach ($i?['us','in','tickets','ca','nl','eu','uk','at']:['us'] as $ending) {
        $restricted=clone $registration->domain;$restricted->tld=$ending;
        same(false,\Paymenter\Extensions\Servers\Domains\Staff\Settings\SiteRules::included($restricted->registrar_key,$ending),'No intent for excluded endings');
        try{\Paymenter\Extensions\Servers\Domains\Registration\Execution\AcquisitionSetup::validate($restricted,$registration,['ns1.example.com','ns2.example.com'],true);expect(false,'Restricted privacy refused');}
        catch(\Paymenter\Extensions\Servers\Domains\Registration\Execution\SetupValidation $e){same(['privacy'],$e->fields,'Restricted privacy has a safe field error');}
    }
    StoredWait::unpaid($registration,'pending')->check('Owner registration waits for payment');
    if (!$i) {
        $legacyName=placeholderComFixtureName('owner-register-required-legacy-placeholder.com');
        $cart=commerceCart($user);commerceAdd($cart,$native->product($tlds[$i],'register'),$legacyName);
        checkedAttempt([1],fn()=>commerceCheckout($user,$cart)->assertHasNoErrors(),fn()=>[Domain::where('domain',$legacyName)->count()],'Checkout reserves the retained registration');
        $legacy=Domain::where('domain',$legacyName)->sole()->operations()->sole();
        StoredWait::unpaid($legacy,'pending')->check('Retained registration waits for payment');
        DB::table('invoices')->where('id',$legacy->invoice_id)->update(['status'=>'paid']);
        App\Models\InvoiceTransaction::create(['invoice_id'=>$legacy->invoice_id,'amount'=>$legacy->amount,'fee'=>'0.00','status'=>'succeeded']);
        $legacy->update(['state'=>'held','safe_code'=>'nameservers_required']);
        $facts=Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode($tlds[$i]->fresh()->catalogue_facts);
        DB::table('domains_tlds')->where('id',$tlds[$i]->id)->update(['catalogue_facts'=>Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::json([...$facts,'requiresNameservers'=>true])]);
        $r=$req($legacy->domain,'setup',['nameservers'=>'']);nativeNormalizeInput($r);$action->setup($r,$legacy->domain_id);
        expect(!isset($legacy->fresh()->policy['owner_setup']),'Required nameservers: empty owner POST never freezes setup');
        same('Enter at least two nameservers.',$session->get('errors')->first('nameservers'),'Empty setup gives the owner the fix');
        commerceReject(fn()=>$setup->save($user,$legacy->domain_id,['nameservers'=>[],'privacy'=>false]));
        expect(!isset($legacy->fresh()->policy['owner_setup']),'Required nameservers: direct empty save remains editable');
        storefrontViews();app('view')->share('errors',$session->get('errors'));
        $html=(new OwnedDomainController($owners))->setup($r,$legacy->domain_id)->render();
        same(1,storefrontDom($html)->query('//textarea[@name="nameservers"][@required]')->length,'Required nameservers use a required field');
        $session->forget('errors');app('view')->share('errors',new Illuminate\Support\ViewErrorBag);
        $hosts=['ns1.example.com','ns2.example.com'];
        $r=$req($legacy->domain,'setup',['nameservers'=>implode("\n",$hosts)]);$action->setup($r,$legacy->domain_id);
        same($hosts,$legacy->fresh()->policy['owner_setup']['desired']['nameservers'],'Valid owner nameservers resolve the setup refusal');
        DB::table('domains_tlds')->where('id',$tlds[$i]->id)->update(['catalogue_facts'=>Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::json($facts)]);
    }
    if($i){
        foreach([[],['ns1.owner-register-1-placeholder.com','ns2.example.com'],['xn--bad.example.com','ns2.example.com']]as$invalid){
            $r=$req($registration->domain,'setup',['nameservers'=>implode("\n",$invalid),'privacy'=>'0','confirmed'=>'1','password'=>'PRIVATE-PASSWORD']);$action->setup($r,$registration->domain_id);
            expect($session->get('errors')->has('nameservers'),'Purchase grammar maps to a fixed field error');
            same(['nameservers'=>implode("\n",$invalid)],$session->get('_old_input'),'Setup retains only submitted nonsecret fields');
            expect(!isset($registration->fresh()->policy['owner_setup']),'Invalid settings never freeze');
        }
        storefrontViews();app('view')->share('errors',$session->get('errors'));
        $html=(new OwnedDomainController($owners))->setup($r,$registration->domain_id)->render();
        same(1,storefrontDom($html)->query('//textarea[@name="nameservers"][@aria-invalid="true"]')->length,'Real Blade identifies setup error');
        same(implode("\n",$invalid),storefrontDom($html)->query('//textarea[@name="nameservers"]')->item(0)->textContent,'Setup redisplays submitted nameservers');
        same(0,storefrontDom($html)->query('//input[@name="privacy"]')->length,'Setup errors do not expose the hidden privacy choice');
        app('view')->share('errors',new Illuminate\Support\ViewErrorBag);
    }
    // Exercise the actual POST grammar: blank nameservers use the site template on either registrar.
    $template=DB::transaction(fn()=>\Paymenter\Extensions\Servers\Domains\Models\DnsTemplate::create(['name'=>'Owner POST registration DNS '.$i,'enabled'=>true,
        'nameservers'=>['ns1.provider.example','ns2.provider.example'],
        'edited_by'=>$user->id,'reason'=>'Synthetic Finish setup default']));
    $account=\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$registration->server_id)->sole();
    siteDnsFixture($template->id);
    $session->forget('errors');$r=$req($registration->domain,'setup',['nameservers'=>'']);nativeNormalizeInput($r);$action->setup($r,$registration->domain_id);
    expect(!$session->has('errors'),'Blank Finish setup with a template passes the HTTP boundary');
    same($template->nameservers,$registration->fresh()->payload['nameservers'],'HTTP capture fills the selected template before dispatch');
    siteDnsFixture(null);
    expect(isset($registration->fresh()->policy['owner_setup']),'Registration desired settings captured before dispatch');
    same((bool)$i,$registration->fresh()->payload['privacy'],'Setup without privacy keeps the stored choice');
    StoredWait::unpaid($registration,'pending')->check('Setup creates no financial or processing authority');
}
$nativeSuccessful=true;echo "Native owner action matrix passed.\n";
