<?php
// Synthetic native owner nameserver inputs; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/owned.php';
require_once __DIR__.'/Support/reserved-fixtures.php';
require_once __DIR__.'/Support/raw-input.php';
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\{OwnedDomainController, OwnerActionController};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\OwnerSetup;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, OwnerFormValidation, OwnerNameservers};
config(['settings.company_name'=>'Example Hosting']);
$action=new OwnerActionController($owners,new OwnerSetup($clock,$ports),$inputs,new DomainManagement($bindings,$clock),$ports);
$session=app('request')->session();
$request=static function($domain,array $data)use($user,$session):Request {
    config(['settings.company_name'=>'Example Hosting']);
    $session->forget(['errors','_old_input','domains_status']);
    $r=Request::create('/domains/'.$domain->id.'/setup','POST',$data);
    $r->setUserResolver(fn()=>$user);$r->setLaravelSession($session);
    $r->request->set('_request_key',FormKeys::issue($r,'owner:'.$domain->id.':setup'));
    return nativeNormalizeInput($r);
};
// Match the queued, virgin Enom registration from the demo without any installed-app writes.
$name=placeholderComFixtureName('owner-nameservers-setup-placeholder.com');
$cart=commerceCart($user);commerceAdd($cart,$native->product($tlds[0],'register'),$name);commerceCheckout($user,$cart);
storefrontViews();
$d=Domain::where('domain',$name)->sole();$op=$d->operations()->sole();
DB::table('invoices')->where('id',$op->invoice_id)->update(['status'=>'paid']);
App\Models\InvoiceTransaction::create(['invoice_id'=>$op->invoice_id,'amount'=>$op->amount,'fee'=>'0.00','status'=>'succeeded']);
$op->update(['state'=>'queued']);
same([],$op->acquisitionAttempt()?->attempt()??[],'Virgin registration has no attempt');
$nativeMoney=static fn()=>array_map(fn($table)=>DB::table($table)->orderBy('id')->get()->toJson(),['invoices','invoice_items','invoice_transactions','credits','jobs','failed_jobs']);
$money=$nativeMoney();$count=Operation::count();
$cause=static function(mixed $text,string $registrar,?string $buying=null):?string{
    try { OwnerNameservers::parse($text,true,$registrar,$buying); return null; }
    catch (OwnerFormValidation $refused) { return (new ReflectionProperty($refused,'nameservers'))->getValue($refused)['kind']; }
};
foreach ([
    [['ns1.example.com'],'format'],
    ["NS_BAD.example.com\nns2.example.com",'hostname'],
    ["ns1.example.com..\nns2.example.com",'hostname'],
    ['solo.example.com.','few'],
    [implode("\n",array_map(fn($i)=>'ns'.$i.'.example.com',range(1,13))),'many'],
    ["bad_host.example.com\nns2.example.com",'hostname'],
    ["ns1.example.com\nNS1.EXAMPLE.COM.",'duplicate'],
    ["<bad>.example.com\nns2.example.com",'hostname'],
] as [$text,$kind]) {
    $r=$request($d,['nameservers'=>$text]);$response=$action->setup($r,$d->id);
    same(302,$response->getStatusCode(),'Invalid setup redirects');
    same($kind,$cause($text,'enom'),'The refusal names its cause');
    same(['nameservers'],$session->get('errors')->keys(),'The refusal is the nameservers field\'s');
    expect(!isset($op->fresh()->policy['owner_setup']),'Invalid input never freezes setup');
    app('view')->share('errors',$session->get('errors'));
    $html=(new OwnedDomainController($owners))->setup($r,$d->id)->render();$dom=storefrontDom($html);
    same($session->get('errors')->first('nameservers'),$dom->query('//*[@id="setup-ns-error"]')->item(0)?->textContent,'Real Blade renders the field error escaped, beside its field');
    expect(!str_contains($html,'<bad>'),'Submitted markup is escaped');
}
foreach ([''," \n \r\n",null] as $blank) {
    $r=$request($d,['nameservers'=>$blank]);same(null,$r->request->get('nameservers'),'Native middleware converts blank input to null');
    $response=$action->setup($r,$d->id);
    same(route('domains.domains.show',$d->id),$response->getTargetUrl(),'Blank setup saves and returns to the domain');
    same('Setup saved.',$session->get('domains_status'),'Blank save succeeds');
    same(['nameservers'=>[],'privacy'=>false],$op->fresh()->policy['owner_setup']['desired']??null,'Default nameservers saved, including repeated save');
}
same($count,Operation::count(),'Setup creates no operation');same($money,$nativeMoney(),'Setup leaves finance unchanged');
same('queued',$op->fresh()->state,'Setup does not dispatch');same([],$op->fresh()->acquisitionAttempt()?->attempt()??[],'No attempt or provider work');
// A fresh registration accepts root dots, normalizes case and keeps only hostnames.
$name=placeholderComFixtureName('owner-nameservers-dots-placeholder.com');
$cart=commerceCart($user);commerceAdd($cart,$native->product($tlds[0],'register'),$name);commerceCheckout($user,$cart);
storefrontViews();
$d=Domain::where('domain',$name)->sole();$op=$d->operations()->sole();
$r=$request($d,['nameservers'=>"NS1.EXAMPLE.COM.\r\nns2.example.com."]);$action->setup($r,$d->id);
same(['ns1.example.com','ns2.example.com'],$op->fresh()->payload['nameservers']??null,'Trailing root dots are removed before setup validation');
// Purchase rules differ from existing-domain management at this provider.
$policy=DB::table('domains_sales_policies')->where('tld','com')->first();
activeFixtureSeller($fixturePorts,'com',$policy->revision,$tlds[1]->server_id,true,true);
$name=placeholderComFixtureName('owner-nameservers-purchase-placeholder.com');
$cart=commerceCart($user);commerceAdd($cart,$native->product($tlds[1],'register'),$name);commerceCheckout($user,$cart);storefrontViews();
$d=Domain::where('domain',$name)->sole();$op=$d->operations()->sole();
foreach ([
    [implode("\n",array_map(fn($i)=>'ns'.$i.'.example.com',range(1,14))),'many'],
    ["192.0.2.1\nns2.example.com",'hostname'],
    ["NS1.EXAMPLE.COM.\nns1.example.com",'duplicate'],
    ['ns1.'.$d->domain."\nns2.example.com",'external'],
    ["xn--bad.example.com\nns2.example.com",'hostname'],
] as [$text,$kind]) {
    $action->setup($request($d,['nameservers'=>$text]),$d->id);
    same([$kind,['nameservers']],[$cause($text,'namesilo',$d->domain),$session->get('errors')->keys()],'A purchase refusal names its cause on the nameservers field');
    expect(!isset($op->fresh()->policy['owner_setup']),'Invalid purchase input never freezes setup');
}
$action->setup($request($d,['nameservers'=>"NS1.12-34.EXAMPLE.COM.\nns2.example.com."]),$d->id);
same(['ns1.12-34.example.com','ns2.example.com'],$op->fresh()->payload['nameservers']??null,'Purchase accepts a numeric-hyphen label and normalizes root dots');
$nativeSuccessful=true;echo "Owner nameserver exact errors, escaped render, middleware blank defaults, retries and trailing dots passed.\n";
