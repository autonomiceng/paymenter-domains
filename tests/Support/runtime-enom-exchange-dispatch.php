<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/runtime-enom-exchange-fixture.php';
use Illuminate\Support\Facades\{Cache,DB};
use Paymenter\Extensions\Servers\Domains\Contracts\{AccountVerifier,ReadLimiter};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Capabilities,CostUnit,Disposition,DriverResult,Environment,Evidence,Money,QuoteEvidence,RequestBudget,RequestContext,RequestOrigin,ResultReason,SendState};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{
    AccountBindings, AccountReadBudget, WriteAcceptance, WriteFeatures,
};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{CheckoutEligibility, InvoiceBinding};
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{NativeCatalogue, PriceCatalogue};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Tests\FakeRegistrar;
use function Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire;
foreach(['register','transfer','register'] as $i=>$action){
    $clock->at=$clock->at->modify('+61 seconds');Cache::flush();
    $op=$new(placeholderComFixtureName('authenticated-'.$i.'-placeholder.com'),$action);
    config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true]);resetWire(['reply'=>$reply]);
    // Reentrant workers model an overlapping delivery after sealing, before the reply. The transport turns anything thrown
    // here into a failed send, so the hook only records what it saw and the checks run after the worker returns.
    $duplicate=[];$GLOBALS['enomWire']['during']=static function(array $form)use(&$duplicate,$op,$worker,$binding,$clock,$limiter){
        if($duplicate!==[]||!in_array($form['Command']??null,['Purchase','TP_CreateOrder'],true)){return;}
        $held=$op->fresh();$sealed=$held->acquisitionAttemptFacts();$duplicate[]=null;$worker->operation($op->id);$after=$op->fresh();$kept=$after->acquisitionAttemptFacts();
        $context=new RequestContext($binding,RequestOrigin::Interactive,$clock->now()->modify('+20 seconds'),new RequestBudget(1),$clock,$limiter);
        $entered=false;$shared=false;
        try{$context->withinRead($binding,static function()use(&$entered){$entered=true;});}
        catch(\Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred){$shared=true;}
        $duplicate=[[[$sealed?->token->attemptId,true,true,false,$held->transition_revision],[$kept?->token->attemptId,$sealed?->sealed(),$kept?->sealed(),$kept?->released,$after->transition_revision],[$shared,$entered]]];
    };
    $worker->operation($op->id);
    same(1,count($duplicate),'The duplicate worker runs once, during the sealed send');
    same($duplicate[0][0]??'expected values',$duplicate[0][1]??'hook did not finish','Duplicate worker cannot steal live seal');
    same([true,false],$duplicate[0][2]??null,'Interactive reader shares physical slot with background write');
    $monetaryForms = array_filter($GLOBALS['enomWire']['forms'], static fn($form) => in_array($form['Command'] ?? null, ['Purchase', 'TP_CreateOrder', 'Extend'], true));
    same(1,count($monetaryForms),'One authenticated monetary send: '.json_encode([
        'state'=>$op->fresh()->state,'safe_code'=>$op->fresh()->safe_code,'attempt'=>$op->fresh()->acquisitionAttempt()?->attempt(),
        'commands'=>array_column($GLOBALS['enomWire']['forms'],'Command'),
        'config'=>[config('domains.enom_identity.environment'),config('domains.enom_catalogue.enabled'),config('domains.enom_writes.registration')],
    ]));
    $formsAfterDispatch = count($GLOBALS['enomWire']['forms']);
    same('pending',$op->fresh()->state,'Acknowledgement never completes acquisition');same('sealed',($op->fresh()->acquisitionAttempt()?->attempt() ?? [])['seal'],'Actual paid operation sealed');if($action==='register'){$registered=$op->fresh();}
    $freshPorts=installedRuntimePorts();$freshPorts->register($binding->fingerprint,$auth->enomRuntimeFactory($binding,$clock,$features,$accepted,$renewalAccepted,$precheck));
    Cache::flush();(new RuntimeWork($clock,$freshPorts))->operation($op->id);same($formsAfterDispatch,count($GLOBALS['enomWire']['forms']),'Reconstructed worker never replays');
    expect(DB::table('domains_read_budgets')->where('server_id',$binding->serverId)->value('used')>=1,'Physical send counted');
}
$clock->at=$clock->at->modify('+61 seconds');Cache::flush();$op=$new(placeholderComFixtureName('lost-after-send-placeholder.com'));resetWire(['timeout'=>true]);$worker->operation($op->id);
same('uncertain',$op->fresh()->state,'Timeout after send remains uncertain');same(1,count($GLOBALS['enomWire']['forms']),'Timeout sends once');
Cache::flush();$worker->operation($op->id);same(1,count($GLOBALS['enomWire']['forms']),'Timeout never replayed');
expect(!str_contains(json_encode($op->fresh()->acquisitionAttempt()?->attempt()),'SYNTHETIC-WIRE-TOKEN'),'No credentials retained in outcome');
echo "Installed exchange acquisition routing passed.\n";
require __DIR__.'/runtime-enom-held.php';
