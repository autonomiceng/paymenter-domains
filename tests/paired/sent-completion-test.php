<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$fixtureEnding = 'example.com';
require dirname(__DIR__).'/Support/reconciliation-fixture.php';
require dirname(__DIR__).'/Support/ae-pair.php';
use Illuminate\Support\Facades\{DB, Http, Queue};
use Paymenter\Extensions\Servers\Domains\Data\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Services\{AccountBindings, HistoryAcceptances};
Queue::fake(); $user->properties()->create(['key'=>'stripe_id','value'=>'cus_fixture']);
$intents = $disputes = [];
Http::swap(new class extends Illuminate\Http\Client\Factory { protected function newPendingRequest(){return parent::newPendingRequest()->setHandler(static fn()=>throw new RuntimeException('Unexpected provider transport'));} });
Http::fake(function ($request) use (&$intents, &$disputes) {
    $path = parse_url($request->url(), PHP_URL_PATH);
    if (str_starts_with($path, '/v1/payment_intents/')) { return Http::response($intents[basename($path)]); }
    if (str_starts_with($path, '/v1/disputes/')) { return Http::response($disputes[basename($path)]); }
    if ($path === '/v1/refunds') { return Http::response(['data'=>[], 'has_more'=>false]); }
    throw new RuntimeException('Unexpected Stripe fixture request');
});
$deliver = static function (string $type, array $object) use ($gateway): void {
    $body = json_encode(['api_version'=>Paymenter\Extensions\Gateways\AeStripe\StripeRequest::API_VERSION,'type'=>$type,'data'=>['object'=>$object]], JSON_THROW_ON_ERROR);
    $time = time(); $signature = hash_hmac('sha256', $time.'.'.$body, 'synthetic-pair-signature');
    $request = Illuminate\Http\Request::create('/extensions/ae-stripe/webhook','POST',[],[],[],['HTTP_STRIPE_SIGNATURE'=>'t='.$time.',v1='.$signature],$body);
    same(200, $gateway->webhook($request)->getStatusCode(), 'Real AE accepts provider event');
};
// Both orders exist before either loss: a lost dispute holds the account against new orders.
$orders = ['sent'=>$new('loss-sent.example.com', false), 'unsent'=>$new('loss-unsent.example.com', false)];
foreach ($orders as $mode => $op) {
    $bill = App\Models\Invoice::findOrFail($op->invoice_id);
    $id = 'pi_fixture'.$bill->id; $total = (int) round($bill->total*100);
    $intents[$id] = ['id'=>$id,'status'=>'succeeded','customer'=>'cus_fixture','currency'=>'usd','amount'=>$total,'amount_received'=>$total,
        'metadata'=>['invoice_id'=>(string)$bill->id,'ae_stripe_gateway'=>'1']];
    $deliver('payment_intent.succeeded', $intents[$id]);
    same('paid', $bill->fresh()->status, 'Actual capture funds the order');
    $before = $writer->calls; if ($mode === 'sent') {
        $op = $engine->execute($op->id);
        same($before+1, $writer->calls, 'Actual sealed synthetic registrar send');
        $binding = AccountBindings::binding(Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$op->server_id)->sole());
        HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,86400,'enom_registration_v1'));
        $clock->instant = $clock->now()->modify('+361 seconds'); $observation->name = $op->domain->domain;
    }
    $dispute = 'du_fixture'.$bill->id; $disputes[$dispute] = ['id'=>$dispute,'payment_intent'=>$id,'amount'=>100,'currency'=>'usd','status'=>'lost'];
    $deliver('charge.dispute.closed', $disputes[$dispute]);
    same($total-100, (int) round($bill->transactions()->sum('amount')*100), 'AE posts native signed bank loss');
    if ($mode === 'unsent') {
        same(null, $claims->claim($op->id), 'Loss refuses a new claim');
        $engine->execute($op->id); same($before, $writer->calls, 'Unsent order cannot spend after loss'); continue;
    }
    $payment = $bill->transactions()->where('amount','>',0)->sole();
    // Replace the native payment identity without changing the signed balance.
    $original = DB::table('invoice_transactions')->where('id',$payment->id);
    (clone $original)->update(['status'=>'failed']);
    $replacement = DB::table('invoice_transactions')->insertGetId(['invoice_id'=>$bill->id,'amount'=>$payment->amount,'fee'=>0,'status'=>'succeeded']);
    same($total-100, (int) round($bill->transactions()->where('status','succeeded')->sum('amount')*100), 'Replacement has the same net funding');
    same('uncertain', $reconcile->run($op->id)->state, 'Changed original payment binding refuses');
    same([], $observation->calls, 'Wrong payment binding permits no registrar read');
    DB::table('invoice_transactions')->where('id',$replacement)->delete();
    $original->update(['status'=>'succeeded']);
    $money = $nativeMoney(); $result = $reconcile->run($op->id);
    same(['succeeded','active'], [$result->state,$result->domain->status], 'Exact result recorded despite post-send bank loss');
    $reads = $observation->calls; $reconcile->run($op->id); $engine->execute($op->id);
    same([$before+1,$reads,$money], [$writer->calls,$observation->calls,$nativeMoney()], 'Completion records once without new sends or money');
}
$nativeSuccessful = true;
