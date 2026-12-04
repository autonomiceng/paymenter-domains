<?php
// TEST transfer policy boundaries; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/management.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment,Query,Action};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Services\{EnomTestTransfer as Policy,EnomTestRegistration,WriteAcceptance};
app()->instance(Clock::class,$clock);[$d,$driver]=$holding(placeholderComFixtureName('transfer-policy-placeholder.com'));$binding=$driver->capabilities()->binding;
config(['domains.enom_writes.registration'=>false,'domains.enom_writes.renewal'=>false,'domains.enom_writes.management'=>false,'domains.enom_writes.transfer'=>true,'domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true]);
app()->offsetUnset(\Paymenter\Extensions\Servers\Domains\Services\RuntimePorts::class);\Paymenter\Extensions\Servers\Domains\Services\Runtime::register();
expect(Policy::enabled($binding),'Independent TEST transfer policy');
foreach([false,'true',1,null] as $value){config(['domains.enom_writes.transfer'=>$value]);expect(!Policy::enabled($binding),'Strict boolean transfer opt-in');}config(['domains.enom_writes.transfer'=>true]);
foreach(['live','',null] as $value){config(['domains.enom_identity.environment'=>$value]);expect(!Policy::deploymentEnabled(),'TEST deployment identity only');expect(!Policy::enabled($binding),'TEST identity only');expect(str_contains(Policy::reason(),'not test'),'Identity refusal reason');}config(['domains.enom_identity.environment'=>'test']);
config(['domains.enom_catalogue.enabled'=>false]);expect(!Policy::deploymentEnabled(),'TEST deployment catalogue required');expect(!Policy::enabled($binding),'TEST catalogue required');config(['domains.enom_catalogue.enabled'=>true]);
foreach([new AccountBinding('enom',1,Environment::Live,'other'),new AccountBinding('namesilo',1,Environment::Test,'other')] as $wrong){expect(!Policy::enabled($wrong),'Registrar and environment binding');}
$op=new Operation(['action'=>'transfer','registrar_key'=>'enom','state'=>'queued']);expect(EnomTestRegistration::applies($op),'Queued TEST transfer is scoped');
foreach(['running','uncertain','succeeded','held'] as $state){$op->state=$state;expect(!EnomTestRegistration::applies($op),'Retained attempts cannot enter a new send scope');}$op->state='queued';
foreach(['register','renew','lock'] as $action){$op->action=$action;expect(!EnomTestRegistration::applies($op),'Transfer scope action exact');}$op->action='transfer';$op->registrar_key='namesilo';expect(!EnomTestRegistration::applies($op),'Enom scope only');$op->registrar_key='enom';
config(['domains.enom_writes.transfer'=>false]);expect(!EnomTestRegistration::applies($op),'Scope rechecks deployment');config(['domains.enom_writes.transfer'=>true]);
DB::enableQueryLog();DB::flushQueryLog();$factory=EnomTestRegistration::factory($binding);$ports=$factory();same([],DB::getQueryLog(),'Transfer factory no query or provider request');DB::disableQueryLog();same(['register'=>false,'transfer'=>true],$ports['acquisition']->gates(),'Transfer independent of registration');
$accepted=fixtureOfferFacts($binding);$row=$accepted->endings['com'];$row['register']=[1];$row['transfer']=[];
$save=static function($row)use($binding,$accepted):void{fixtureObserveOfferFacts($binding,[...$accepted->endings,'com'=>$row]);};$save($row);
App\Models\Server::findOrFail($binding->serverId)->settings()->updateOrCreate(['key'=>Policy::KEY],['encrypted'=>true,'type'=>'string','value'=>json_encode(['fingerprint'=>$binding->fingerprint,...Policy::protocol()],JSON_THROW_ON_ERROR)]);
$op->domain_id=$d->id;$op->term=1;same('write_acceptance_required',EnomTestRegistration::localHoldReason($binding,$op),'Transfer annual terms independent of registration terms');
$row['register']=[];$row['transfer']=[1];$save($row);\Paymenter\Extensions\Servers\Domains\Services\BalanceSchema::install();DB::table(\Paymenter\Extensions\Servers\Domains\Services\BalanceSchema::TABLE)->updateOrInsert(['server_id'=>$binding->serverId,'account_fingerprint'=>$binding->fingerprint],['amount'=>'100.00','currency'=>'USD','source'=>'manual','read_at'=>$clock->now()->getTimestamp(),'attempted_at'=>$clock->now()->getTimestamp(),'last_error_code'=>null]);same(null,EnomTestRegistration::localHoldReason($binding,$op),'Accepted transfer annual terms and fresh USD evidence admit local preflight');DB::table(\Paymenter\Extensions\Servers\Domains\Services\BalanceSchema::TABLE)->where('server_id',$binding->serverId)->update(['last_error_code'=>'balance_unknown']);same(null,EnomTestRegistration::localHoldReason($binding,$op),'Cached balance failure must not block fresh transfer preflight');$account=\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$binding->serverId)->sole();$runtime=new \Paymenter\Extensions\Servers\Domains\Services\RuntimePorts;expect($runtime->registered($account),'Transfer-only runtime registered');expect($runtime->accepted($account),'Transfer-only runtime composed');
$seen=null;$acceptance=new WriteAcceptance($binding,true,true,25,null,static function($b,$lock,$query=null)use(&$seen):bool{$seen=$query;return false;},catalogue: $GLOBALS['caps']??null);
$query=new Query('transfer-policy-placeholder.com',Action::Transfer,1);commerceReject(fn()=>$acceptance->requireCurrent($binding,$query,$op));expect($seen===$query,'Current protocol predicate receives action and name under authority checks');
echo "TEST transfer deployment, binding, scope and pure composition guards passed\n";$nativeSuccessful=true;
