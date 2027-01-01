<?php
// Each domain staff must act on, once, for a host's own list of open work. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-tlds.php';
require_once __DIR__.'/Support/acquisition-evidence-fixture.php';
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
// A held registration asks whether it was sent. Its attempt is real, so each one has a history to read.
$registration=static function(string $code,array $row=[]) use($order): Operation { $op=$order('queued',null,'register'); fixturePurchaseAttempt($op,now()->toDateTimeImmutable(),seal:$row===[]);
    DB::table('domains_operations')->where('id',$op->id)->update(['state'=>'held','safe_code'=>$code,...$row]); return $op->fresh(); };
$registration('staff_review_required'); $few=$reads(); for($i=0;$i<5;$i++){$registration('staff_review_required');}
same([6,$few],[count($flagged()['requests']),$reads()],'More held registrations cost no more reads');
Operation::query()->update(['state'=>'succeeded']);
// A free registration whose price went up. Who may see the costs and approve them depends on the reader, and a scheduled job has none.
$gift=static function() use($registration): Operation { $op=$registration('registrar_price_increased',['funding_basis'=>'complimentary']);
    $op->policy=[...$op->policy,'account_complimentary'=>true,'complimentary_cost_review'=>['amount'=>'15.43','usual'=>'8.12']]; $op->save(); return $op; };
