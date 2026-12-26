<?php
// Adapted from Enom 444f31c transfer-codes; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
require __DIR__.'/Support/transfer-input-fixture.php';
require_once __DIR__.'/Support/fixture-cases.php';
require_once __DIR__.'/Support/money-receipt.php';
require_once __DIR__.'/Support/ConsumerFixtures.php';
use App\Models\Service;
use Illuminate\Support\Facades\{DB, Queue};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Tests\ConsumerFixtures;
// Code submission, the 30-day cutoff and the failed credit retry, each on its own paid transfers of the one
// prepared transfer-input fixture. The reset restores rows, triggers, listeners, ini settings and the clocks.
// Pin each case to the prepared read and Carbon clocks explicitly, whatever a reset restores.
$pinned = [$clock->now(), Carbon\Carbon::getTestNow(), Carbon\CarbonImmutable::getTestNow()];
// Carts take their ULID from the real clock and randomness: give each case the same fixed sequence.
$ulids = static function (): void {
    $next = 0;
    Illuminate\Support\Str::createUlidsUsing(static function () use (&$next): Symfony\Component\Uid\Ulid { return new Symfony\Component\Uid\Ulid(sprintf('01K0000000000000000000%04d', ++$next)); });
};
$pin = static function () use ($clock, $pinned, $ulids): void { [$clock->instant, $native, $immutable] = $pinned; Carbon\Carbon::setTestNow($native); Carbon\CarbonImmutable::setTestNow($immutable); $ulids(); };
nativeFixtureCases([
    'input' => static function () use ($pin, $new, $inputs, $post, $user, $other, $now, $clock, $product, $refunds): void {
        $pin();
        $op=$new(placeholderComFixtureName('transfer-input-placeholder.com')); $inputs->paymentAccepted($op->id);
        same('Domain transfer: transfer-input-placeholder.com (1 year, added to the current expiry date)', App\Models\InvoiceItem::findOrFail($op->invoice_item_id)->description, 'Transfer promises an added year without guessing an unknown expiry');
        $paid=$op->fresh()->policy['paid_at']; StoredWait::missingCode($op)->check('Paid code missing');
        $nativeBeforeReplay=nativeFinancialSnapshot($op);$operationBeforeReplay=$op->fresh()->getRawOriginal();
        $inputs->paymentAccepted($op->id); same($paid,$op->fresh()->policy['paid_at'],'Payment replay preserves cutoff');
        same($operationBeforeReplay,$op->fresh()->getRawOriginal(),'Payment replay preserves operation bytes');
        same($nativeBeforeReplay,nativeFinancialSnapshot($op),'Payment replay preserves native/financial state');
        foreach(['',str_repeat('x',513),"bad\nvalue",[1],"bad\x7fvalue"] as $invalid){commerceReject(fn()=>$inputs->submitCode($post($user,$invalid),$op->id));}
        foreach([[$other,'POST',false],[$user,'GET',false],[$user,'POST',true]] as [$actor,$method,$query]){
            commerceReject(fn()=>$inputs->submitCode($post($actor,'synthetic',$method,$query),$op->id));
        }
        \Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeSchema::install();
        same(false,\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeCandidates::inputsReady($op->fresh()),'Missing code is not runnable');
        $code='  Synthetic:Case-Sensitive  ';
        same(null,$inputs->submitCode($post($user,$code),$op->id),'No code/model response');
        same($code,$op->fresh()->payload['epp'],'Exact bytes preserved');
        same('queued',$op->fresh()->state,'Saved paid code no longer asks staff for the code');
        same(null,$op->fresh()->safe_code,'Saved paid code clears its missing-code reason');
        expect(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeCandidates::inputsReady($op->fresh()),'Saved paid code is runnable on the next scan');
        $raw=DB::table('domains_operations')->where('id',$op->id)->first();
        expect(!str_contains($raw->payload,$code) && !str_contains(json_encode($op->fresh()),$code),'Encrypted and hidden');
        expect(!DB::table('properties')->where('value',$code)->exists(),'No native property code');
        ini_set('zend.exception_ignore_args','0'); $failSave=true; $private=bin2hex(random_bytes(24));
        Operation::updating(static function(Operation $row)use($op,&$failSave){if($failSave && $row->id===$op->id){throw new RuntimeException('Synthetic store failure');}});
        try{$inputs->submitCode($post($user,$private),$op->id);expect(false,'Injected persistence failure');}
        catch(DomainException $error){
            $diagnostic=$error->getMessage().print_r($error->getTrace(),true).$error->getTraceAsString().json_encode($error->getTrace(),JSON_THROW_ON_ERROR);
            expect(!str_contains($diagnostic,$private),'Persistence error trace hides code');same(null,$error->getPrevious(),'No captured transaction cause');
            foreach($error->getTrace()as$frame){foreach($frame['args']??[]as$arg){if($arg instanceof Closure){expect(!array_key_exists('code',(new ReflectionFunction($arg))->getStaticVariables()),'No captured code closure');}}}
        }finally{$failSave=false;ini_set('zend.exception_ignore_args','1');}
        expect(TransferInputs::validCode(str_repeat('x',512)),'512-byte upper boundary');
        $inputs->submitCode($post($user,'replacement'),$op->id);
        commerceReject(fn()=>operationWrite($op->fresh(),['payload'=>[...$op->fresh()->payload,'epp'=>'ordinary-edit']]));
        commerceReject(fn()=>operationWrite($op->fresh(),['policy'=>[...$op->fresh()->policy,'paid_at'=>$now->modify('+1 day')->format(DATE_ATOM)]]));
        $unpaid=$new(placeholderComFixtureName('transfer-unpaid-placeholder.com'),false); $inputs->submitCode($post($user,'prepaid'),$unpaid->id);
        StoredWait::codeBeforePayment($unpaid)->check('Unpaid code never starts clock or claims the transfer');
    },
    'cutoff' => static function () use ($pin, $new, $inputs, $post, $user, $other, $now, $clock, $product, $refunds): void {
        $pin();
        $op=$new(placeholderComFixtureName('transfer-saved-code-placeholder.com'));$inputs->paymentAccepted($op->id);$inputs->submitCode($post($user,'replacement'),$op->id);
        $timeout=$new(placeholderComFixtureName('transfer-timeout-placeholder.com')); $inputs->paymentAccepted($timeout->id);
        $clock->instant=$now->modify('+30 days -1 second'); same(null,$inputs->expireMissingCode($timeout->id),'No early timeout');
        // The same deadline decides whether an unsent transfer may still go to the registrar.
        expect(TransferInputs::beforeDeadline($op->fresh(),$clock->now()),'A paid transfer can still be sent before its deadline');
        $inputs->submitCode($post($user,'last-second'),$op->id);
        $clock->instant=$now->modify('+30 days');
        expect(!TransferInputs::beforeDeadline($op->fresh(),$clock->now()),'A transfer at its deadline is not sent');
        commerceReject(fn()=>$inputs->submitCode($post($user,'too-late'),$timeout->id));
        commerceReject(fn()=>$inputs->submitCode($post($user,'too-late'),$op->id));
        same(null,$inputs->expireMissingCode($op->id),'Saved code prevents automatic credit');
        $ledger=DB::table('invoice_transactions')->orderBy('id')->get()->toJson(); $payment=App\Models\InvoiceTransaction::where('invoice_id',$timeout->invoice_id)->sole();
        $result=$inputs->expireMissingCode($timeout->id); same(['amount'=>$timeout->amount,'currency'=>'USD'],$result,'transfer.no-code: Exact cutoff native account credit');
        same('transfer_code_timeout',$timeout->fresh()->safe_code,'Timeout disposition retained');
        $closed = $timeout->fresh();
        expect(RefundProof::transferTimeout($closed, $closed->domain), 'A never-entered code proves timeout');
        $closed->policy = [...$closed->policy, 'code_cleared' => true];
        expect(!RefundProof::transferTimeout($closed, $closed->domain), 'A cleared code cannot prove missing-input timeout');
        same('cancelled',Service::find($timeout->service_id)->status,'Unsent transfer service cancelled');
        same('transfer_rejected',$timeout->domain->fresh()->status,'Transfer lifecycle rejected');
        same($timeout->domain->domain,$timeout->domain->fresh()->reservation_name,'Reservation retained after refund');
        $return=MoneyReceiptGateway::signedCredit($timeout,'refund',[$payment->id=>\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor($timeout->amount)]);
        same($ledger,DB::table('invoice_transactions')->where('id','!=',$return->id)->orderBy('id')->get()->toJson(),'Native history preserved'); $settled=nativeFinancialSnapshot($timeout);
        same(null,$inputs->expireMissingCode($timeout->id),'No repeated credit'); same($settled,nativeFinancialSnapshot($timeout),'Replay leaves signed history and credit unchanged');
        commerceReject(fn()=>$inputs->submitCode($post($user,'after-refund'),$timeout->id));
    },
    'refund-retry' => static function () use ($pin, $new, $inputs, $post, $user, $other, $now, $clock, $product, $refunds): void {
        $pin();
        $user->credits()->create(['currency_code'=>'USD','amount'=>'0.00']);
        $clock->instant=$now;
        // Credit failure keeps action-specific rejection; the existing bounded26 retry completes once.
        $retry=$new(placeholderComFixtureName('transfer-credit-retry-placeholder.com')); $inputs->paymentAccepted($retry->id); $clock->instant=$now->modify('+30 days');
        DB::unprepared("CREATE TRIGGER fail_transfer_credit BEFORE UPDATE ON credits BEGIN SELECT RAISE(ABORT, 'synthetic failure'); END");
        try{$inputs->expireMissingCode($retry->id);expect(false,'Credit fails');}catch(Illuminate\Database\QueryException){}
        DB::unprepared('DROP TRIGGER fail_transfer_credit');
        same('transfer_rejected',$retry->domain->fresh()->status,'Rejected lifecycle survives credit failure');same('cancelled',Service::find($retry->service_id)->status,'Service closes with timeout disposition');
        same('rejected',$retry->fresh()->state,'Disposition survives failed credit');
        // Use the fixture's fresh catalogue instant for competing checkout, isolating reservation authority.
        $clock->instant=$now; $counts=[Service::count(),Domain::count(),Operation::count(),App\Models\Invoice::count()];
        foreach([$user,$other]as$buyer){$cart=commerceCart($buyer);commerceAdd($cart,$product,$retry->domain->domain);commerceCheckout($buyer,$cart);
            same($counts,[Service::count(),Domain::count(),Operation::count(),App\Models\Invoice::count()],'Pending credit blocks same/foreign owner checkout without native writes');}
        same($retry->domain->domain,$retry->domain->fresh()->reservation_name,'Failed credit retains retry identity');
        $clock->instant=$now->modify('+30 days'); refundTurn(); $returned=MoneyFacts::returnOf($retry->fresh()); expect($returned!==null,'Existing refund retry includes transfer'); $settled=nativeFinancialSnapshot($retry); refundTurn(); same([$returned,$settled],[MoneyFacts::returnOf($retry->fresh()),nativeFinancialSnapshot($retry)],'Retry once');
        $clock->instant=$now;$cart=commerceCart($other);commerceAdd($cart,$product,$retry->domain->domain);commerceCheckout($other,$cart);
        same(null,$retry->domain->fresh()->reservation_name,'Completed credit allows replacement');same(2,Domain::where('domain',$retry->domain->domain)->count(),'New owner checkout succeeds after credit');
        expect(MoneyFacts::returnOf($retry->fresh())!==null,'Replacement retains original once-credit evidence');
        $clock->instant=$now;
    },
    // A customer who missed the code deadline can order the same name again once the card refund finished, and so can
    // anyone else. Money kept for another line on the invoice doesn't matter.
    'card-return' => static function () use ($pin, $new, $inputs, $user, $other, $now, $clock, $product, $offers, $native, $bindings, $reads): void {
        $pin();
        require_once __DIR__.'/Support/storefront.php';require dirname(__DIR__).'/Domains/routes/web.php';require dirname(__DIR__).'/Domains/routes/owned.php';storefrontViews();$session=app('request')->session();
        class_exists('Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe',false)||class_alias(MoneyReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
        App\Models\Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic card','type'=>'gateway','enabled'=>true]);
        MoneyReceiptGateway::$lost=false;MoneyReceiptGateway::$outcome='pending';
        $op=$new(placeholderComFixtureName('transfer-card-return-placeholder.com'),false);$name=$op->domain->domain;
        DB::transaction(static fn()=>$op->invoice->items()->create(['description'=>'Hosting','price'=>'5.00','quantity'=>1]));
        checkedWait(StoredWait::missingCode($op),static function()use($op,$inputs):void{
            App\Helpers\ExtensionHelper::addPayment($op->invoice->fresh(),'AeStripe',$op->invoice->fresh()->total,'0.00','synthetic-card-transfer');$inputs->paymentAccepted($op->id);
        },static fn()=>MoneyReceiptGateway::$sends,'The card payment waits for the code');
        $rdap=new Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap(static fn($url)=>['status'=>200,'body'=>json_encode(str_contains($url,'dns.json')?['services'=>[[['com'],['https://rdap.example.com/']]]]
            :['objectClassName'=>'domain','ldhName'=>$name,'status'=>['active'],'events'=>[['eventAction'=>'registration','eventDate'=>'2020-01-01T00:00:00Z'],['eventAction'=>'expiration','eventDate'=>'2027-01-01T00:00:00Z']]])]);
        $eligibility=activeFixtureEligibility($bindings,$clock,$offers,new Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck($rdap));
        $controller=new Paymenter\Extensions\Servers\Domains\Http\Controllers\StorefrontController(activeFixtureStorefront($offers,$native,$bindings,$eligibility,$clock));
        $search=static function($actor)use($controller,$name,$session):string{
            app('request')->cookies->remove('cart');Illuminate\Support\Once::flush();
            $r=Illuminate\Http\Request::create('/domains/check','POST',['domain'=>$name,'mode'=>'transfer']);$r->setLaravelSession($session);$r->setUserResolver(static fn()=>$actor);
            $r->merge(['_request_key'=>Paymenter\Extensions\Servers\Domains\Http\FormKeys::issue($r,'search')]);
            return $controller->check($r)->getData(true)['status'];
        };
        $reads->available=false;$reads->transferable=true; // The name is registered elsewhere, so it can transfer.
        same(['in_account','transfer_refused'],[$search($user),$search($other)],'An open order keeps the name');
        $clock->instant=$now->modify('+30 days');$inputs->expireMissingCode($op->id);$clock->instant=$now;
        same(['original_payment','transfer_rejected'],[$op->fresh()->return_to,$op->domain->fresh()->status],'The missed deadline closes the order and starts the card refund');
        same(['in_account','transfer_refused'],[$search($user),$search($other)],'A refund that is still pending keeps the name');
        MoneyReceiptGateway::complete($op->invoice,array_key_first(MoneyReceiptGateway::$returns));
        same(500,Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney::project((int)$op->invoice_id)['N'],'The hosting money stays on the invoice');
        same(['transferable','transferable'],[$search($user),$search($other)],'A finished refund frees the name for everyone');
        $cart=commerceCart($user);commerceAdd($cart,$product,$name);
        checkedAttempt([null,2],static fn()=>commerceCheckout($user,$cart),
            static fn()=>[$op->domain->fresh()->reservation_name,Domain::where('domain',$name)->count()],'The same customer can order the transfer again');
        $repairs=static fn()=>DB::table('domains_obligation_alerts')->where('domain_id',$op->domain_id)->where('code','refund_repair')->count();
        same(0,$repairs(),'The finished refund needs no repair');Queue::fake();$work=new RuntimeWork($clock,new RuntimePorts);
        for($turn=0;$turn<3;$turn++){Illuminate\Support\Facades\Cache::flush();fixtureScan('refund',(int)$op->server_id);$work->tickOperations();$clock->instant=$clock->now()->modify('+61 seconds');}
        same([0,1],[$repairs(),MoneyReceiptGateway::$sends],'The automatic retry leaves the finished refund of the released name alone');$clock->instant=$now;
        same('in_account',$search($user),'The new order keeps the name');$reads->available=true;$reads->transferable=false;
    },
    // The paused-site check certifies only unpaid or held never-sent work: a paid transfer still missing its code keeps the
    // site from pausing, and containment refuses it, until the code arrives or staff hold it.
    'paused-gate' => static function () use ($pin, $new): void {
        $pin();
        $op=$new(placeholderComFixtureName('transfer-paused-gate-placeholder.com'));
        $scope=['servers'=>[(int)$op->server_id]];$snapshot=ConsumerFixtures::lifecycleSnapshot($scope);
        same(false,$snapshot['paused'],'A paid transfer missing its code is not paused work');
        try{DB::transaction(fn()=>ConsumerFixtures::containNeverSent($scope,$snapshot['digest'],['request:'.$op->id]));$refusal=null;}catch(DomainException $e){$refusal=$e->getMessage();}
        same('request:'.$op->id.' is not never-sent unpaid work.',$refusal,'Containment refuses a paid code wait as not unpaid work');
        StoredWait::missingCode($op)->check('The refused containment leaves the code wait');
    },
    // A consumer's code-given transfer is its own paid checkout, named by the invoice item, saved through the customer code writer.
    'consumer-code' => static function () use ($pin, $new): void {
        $pin();
        $op=$new(placeholderComFixtureName('transfer-consumer-code-placeholder.com'));$holding='holding:'.$op->domain_id;
        try{ConsumerFixtures::seedRequest($holding,'transfer_with_code');$refusal=null;}catch(DomainException $e){$refusal=$e->getMessage();}
        same('A transfer with its code needs the invoice item of a paid transfer checkout. Pass that invoice item id.',$refusal,'A code-given transfer without its invoice item is refused with the fix');
        StoredWait::missingCode($op)->check('The refused fixture leaves the code wait');
        same(['request'=>'request:'.$op->id,'state'=>'queued','safe_code'=>null],ConsumerFixtures::seedRequest($holding,'transfer_with_code',(int)$op->invoice_item_id),'The fixture reports the released request');
        StoredWait::codeQueued($op)->check('The fixture code saved through the customer writer releases the paid transfer');
        expect(!\Paymenter\Extensions\Servers\Domains\Contracts\Reads::transferAwaitsCode(Service::findOrFail($op->service_id)),'A transfer service with its code does not ask for it');
    },
], compact('clock', 'inputs', 'refunds', 'user', 'other', 'product', 'invoiceBinding', 'adapter', 'eligibility'));
$nativeSuccessful=true;echo "Native transfer input, cutoff and credit retry scenarios passed\n";
