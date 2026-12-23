<?php
// Enom 444f31c request-gates/provider-disposition/transfer-codes; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$fixtureRetainedTransfer = true;
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/transfer-dispatch-fixture.php';
// An unpaid-input sweep cannot suppress the wake after the customer saves the code.
\Illuminate\Support\Facades\Queue::fake();
$waiting=$newTransfer(placeholderComFixtureName('dispatch-code-race-placeholder.com'),0,true,false);
$dispatch=new \Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDispatch($clock);
$job=\Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class;
$dispatch->enqueue($waiting->id);\Illuminate\Support\Facades\Queue::assertNotPushed($job);
$inputs->submitCode(Illuminate\Http\Request::create('/','POST',['transfer_code'=>'SyntheticOnly'])->setUserResolver(fn()=>$user),$waiting->id);
$dispatch->enqueue($waiting->id);\Illuminate\Support\Facades\Queue::assertPushed($job,fn($wake)=>$wake->operationId===$waiting->id);
$assertTransferGuards(0);
$assertTransferDispatch(0);
$balanceRow=fixtureBalance((int) $binding->serverId);
same(['100.00','USD',null,'preflight'],[$balanceRow->amount,$balanceRow->currency,$balanceRow->last_error_code,$balanceRow->source],'Successful transfer preflight retains exact account balance');
same(2,$state->reads,'Transfer performs exactly two fresh preflight reader acquisitions');
foreach(array_slice($state->readers,-2) as $reader){same(1,count(array_filter($reader->calls,fn($call)=>$call==='balance')),'Each transfer observation reads balance exactly once');}

$assertTransferRefused(0);
$state->mode='';
$op=$newTransfer(placeholderComFixtureName('rdap-unchecked-placeholder.com')); $makeTransfer(); $state->rdapUnknown=true; $r=$engine->execute($op->id);
same(true,$r->acquisitionAttempt()?->transferAdmission()['rdap_unchecked'],'Explicit unchecked provenance'); same(null,$r->acquisitionAttempt()?->transferAdmission()['base_expiry'],'Missing baseline never inferred');
// Enom TP_CreateOrder: the documented nested ID and an agreeing top-level ID are retained; disagreeing IDs retain none.
foreach (['nested'=>'7001','top'=>'7001','agree'=>'7001','conflict'=>null] as $shape=>$expected) {
    $state->mode='ok'; $state->rdapUnknown=false; $state->createShape=$shape; $state->calls=[]; $state->reads=0; $op=$newTransfer(placeholderComFixtureName('shape-'.$shape.'-placeholder.com')); $makeTransfer();
    $r=$engine->execute($op->id); same($expected,$r->acquisitionAttempt()?->reply()['evidence']['evidence']['transferReference']??null,'Transfer order ID read from the '.$shape.' shape');
    same(null,$r->provider_order_id,'Transfer reference never becomes a billing order ID');
}
$state->createShape='nested';