$free=$gift(); $costs=static fn($said): bool=>preg_match('/15\.43|8\.12/',json_encode($said))===1;
$staff=staffUser(array_keys(Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::permissions()));
// The domain's own state names this request too while the registration is pending.
foreach(['registration_pending','active'] as $status){ DB::table('domains_domains')->where('id',$domain->id)->update(['status'=>$status]);
    Auth::forgetUser(); $unseen=$flagged(); Auth::setUser($staff); $seen=$flagged();
    expect($costs(Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::reason($free->fresh(),false)),'Staff with the rights see the costs on the request');
    same([[$free->id],1,false],[$unseen['requests']??null,count($says($unseen)),$costs($unseen)],"A free registration held for its price is listed with nobody signed in, without the costs ($status)");
    same($unseen,$seen,"The list says the same whoever is signed in ($status)");
}
Auth::forgetUser();
$few=$reads(); for($i=0;$i<3;$i++){$gift();}
same($few,$reads(),'More free registrations held for their price cost no more reads');
Operation::query()->update(['state'=>'succeeded']);
// One domain's saved data can't be read. It is named, its requests stay, and the other domains are listed as before.
$copy=[...(array)DB::table('domains_domains')->where('id',$domain->id)->first(),'domain'=>'readable-neighbor-placeholder.com','reservation_name'=>'readable-neighbor-placeholder.com','sld'=>'readable-neighbor-placeholder','tld'=>'com','service_id'=>$domain->service_id+1000,'provider_domain_id'=>'readable-neighbor','provider_expires_at'=>null]; unset($copy['id']);
$neighbor=(int)DB::table('domains_domains')->insertGetId($copy);
$op=Operation::findOrFail($held->id); $op->policy=['price'=>['staff_alert'=>'below_cost']]; $op->save(); DB::table('domains_operations')->where('id',$held->id)->update(['state'=>'held','base_expires_at'=>$expires]);
ObligationAlerts::record($domain->fresh(),'operation_review',time(),(int)$held->id); ObligationAlerts::record($domain->fresh(),'below_cost',time(),(int)$held->id);
$list=static function(): array { nextRequest(); return array_column(Reads::flaggedDomains(),null,'id'); };
$saved=DB::table('domains_domains')->where('id',$domain->id)->value('observation'); $other=$list()[$neighbor]??null;
expect($other!==null,'The neighbor needs staff too');
$readable=$says($list()[$domain->id]); ObligationAlerts::record($domain->fresh(),'departure_review',time());
same([2,true],[count($readable),in_array($paidSays,$readable,true)],'The domain has a request and an alert of its own to say');
foreach(['not encrypted'=>'unreadable','not a record'=>Illuminate\Support\Facades\Crypt::encryptString('"text"'),'empty'=>Illuminate\Support\Facades\Crypt::encryptString('null')] as $kind=>$value){
    DB::table('domains_domains')->where('id',$domain->id)->update(['observation'=>$value]); $all=$list(); $row=$all[$domain->id]??[];
    same([$domain->domain,[$held->id],true,$other],[$row['domain']??null,$row['requests']??null,in_array($paidSays,$says($row),true)&&count($says($row))>1,$all[$neighbor]??null],"Saved data that is $kind closes only its own row");
    if($kind==='not encrypted'){same([],array_udiff($readable,$says($row),static fn($a,$b)=>$a<=>$b),'What it said before is still said');}
}
// The same for a request whose own send record can't be read: it still waits for staff.
DB::table('domains_domains')->where('id',$domain->id)->update(['observation'=>$saved]); DB::table('domains_obligation_alerts')->where('domain_id',$domain->id)->delete();
$moving=$order('queued',null,'transfer'); fixturePurchaseAttempt($moving,now()->toDateTimeImmutable()); Operation::whereKey($moving->id)->update(['state'=>'held','safe_code'=>'staff_review_required']);
DB::table(Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema::EVIDENCE)->where('operation_id',$moving->id)->update(['evidence'=>'unreadable']); $all=$list();
same([[$held->id,$moving->id],$other],[$all[$domain->id]['requests']??null,$all[$neighbor]??null],'A request with an unreadable send record is listed with its domain');
expect(Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::status($moving->fresh())['label']!=='','The request list words it too');
$limit=Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries::DAILY_LIMITS[0]; Operation::whereKey($moving->id)->update(['safe_code'=>$limit]);
same([$held->id,$moving->id],$list()[$domain->id]['requests']??null,'Also when nobody can read whether it retries by itself');
Operation::whereKey($moving->id)->update(['state'=>'succeeded']);
// Domains without an alert or a request are found by their saved registrar data alone, read a page at a time.
Operation::whereKey($held->id)->update(['state'=>'succeeded']); $quiet=[];
for($i=0;$i<8;$i++){ $quiet[]=(int)DB::table('domains_domains')->insertGetId([...$copy,'domain'=>"quiet$i-placeholder.com",'reservation_name'=>"quiet$i-placeholder.com",'sld'=>"quiet$i-placeholder",'service_id'=>$domain->service_id+2000+$i,'provider_domain_id'=>"quiet$i",'provider_expires_at'=>$expires]); }
$opened=0; $key=app('encrypter'); // Counts the healthy records opened: they all hold $saved.
Illuminate\Database\Eloquent\Model::encryptUsing(new class($key->getKey(),config('app.cipher'),$saved,$opened) extends Illuminate\Encryption\Encrypter {
    public function __construct(string $key,string $cipher,private string $healthy,private int &$opened){parent::__construct($key,$cipher);}
    public function decrypt($payload,$unserialize=true){$this->opened+=$payload===$this->healthy?1:0;return parent::decrypt($payload,$unserialize);}
});
$scan=static function() use($list,&$opened): array { $opened=0; return [$list(),$opened]; };
[$all,$before]=$scan(); $listed=array_keys($all); same([],array_values(array_intersect([$domain->id,...$quiet],array_keys($all))),'Domains that need nothing are not listed');
foreach(['not encrypted'=>'unreadable','not a record'=>Illuminate\Support\Facades\Crypt::encryptString('"text"'),'empty'=>Illuminate\Support\Facades\Crypt::encryptString('null')] as $kind=>$value){ foreach([$quiet[0],$quiet[7]] as $broken){
    DB::table('domains_domains')->where('id',$broken)->update(['observation'=>$value]); [$all,$after]=$scan();
    same([[...$listed,$broken],true],[array_keys($all),$after<=$before],"Saved data that is $kind is found once, and the domains beside it stay quiet");
    DB::table('domains_domains')->where('id',$broken)->update(['observation'=>$saved]);
} }
Illuminate\Database\Eloquent\Model::encryptUsing($key);
// One failed read in that scan reaches the caller, although the next read would work.
$once=true; DB::listen(static function($query) use(&$once): void { if($once&&str_contains($query->sql,'from "domains_observation_work"')||$once&&str_contains($query->sql,'from `domains_observation_work`')){$once=false;throw new Illuminate\Database\QueryException('fixture',$query->sql,[],new PDOException('gone'));} });
$failed=null; try{$list();}catch(Throwable $error){$failed=$error::class;}
same([false,Illuminate\Database\QueryException::class],[$once,$failed],'A failed read in the first scan is not taken for a domain');
// A database that goes away is no domain's fault, whichever read meets it first: the caller must not take it for a short list.
$left=null; DB::listen(static function($query) use(&$left): void { if($left!==null&&--$left<0){throw new Illuminate\Database\QueryException('fixture',$query->sql,[],new PDOException('gone'));} });
$whole=$reads(); $answered=[];
for($i=0;$i<$whole;$i++){ nextRequest(); $left=$i; try{Reads::flaggedDomains(); $answered[]=$i;}catch(Illuminate\Database\QueryException){} $left=null; }
same([true,[]],[$whole>10,$answered],'A failed database fails the whole read');
// Only the saved record says whether a domain that left was deleted or transferred.
$why=static function(string $policy) use($quiet): string { DB::table('domains_domains')->where('id',$quiet[0])->update(['status'=>'departed','renewal_policy'=>$policy]);
    return Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::status(Domain::findOrFail($quiet[0]))['key']; };
same([Paymenter\Extensions\Servers\Domains\Presentation\DomainStatus::key('departed_deleted'),Paymenter\Extensions\Servers\Domains\Presentation\DomainStatus::key('needs_review')],[$why(Illuminate\Support\Facades\Crypt::encryptString(json_encode(['departure'=>['reason'=>'deleted']]))),$why('unreadable')],'A domain that left is not called transferred when nobody can read why');
DB::table('domains_domains')->whereIn('id',[$neighbor,...$quiet])->delete();
DB::table('domains_domains')->where('id',$domain->id)->update(['account_fingerprint'=>str_repeat('f',64)]);
same('account_missing',$flagged()['cause']??null,'A domain whose registrar account is not connected says so');
$nativeSuccessful=true;echo "Each domain staff must act on is listed once.\n";
