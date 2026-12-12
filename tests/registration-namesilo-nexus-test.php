<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-registration-base.php';

use Paymenter\Extensions\Servers\Domains\Catalogue\{Context, Cost, Edit, Facts, FactsObserved, FeedObserved, Intent, Query};
use Paymenter\Extensions\Servers\Domains\Data\{Action, CostUnit, Query as DomainQuery, RenewalStatus};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Tld};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Offers, RegistrarFactories};

$keys = array_flip(['usnc','usap','us_nexus','us_purpose','global_cc_us']);
foreach ([$bindingFor(0), $bindingFor(1)] as $binding) {
    $enom = $binding->registrarKey === 'enom';
    $name = $binding->registrarKey.'-placeholder.us';
    [, $renew] = RegistrarFactories::renewalCommand($binding)(RenewalStatus::Ordinary, new DomainQuery($name, Action::Renew, 1));
    same([], array_intersect_key($renew, $keys), 'Renewals carry no registration choices');

    $schema = ['usnc', 'usap'];
    if ($enom) {
        $schema = [];
        foreach (['us_nexus'=>['C11','C12','C21','C31','C32'], 'global_cc_us'=>[], 'us_purpose'=>['P1','P2','P3','P4','P5']] as $field=>$values) {
            $schema[] = ['name'=>$field, 'child'=>$field === 'global_cc_us', 'options'=>array_map(fn($value)=>['value'=>$value,
                'requires'=>in_array($value,['C31','C32'],true)?['global_cc_us']:[]], $values)];
        }
    }
    $facts = new Facts(['register'=>[1], 'renew'=>[1], 'transfer'=>[1]], $schema, true, false, false, 'synthetic', $now, $now->modify('+1 day'));
    expect(!Offers::transferEnding($binding->registrarKey, 'us', 'com,us'), 'A saved list cannot open .us transfers at '.$binding->registrarKey);
    expect(!$facts->saleInputs($binding->registrarKey,'us','transfer',true), 'No .us transfer without registry details');
    expect($facts->saleInputs($binding->registrarKey,'us','register',true), 'Collectable .us registration for '.$binding->registrarKey);
    $query = new Query($binding, ['us'], 'register');
    $revision = fn()=>$fixturePorts->readOffers($query, Context::Staff)[0]->revision;
    $costs = [];
    foreach (['register'=>'6.0000','renew'=>'8.0000'] as $action=>$price) {
        $costs[] = new Cost($action, 1, true, $price, CostUnit::TermTotal, 'synthetic', $now, $now->modify('+1 day'));
    }
    $fixturePorts->apply(new FeedObserved($binding,'us',$costs),$revision());
    $fixturePorts->apply(new FactsObserved($binding,'us',$facts),$revision());
    $fixturePorts->apply(Edit::override($binding,'us',new Intent(sell:true,transfers:false)),$revision());
    $fixturePorts->apply(Edit::seller($binding,'us',['register']),$revision());
    $tld = Tld::where(['server_id'=>$binding->serverId,'tld'=>'us'])->sole();
    $cart = commerceCart($user);
    $item = commerceAdd($cart,$native->product($tld,'register'),$name);
    app('request')->cookies->set('cart',$cart->ulid);
    Illuminate\Support\Once::flush();
    $checkout = view('domains::checkout-contact')->render();
    $dom = storefrontDom($checkout);
    foreach (['category'=>['C11','C12','C21','C31','C32'], 'purpose'=>['P1','P2','P3','P4','P5']] as $field=>$codes) {
        $labels = [];
        foreach ($dom->query("//select[@name='us[$item->id][$field]']//option[@value!='']") as $option) {
            $labels[$option->getAttribute('value')] = trim($option->textContent);
        }
        ksort($labels);
        same($codes, array_keys($labels), 'All registry choices are selectable');
        expect(!in_array('', $labels, true) && count(array_unique($labels)) === count($codes), 'Each choice has a distinct name');
    }
    if ($enom && ($out=$argv[1]??null)) {
        require_once __DIR__.'/Support/render-artifacts.php';
        writeRenderArtifact($out.'/checkout-us.html','<!doctype html><html><head><meta name="viewport" content="width=device-width, initial-scale=1"></head><body>'.$checkout.'</body></html>');
    }
    $other = [];
    if ($enom) {
        $second = commerceAdd($cart,$native->product($tld,'register'),'second-placeholder.us');
        $other[$second->id] = ['category'=>'C11','purpose'=>'P3','country'=>'GB'];
    }
    Illuminate\Support\Once::flush();
    $page = Livewire\Livewire::actingAs($user)->withCookies(['cart'=>$cart->ulid])->test(App\Livewire\Cart::class)->set('use_credits',false);
    $input = ['contact'=>commerceOrderContact($user)];
    $choice = $enom ? ['category'=>'C32','purpose'=>'P1','country'=>'GB'] : ['category'=>'C12','purpose'=>'P3'];
    $expected = $enom ? ['us_nexus'=>'C32','us_purpose'=>'P1','global_cc_us'=>'GB'] : ['usnc'=>'C12','usap'=>'P3'];
    $before = App\Models\Invoice::count();
    foreach (array_keys($choice) as $missing) {
        $page->call('checkout',$input+['us'=>[$item->id=>array_diff_key($choice,[$missing=>true])]])->assertHasErrors(["us.$item->id.$missing"]);
        same($before,App\Models\Invoice::count(),'No invoice without '.$missing);
    }
    $page->call('checkout')->assertHasErrors(["us.$item->id.category","us.$item->id.purpose"]);
    $page->call('checkout',$input+['us'=>[$item->id=>$choice]+$other])->assertHasNoErrors();
    if ($enom) {
        $secondOp = Domain::where('domain','second-placeholder.us')->sole()->operations()->sole();
        same(['us_nexus'=>'C11','us_purpose'=>'P3'],$secondOp->payload['registry'],'Another registration keeps its own choices and drops the stale country');
    }
    $nexusOp = Domain::where('domain',$name)->sole()->operations()->sole();
    same($expected,$nexusOp->payload['registry'],'Only the chosen registration attributes freeze with the operation');
    Illuminate\Support\Facades\DB::table('invoices')->where('id',$nexusOp->invoice_id)->update(['status'=>'paid']);
    App\Models\InvoiceTransaction::create(['invoice_id'=>$nexusOp->invoice_id,'amount'=>App\Models\Invoice::findOrFail($nexusOp->invoice_id)->total,'fee'=>'0.00','status'=>'succeeded']);
    $sent = []; $registration->calls=[]; $registration->mode='300';
    $makeEngine($binding,static function($origin,$command,$parameters,$timeout)use(&$sent,$keys,$exchange,$enom) {
        $sent[$command] = array_intersect_key($parameters,$keys);
        if (!$enom) { return $exchange($origin,$command,$parameters,$timeout); }
        same('https://resellertest.enom.com/interface.asp',$origin,'Enom TEST only');
        return '<interface-response><Command>'.$command.'</Command><ErrCount>0</ErrCount><Done>true</Done><RRPCode>200</RRPCode><OrderID>1234</OrderID><ExpirationDate>2027-10-18</ExpirationDate></interface-response>';
    });
    if (!$enom) { require __DIR__.'/Support/namesilo-nexus.php'; }
    $result = $runRegistration($nexusOp->fresh());
    same($expected,$sent[$enom?'Purchase':'registerDomain']??null,'Registration sends the frozen choices');
    if (!$enom) { same($expected,$sent['contactAdd'],'Fresh contact also carries the nexus'); }
    same('pending',$result->state,'Accepted registration awaits charge proof');
}
$nativeSuccessful=true;echo "Native .us registration and renewal parameters passed.\n";