// Native checkout, payment and code entry must carry each registrar's .us choices to its own transfer request.
require_once __DIR__.'/Support/us-offer.php';
require_once __DIR__.'/Support/storefront.php';
storefrontViews();
$send = $exchange;
$exchange = static function ($origin, $command, $parameters, $timeout) use ($send, &$sent) {
    $sent[$command] = array_intersect_key($parameters, array_flip(['UseContacts','app_agree','us_nexus','us_purpose','global_cc_us','usnc','usap']));
    return $send($origin, $command, $parameters, $timeout);
};
foreach (['enom','namesilo'] as $i=>$registrar) {
    $makeTransfer($i);
    $enom = $registrar === 'enom';
    $sent = [];
    App\Models\Server::findOrFail($binding->serverId)->settings()->where('key','domains_transfer_endings')->sole()->update(['value'=>'com,us,app']);
    $tld = usOffer($fixturePorts, $binding, $now, 'transfer');
    $name = $registrar.'-placeholder.us';
    $cart = commerceCart($user);
    $item = commerceAdd($cart, $native->product($tld, 'transfer'), $name);
    app('request')->cookies->set('cart', $cart->ulid);
    Illuminate\Support\Once::flush();
    $dom = storefrontDom(view('domains::checkout-contact')->render());
    foreach (['category','purpose','country'] as $field) {
        same(!$enom && $field === 'country' ? 0 : 1, $dom->query("//select[@name='us[$item->id][$field]']")->length,
            'Checkout asks once for each applicable field');
    }
    $page = Livewire\Livewire::actingAs($user)->withCookies(['cart'=>$cart->ulid])->test(App\Livewire\Cart::class)->set('use_credits',false);
    $choice = $enom ? ['category'=>'C31','purpose'=>'P2','country'=>'CA'] : ['category'=>'C21','purpose'=>'P4'];
    $input = static fn ($values) => ['contact'=>commerceOrderContact($user), 'us'=>[$item->id=>$values]];
    $before = App\Models\Invoice::count();
    $page->call('checkout')
        ->assertDispatched('notify', static fn ($event, $params) => $params[0]['type'] === 'error');
    same([], $page->instance()->getErrorBag()->keys(), 'A cart without the form gets no field errors');
    same($before, App\Models\Invoice::count(), 'A cart without registry fields cannot invoice a .us order');
    $page->call('checkout', $input(['category'=>'C99'] + $choice))
        ->assertHasErrors(["us.$item->id.category"])->assertNotDispatched('notify');
    if ($enom) {
        $page->call('checkout', $input(array_diff_key($choice, ['country'=>true])))->assertHasErrors(["us.$item->id.country"]);
    }
    same($before, App\Models\Invoice::count(), 'Invalid .us transfer creates no invoice');
    $page->call('checkout', $input($choice))->assertHasNoErrors();
    $op = Paymenter\Extensions\Servers\Domains\Models\Domain::where('domain',$name)->sole()->operations()->sole();
    $expected = $enom ? ['us_nexus'=>'C31','us_purpose'=>'P2','global_cc_us'=>'CA'] : ['usnc'=>'C21','usap'=>'P4'];
    same($expected, $op->payload['registry'], 'Transfer freezes the selected attributes');
    $prepareTransfer($op);
    $result = $engine->execute($op->id);
    same('pending', $result->state, 'Transfer awaits completion: '.$result->safe_code);
    if ($enom) {
        same(['UseContacts'=>0]+$expected, $sent['TP_CreateOrder'], 'New contacts and .us attributes go together');
    } else {
        same($expected, $sent['contactAdd'], 'The verified profile carries the frozen nexus');
        same($expected, $sent['transferDomain'], 'The transfer uses the same nexus as the profile');
    }
    $makeTransfer($i);
    $tld = appOffer($fixturePorts, $binding, $now, 'transfer');
    $name = $registrar.'-placeholder.app';
    $cart = commerceCart($user);
    commerceAdd($cart, $native->product($tld,'transfer'), $name);
    $sent = [];
    Livewire\Livewire::actingAs($user)->withCookies(['cart'=>$cart->ulid])->test(App\Livewire\Cart::class)
        ->set('use_credits',false)->call('checkout', ['contact'=>commerceOrderContact($user)])->assertHasNoErrors();
    $op = Paymenter\Extensions\Servers\Domains\Models\Domain::where('domain',$name)->sole()->operations()->sole();
    $prepareTransfer($op);
    $result = $engine->execute($op->id);
    same('pending', $result->state, 'HTTPS transfer awaits completion: '.$result->safe_code);
    same($enom ? ['UseContacts'=>0,'app_agree'=>'Yes'] : [], $sent[$enom?'TP_CreateOrder':'transferDomain']??null,
        'Only Enom requests the HTTPS acknowledgement');
}
echo "Transfer dispatch, .us registry fields, RDAP provenance and order references passed.\n"; $nativeSuccessful=true;
