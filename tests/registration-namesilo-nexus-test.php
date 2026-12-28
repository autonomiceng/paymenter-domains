<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-registration-base.php';
require_once __DIR__.'/Support/us-offer.php';

use Paymenter\Extensions\Servers\Domains\Data\{Action, Query as DomainQuery, RenewalStatus};
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarFactories;

commerceEstablishedOwner($user, $now);
$keys = array_flip(['app_agree','usnc','usap','us_nexus','us_purpose','global_cc_us']);
foreach ([$bindingFor(0), $bindingFor(1)] as $binding) {
    $enom = $binding->registrarKey === 'enom';
    $name = $binding->registrarKey.'-placeholder.us';
    [, $renew] = RegistrarFactories::renewalCommand($binding)(RenewalStatus::Ordinary, new DomainQuery($name, Action::Renew, 1));
    same([], array_intersect_key($renew, $keys), 'Renewals carry no registration choices');

    $tld = usOffer($fixturePorts, $binding, $now, 'register');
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
    same(0, storefrontDom(view('domains::cart-notice')->render())->query('//a[@href="https://web.dev/articles/enable-https"]')->length, 'No HTTPS notice on ordinary names');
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
    $page->call('checkout')
        ->assertDispatched('notify', static fn ($event, $params) => $params[0]['type'] === 'error');
    same([], $page->instance()->getErrorBag()->keys(), 'A cart without the form gets no field errors');
    same($before, App\Models\Invoice::count(), 'A cart without registry fields cannot invoice a .us order');
    foreach (array_keys($choice) as $missing) {
        $page->call('checkout',$input+['us'=>[$item->id=>array_diff_key($choice,[$missing=>true])]])
            ->assertHasErrors(["us.$item->id.$missing"])->assertNotDispatched('notify');
        same($before,App\Models\Invoice::count(),'No invoice without '.$missing);
    }
    $page->call('checkout',$input+['us'=>[$item->id=>$choice]+$other])->assertHasNoErrors();
    if ($enom) {
        $secondOp = Domain::where('domain','second-placeholder.us')->sole()->operations()->sole();
        same(['us_nexus'=>'C11','us_purpose'=>'P3'],$secondOp->payload['registry'],'Another registration keeps its own choices and drops the stale country');
    }
    $nexusOp = Domain::where('domain',$name)->sole()->operations()->sole();
    same($expected,$nexusOp->payload['registry'],'cart.registry-questions: Only the chosen registration attributes freeze with the operation');
    Illuminate\Support\Facades\DB::table('invoices')->where('id',$nexusOp->invoice_id)->update(['status'=>'paid']);
    App\Models\InvoiceTransaction::create(['invoice_id'=>$nexusOp->invoice_id,'amount'=>App\Models\Invoice::findOrFail($nexusOp->invoice_id)->total,'fee'=>'0.00','status'=>'succeeded']);
    $sent = []; $registration->calls=[]; $registration->mode='300';
    $makeEngine($binding,static function($origin,$command,$parameters,$timeout)use(&$sent,$keys,$exchange,$enom) {
        $sent[$command] = array_intersect_key($parameters,$keys);
        if (!$enom) { return $exchange($origin,$command,$parameters,$timeout); }
        same('https://resellertest.enom.com/interface.asp',$origin,'Enom TEST only');
        return '<interface-response><Command>'.$command.'</Command><ErrCount>0</ErrCount><Done>true</Done><RRPCode>200</RRPCode><OrderID>1234</OrderID><ExpirationDate>2027-10-18</ExpirationDate></interface-response>';
    });
    if (!$enom) { $schema = $nexusOp->payload['registry_schema']; require __DIR__.'/Support/namesilo-nexus.php'; }
    $result = $runRegistration($nexusOp->fresh());
    same($expected,$sent[$enom?'Purchase':'registerDomain']??null,'Registration sends the frozen choices');
    if (!$enom) { same($expected,$sent['contactAdd'],'Fresh contact also carries the nexus'); }
    same('pending',$result->state,'Accepted registration awaits charge proof');
    $cart = commerceCart($user);
    $app = appOffer($fixturePorts, $binding, $now, 'register');
    $dev = registryOffer($fixturePorts, $binding, $now, 'register', 'dev', []);
    $appName = $binding->registrarKey.'-placeholder.app';
    $devName = $binding->registrarKey.'-placeholder.dev';
    $ordinary = placeholderComFixtureName($binding->registrarKey.'-placeholder.com');
    commerceAdd($cart, $nsProduct, $ordinary);
    commerceAdd($cart, $native->product($app, 'register'), $appName);
    commerceAdd($cart, $native->product($dev, 'register'), $devName);
    app('request')->cookies->set('cart', $cart->ulid);
    Illuminate\Support\Once::flush();
    $dom = storefrontDom(view('domains::cart-notice')->render());
    $notice = $dom->query('//div[@role="note"][.//a[@href="https://web.dev/articles/enable-https"]]');
    same(1, $notice->length, 'One registry notice with setup help for the order');
    $text = $notice->item(0)->textContent;
    expect(str_contains($text, '.app') && str_contains($text, '.dev') && !str_contains($text, '.com'), 'Only affected endings appear in the notice');
    foreach (['secure by default','HTTPS','valid certificate','HSTS preload'] as $term) { expect(str_contains($text, $term), 'Required registry disclosure'); }
    $before = App\Models\Invoice::count();
    $page = Livewire\Livewire::actingAs($user)->withCookies(['cart'=>$cart->ulid])->test(App\Livewire\Cart::class)->set('use_credits',false);
    $page->call('checkout')->assertDispatched('notify');
    same($before, App\Models\Invoice::count(), 'A theme without the disclosure cannot invoice this order');
    $page->call('checkout', $input)->assertHasNoErrors();
    $op = Domain::where('domain',$appName)->sole()->operations()->sole();
    $expected = $enom ? ['app_agree'=>'Yes'] : [];
    same($expected, $op->payload['registry'], 'Only the stated acknowledgement is frozen');
    same([], Domain::where('domain',$devName)->sole()->operations()->sole()->payload['registry'], 'No inferred field on a second name');
    App\Helpers\ExtensionHelper::addPayment($op->invoice_id, null, App\Models\Invoice::findOrFail($op->invoice_id)->total);
    $sent = [];
    Illuminate\Support\Facades\Cache::forget('domains-write-slot:'.$binding->fingerprint);
    $result = $runRegistration($op->fresh());
    same('pending', $result->state, $binding->registrarKey.' .app registration awaits charge proof: '.$result->safe_code);
    same($expected, $sent[$enom?'Purchase':'registerDomain']??null, 'Registration sends only the required acknowledgement');
    if (!$enom) { same([], $sent['contactAdd'], 'No acknowledgement on NameSilo profiles'); }
    [, $renew] = RegistrarFactories::renewalCommand($binding)(RenewalStatus::Ordinary, new DomainQuery($appName, Action::Renew, 1));
    same([], array_intersect_key($renew, $keys), 'No acknowledgement on renewal');
}
$nativeSuccessful=true;echo "Native .us registration and renewal parameters passed.\n";
