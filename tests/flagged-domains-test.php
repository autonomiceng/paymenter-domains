<?php
// Each domain staff must act on, once, for a host's own list of open work. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-tlds.php';
use Illuminate\Support\Facades\{Auth, DB};
use Paymenter\Extensions\Servers\Domains\Contracts\Reads;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
staffData(); tldPanel(); Auth::logout();
Operation::query()->update(['state'=>'succeeded']);
$account=Account::where('server_id',2)->sole(); $domain=Domain::where('server_id',2)->sole();
$order=static fn(string $state,?string $code=null,string $action='renew')=>Operation::create(operationRow([
    'server_id'=>2,'registrar_key'=>'enom','account_fingerprint'=>$account->account_fingerprint,'domain_id'=>$domain->id,'service_id'=>$domain->service_id,
    'authority_generation'=>1,'operation_key'=>'flagged-'.Operation::count(),'action'=>$action,'state'=>$state,'safe_code'=>$code,'funding_basis'=>'paid_invoice',
    'payload'=>[],'policy'=>[],...MoneyFacts::blank()]));
$requests=static fn(bool $on)=>Account::withVerifiedBindingWrite(static fn()=>$account->fresh()->update(['processing_enabled'=>$on]));
$flagged=static function() use($domain): ?array { nextRequest(); return array_column(Reads::flaggedDomains(),null,'id')[$domain->id]??null; };
$pick=static fn(?array $row)=>$row===null?null:[$row['cause'],$row['requests'],preg_replace('#^.*/admin/#','',$row['url'])];
$requests(true);
same(null,$flagged(),'A domain with nothing open is not listed');
$held=$order('held','renewal_state_unconfirmed'); $second=$order('held','renewal_state_unconfirmed','nameservers');
$row=$flagged();
same(['domain',[$held->id,$second->id],"registrar-requests/$held->id"],$pick($row),'Two requests that wait for staff are one domain, which opens the first');
same([$domain->domain,$domain->service_id,2],[$row['domain'],$row['service'],$row['server']],'The row names the domain, its service and its account');
$says=static fn(?array $row)=>$row['problems']??[];
$alone=static function(array $ids) use($says,$flagged): array { $open=Operation::whereIn('state',['held','uncertain'])->pluck('state','id')->all(); $said=[];
    foreach($ids as $id){Operation::whereKey(array_keys($open))->update(['state'=>'succeeded']);Operation::whereKey($id)->update(['state'=>$open[$id]]);$said[]=$says($flagged())[0]??null;}
    foreach($open as $id=>$state){Operation::whereKey($id)->update(['state'=>$state]);} return $said; };
[$paidSays,$changeSays]=$alone([$held->id,$second->id]);
same([2,false,[$paidSays,$changeSays]],[count($row['problems']),$paidSays===$changeSays,$says($row)],'It has one problem for each request, the paid one first, with nobody signed in');
$expires=$domain->getRawOriginal('provider_expires_at'); DB::table('domains_domains')->where('id',$domain->id)->update(['provider_expires_at'=>null]);
same(['domain',[$held->id,$second->id],"domains/$domain->id"],$pick($flagged()),'staff.flagged-domains: A domain with an alert of its own and a request is one row, which opens the domain');
$all=$says($flagged());
same([3,0,2],[count($all),array_search($paidSays,$all,true),array_search($changeSays,$all,true)],'A paid request comes before the domain itself, and a change to it after');
Operation::whereKey([$held->id,$second->id])->update(['state'=>'succeeded']);
same(['domain',[],"domains/$domain->id"],$pick($flagged()),'The alert stays when the requests are done');
DB::table('domains_domains')->where('id',$domain->id)->update(['provider_expires_at'=>$expires]);
same(null,$flagged(),'It ends with its cause');

$funds=$order('held','registrar_balance_insufficient');
same(['account_waits',[$funds->id]],array_slice($pick($flagged()),0,2),'A paid request that needsStaff() counts waits for the account');
Operation::whereKey($held->id)->update(['state'=>'held']);
same(['domain',[$held->id,$funds->id],"registrar-requests/$held->id"],$pick($flagged()),'Another request of that domain still needs staff');
Operation::whereKey($held->id)->update(['state'=>'succeeded']);
// Only the wait itself is the account's to say. A stopped sync and a renewal that costs more than it was sold for stay the domain's own, also when the alert names that request.
$op=Operation::findOrFail($funds->id); $op->policy=['price'=>['staff_alert'=>'below_cost']]; $op->save(); DB::table('domains_operations')->where('id',$funds->id)->update(['base_expires_at'=>$expires]);
$alert=static fn(string $code)=>ObligationAlerts::record($domain->fresh(),$code,time(),(int)$funds->id);
$alert('held_obligation'); $alert('renewal_funds');
same('account_waits',$flagged()['cause'],'Alerts about the wait add nothing to the account');
$alert('below_cost'); $cost=$flagged(); $costSays=$says($cost);
same(['domain',[$funds->id],"domains/$domain->id",1],[...$pick($cost),count($costSays)],'A renewal that waits for funds keeps its cost alert');
$work=DB::table('domains_observation_work')->insertGetId(['server_id'=>2,'account_fingerprint'=>$account->account_fingerprint,'domain_id'=>$domain->id,'phase'=>'holding',
    'generation'=>$domain->authority_generation,'due_at'=>0,'safe_code'=>'records_incomplete','tries'=>5]);
$both=$says($flagged());
same([2,true],[count($both),in_array($costSays[0],$both,true)],'The stopped sync and the cost are two problems, and the wait is none');
DB::table('domains_obligation_alerts')->where('domain_id',$domain->id)->where('code','below_cost')->delete(); $sync=$says($flagged());
same([1,true],[count($sync),in_array($sync[0],$both,true)],'The stopped sync stays without the cost alert');
Operation::whereKey($held->id)->update(['state'=>'held']);
same([$paidSays,...$sync],$says($flagged()),'And after another request that needs staff');
Operation::whereKey($held->id)->update(['state'=>'succeeded']); DB::table('domains_observation_work')->where('id',$work)->delete();
same('account_waits',$flagged()['cause'],'Once both are gone, only the account waits');
DB::table('domains_obligation_alerts')->where('domain_id',$domain->id)->delete();
$reads=static function(): int { nextRequest(); $queries=0; DB::listen(static function() use(&$queries): void { $queries++; }); Reads::flaggedDomains(); return $queries; };
$few=$reads(); for($i=0;$i<20;$i++){$order('held','registrar_balance_insufficient');}
same($few,$reads(),'More waiting requests cost no more reads');
Operation::where('safe_code','registrar_balance_insufficient')->update(['state'=>'succeeded']);
DB::table('domains_domains')->where('id',$domain->id)->update(['account_fingerprint'=>str_repeat('f',64)]);
same('account_missing',$flagged()['cause']??null,'A domain whose registrar account is not connected says so');
$nativeSuccessful=true;echo "Each domain staff must act on is listed once.\n";
