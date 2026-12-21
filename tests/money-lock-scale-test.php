<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Small regression pass: N=5/15 at C=1, plus N=5 at C=2, over all four paths.
// Optional research matrix (N=5/20/50 x C=1/2/4), outside the default suite:
// DOMAINS_TEST_MONEY_SCALE_FULL_MATRIX=1 python3 scripts/test.py --jobs 1 --only tests/money-lock-scale-test.php
$moneyScaleCells = [[5,1],[15,1],[5,2]]; $moneyScaleHistory = false;
if (getenv('DOMAINS_TEST_MONEY_SCALE_FULL_MATRIX') === '1') {
    $moneyScaleCells = [];
    foreach ([5,20,50] as $n) { foreach ([1,2,4] as $customers) { $moneyScaleCells[] = [$n,$customers]; } }
}
require __DIR__.'/Support/money-lock-scale.php';
$nativeSuccessful=false;
$owner=commerceUser();$credit=App\Models\Credit::create(['user_id'=>$owner->id,'currency_code'=>'USD','amount'=>'0.00']);
$old=[];for($i=0;$i<101;$i++){$old[]=$make($owner->id,'closed_fresh');}
$refunds->creditRetired($account);$refunds->creditRetired($account);$before=$credit->fresh()->amount;
$late=$make($owner->id,'closed_fresh');$interrupted=false;$visited=[];
App\Models\Invoice::retrieved(static function($invoice)use($old,$clock,&$interrupted,&$visited){
    if(in_array('creditClosed',array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,40),'function'),true)){
        $visited[$invoice->id]=true;if(!$interrupted&&$invoice->id===$old[0]->invoice_id){$interrupted=true;$clock->instant=$clock->now()->modify('+781 seconds');}
    }
});
$runtime=new \Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork($clock,new \Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts);
for($turn=0;$turn<5;$turn++){Illuminate\Support\Facades\Cache::flush();$clock->instant=$clock->now()->modify('+61 seconds');$runtime->tickOperations();if($turn===0){same([$old[0]->invoice_id],array_keys($visited),'No second money row enters after the tick budget expires');}}
expect($interrupted&&MoneyFacts::lateReturns($late->fresh())!==[],'Interrupted receipt pass recovers the late payment beyond 100 settled invoices through cache loss');
$minor=\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor(...);same($minor($before)+$minor($late->amount),$minor($credit->fresh()->amount),'Late payment posts exactly once');
$nativeSuccessful=true;
