<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/operation-row.php';
require_once __DIR__.'/Support/stored-waits.php';
require __DIR__.'/Support/adoption-confirm.php';
use Illuminate\Support\Facades\{Crypt, DB};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries;
use Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence;
extract(adoptionCommitFixture());
$a=$reader->preview($target,$context);
$d=$commit->confirm($a->ticket(), $staff);
require dirname(__DIR__).'/Domains/routes/owned.php';require dirname(__DIR__).'/Domains/routes/web.php';app('router')->getRoutes()->refreshNameLookups();
require_once __DIR__.'/Support/storefront.php';storefrontViews();
$r=new DomainSummaries();$now=$clock->now()->getTimestamp();
$storeNameservers=static function(NameserverEvidence $fact)use($d):void{$d->update(['observation'=>['nameservers'=>$fact->toArray()+[
    'name'=>$d->domain,'generation'=>$d->authority_generation,'account_fingerprint'=>$d->account_fingerprint]]]);};
$registrarNameservers=NameserverEvidence::observed(['ns1.registration.example','ns2.registration.example'],'namesilo_domain_info',$clock->now());
$storeNameservers($registrarNameservers);
$staleFact=$registrarNameservers->toArray()+['name'=>$d->domain,'generation'=>$d->authority_generation-1,'account_fingerprint'=>$d->account_fingerprint];
$d->update(['observation'=>['nameservers'=>$staleFact]]);$staleSummary=$r->one($owner,$d->id,$now);
same(null,$staleSummary->nameservers,'Prior-generation registrar nameservers are hidden');
$storeNameservers($registrarNameservers);
$initial=$r->one($owner,$d->id,$now);
same(['ns1.registration.example','ns2.registration.example'],$initial->nameservers['nameservers']??null,'Current registration nameservers appear before the first DNS check');
$requested=NameserverEvidence::requested(['ns1.registration.example','ns2.registration.example'],'registration_request',$clock->now());$storeNameservers($requested);
$requestedSummary=$r->one($owner,$d->id,$now);
same('requested',$requestedSummary->nameservers['state']??null,'Requested values remain unconfirmed in the owner summary');
$storeNameservers($registrarNameservers);
same(null,$r->one($staff,$d->id,$now),'Foreign ledger locator is refused');
// The batched list preserves acquisition states without per-row capability reads.
foreach(['transfer_pending'=>['domain.transfer','>Pending transfer<','prog'],'cancelled'=>['domain.cancelled','>Cancelled<','off']] as $status=>[$key,$copy,$tone]){DB::table('domains_domains')->where('id',$d->id)->update(['status'=>$status]);$entry=$r->one($owner,$d->id,$now+62);$list=view('domains::index',['domains'=>new Illuminate\Pagination\LengthAwarePaginator([$entry],1,25)])->render();expect(in_array($key,$entry->stateKeys,true)&&str_contains($list,$copy),'List preserves '.$status);same($tone,\Paymenter\Extensions\Servers\Domains\Presentation\StatusPill::summary($entry)['tone'],'D3 managed state tone '.$status);}
DB::table('domains_domains')->where('id',$d->id)->update(['status'=>'registration_pending']);
$acq=Paymenter\Extensions\Servers\Domains\Models\Operation::create(operationRow(['domain_id'=>$d->id,'service_id'=>$d->service_id,'server_id'=>$d->server_id,'registrar_key'=>$d->registrar_key,'account_fingerprint'=>$d->account_fingerprint,'authority_generation'=>$d->authority_generation,'operation_key'=>'summary-acquisition','action'=>'register',...StoredWait::seed('payment')]));
foreach([[StoredWait::seed('payment'),'domain.awaiting_payment','>Unpaid<','prog'],[['state'=>'held'],'domain.processing','>Under review<','prog'],[['state'=>'uncertain'],'domain.processing','>Pending registration<','prog']] as [$row,$key,$copy,$tone]){$state=$row['state'];DB::table('domains_operations')->where('id',$acq->id)->update($row);$entry=$r->one($owner,$d->id,$now+62);$list=view('domains::index',['domains'=>new Illuminate\Pagination\LengthAwarePaginator([$entry],1,25)])->render();expect(in_array($key,$entry->stateKeys,true)&&str_contains($list,$copy),'List preserves '.$state);same($tone,\Paymenter\Extensions\Servers\Domains\Presentation\StatusPill::summary($entry)['tone'],'D3 acquisition tone '.$state);}
// A cancelled service never offers to take payment, on the list as on the page.
$serviceStatus=DB::table('services')->where('id',$d->service_id)->value('status');DB::table('domains_operations')->where('id',$acq->id)->update(StoredWait::seed('payment'));DB::table('services')->where('id',$d->service_id)->update(['status'=>'cancelled']);
// An order not yet registered has no expiry, so the row reads the cancelled order, not a date.
$expiresAt=DB::table('domains_domains')->where('id',$d->id)->value('provider_expires_at');DB::table('domains_domains')->where('id',$d->id)->update(['provider_expires_at'=>null]);
$entry=$r->one($owner,$d->id,$now+62);same(['cancelled','cancelled',null,null],[$entry->order['state']??null,$entry->statusState,$entry->statusReason,$entry->expiry],'List closes an unpaid order on a cancelled service as a plain cancel');
$row=Paymenter\Extensions\Servers\Domains\Presentation\DomainListRow::expires($entry);same([false,null,null],[$row['missing'],$row['cause']??null,$row['tone']??null],'An unpaid cancel has no Missing mark and no Contact support');
DB::table('domains_domains')->where('id',$d->id)->update(['provider_expires_at'=>$expiresAt]);
DB::table('services')->where('id',$d->service_id)->update(['status'=>$serviceStatus]);
DB::table('domains_domains')->where('id',$d->id)->update(['status'=>'active']);
// The two saved words, and the redemption a registrar read leaves beside a passed expiry.
DB::table('domains_operations')->where('id',$acq->id)->update(['state'=>'succeeded']);$kept=(array)DB::table('domains_domains')->where('id',$d->id)->first(['status','provider_expires_at','observation']);
$passed=(new DateTimeImmutable('@'.$now))->modify('-40 days')->format('Y-m-d');
$redemption=['redemption'=>['identity'=>Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::identity($d->fresh()),'expiry'=>$passed]];
foreach([['domain.expired',['status'=>'expired']],['domain.expired',['status'=>'grace']],
    ['domain.redemption',['status'=>'active','provider_expires_at'=>$passed,'observation'=>Crypt::encryptString(json_encode($redemption))]]] as [$key,$saved]){
    DB::table('domains_domains')->where('id',$d->id)->update([...$kept,...$saved]);$entry=$r->one($owner,$d->id,$now+62);
    expect(in_array($key,$entry->stateKeys,true),'The list tells '.$key.' from the other: '.implode(', ',$entry->stateKeys));same('err',\Paymenter\Extensions\Servers\Domains\Presentation\StatusPill::summary($entry)['tone'],'D3 known expired/grace/redemption is bad');
}
DB::table('domains_domains')->where('id',$d->id)->update($kept);
DB::table('domains_domains')->where('id',$d->id)->update(['status'=>'active']);
// Native and ledger owners are both required, even for a signed-in staff user.
DB::table('services')->where('id',$d->service_id)->update(['user_id'=>$staff->id]);same(null,$r->one($owner,$d->id,$now+22),'Moved native owner refuses ledger owner');same(null,$r->one($staff,$d->id,$now+22),'Moved native owner cannot claim foreign ledger');
$nativeSuccessful=true;echo "Managed summary generation, adoption, expiry boundary, stale retention and native ownership passed.\n";
