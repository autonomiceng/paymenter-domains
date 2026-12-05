<?php
// Installed synthetic authority/restart proof needs real native funding, locks and encrypted model casts.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-registration-fixture.php';
use Illuminate\Support\Facades\{DB,Schema};
use Paymenter\Extensions\Servers\Domains\Data\{RequestBudget,RequestContext,RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Services\{OperationClaims,ProfileContactOperations,RegistrationProfiles,WriteHeld};
$grants=new OfflineProfileReservation($binding,'registration_contact');
$mode='ok';$writes=0;$reads=0;$nativeExchange=$exchange;$afterReply=null;
$profileExchange=static function($origin,$command,$parameters,$timeout)use(&$mode,&$writes,&$reads,$grants,$nativeExchange,&$afterReply):string {
    same(0,DB::transactionLevel(),'No profile wire work under locks');
    if($command==='contactAdd'){
        $row=Operation::findOrFail($grants->active)->contact_step;
        same('sealed',$row['state'],'Dedicated seal durable before mutation');expect(isset($row['dispatch_at']),'Own send authority consumed before exchange');
        if($mode==='unsent'){throw new RuntimeException('Synthetic prewire refusal');}
        $grants->consumed=true;$writes++;
        if($mode==='lost'){throw new RuntimeException('Synthetic lost contact creation response');}
    }else{$reads++;if($mode==='readfail'){throw new RuntimeException('Synthetic readback loss');}}
    $body=$nativeExchange($origin,$command,$parameters,$timeout);
    if($command==='contactAdd'&&$afterReply){$work=$afterReply;$afterReply=null;$work($body);}
    return $body;
};
$makeProfiles=static function()use($binding,$claims,$clock,$grants,$profileExchange):RegistrationProfiles {
    $ops=new ProfileContactOperations($binding,$claims,$clock,$grants,$profileExchange);
    return new RegistrationProfiles($binding,$ops);
};
$context=static fn()=>new RequestContext($binding,RequestOrigin::Background,$clock->now()->modify('+240 seconds'),new RequestBudget(12),$clock);
$claim=static function(string $name)use($nsNew,$claims):Operation {
    $op=$nsNew(placeholderComFixtureName($name));$op->update(['payload'=>$op->payload+['nameservers'=>['ns1.provider.example','ns2.provider.example'],'privacy'=>false]]);
    return $claims->claim($op->id)[0];
};
$refuse=static function(callable $work):void {try{$work();throw new LogicException('Expected held profile');}catch(WriteHeld){}};
foreach(['ok','unsent','lost','readfail','cap'] as $case){
    $mode=$case;$op=$claim('profile-'.$case.'-placeholder.com');$money=$nativeMoney();$before=$writes;$grants->cap=$case==='cap';
    $profiles=$makeProfiles();
    if($case==='ok'){$profiles->prepare($op,$context());}else{$refuse(fn()=>$profiles->prepare($op,$context()));}
    $row=$op->fresh();
    same(match($case){'ok'=>'verified','unsent'=>'unsent','lost'=>'uncertain','readfail'=>'created','cap'=>'ready'},$row->contact_step['state'],'Durable profile outcome');
    same(1,Operation::where('domain_id',$op->domain_id)->count(),'No domain-operation child rows');same(false,$op->fresh()->acquisitionAttemptFacts()?->sealed(),'Profile work cannot seal a purchase');
    same($money,$nativeMoney(),'Profile work preserves native money and jobs');
    same(in_array($case,['unsent','cap'],true)?0:1,$writes-$before,'One creation or proven zero physical mutation');
    if($case==='ok'){
        $op->update(['safe_code'=>'synthetic_stale']);expect($makeProfiles()->hasProof($op),'Stale parent save cannot erase the verified step');
        $op->update(['safe_code'=>null]);$profiles=$makeProfiles();expect($profiles->hasProof($op),'Reconstructed worker resolves durable handle');$readCount=$reads;$profiles->prepare($op,$context());same($readCount,$reads,'Fresh verified proof needs no extra read');
        $clock->instant=$clock->now()->modify('+121 seconds');$profiles=$makeProfiles();expect(!$profiles->hasProof($op),'Stale proof cannot authorize purchase');
        $profiles->prepare($op,$context());same($readCount+1,$reads,'Expired proof refreshes by exact ID only');same($before+1,$writes,'Refresh never creates another contact');
        $raw=$row->fresh()->getRawOriginal('contact_step');expect(!str_contains($raw,'provider_id')&&!str_contains($raw,'observed_at')&&!isset($row->toArray()['contact_step']),'Profile identity/evidence encrypted and hidden');
        commerceReject(fn()=>$row->update(['contact_step'=>['state'=>'ready']]));$row->refresh();commerceReject(fn()=>$row->delete());
        commerceReject(fn()=>$row->update(['contact_step'=>array_replace($row->contact_step,['provider_id'=>'999999'])]));
        $row->refresh();commerceReject(fn()=>$row->update(['profile_fingerprint'=>null]));
        $other=clone $op;$other->payload=[...$op->payload,'privacy'=>true];expect(!$profiles->hasProof($other),'Payload cannot adopt another profile proof');
        $other=clone $op;$other->server_id++;expect(!$profiles->hasProof($other),'Another server cannot adopt the retained handle');
        $other=clone $op;$other->account_fingerprint=str_repeat('0',64);expect(!$profiles->hasProof($other),'Another account cannot adopt the retained handle');
        $other=clone $op;$other->registrar_key='enom';expect(!$profiles->hasProof($other),'Another registrar cannot adopt the retained handle');
        $clock->instant=$clock->now()->modify('-121 seconds');
    }elseif($case==='readfail'){
        $mode='ok';$profiles=$makeProfiles();$profiles->prepare($op,$context());same('verified',$row->fresh()->contact_step['state'],'Restart resumes known ID readback');same($before+1,$writes,'Restart does not repeat creation');
    }elseif($case==='cap'){
        $grants->cap=false;$mode='ok';$makeProfiles()->prepare($op,$context());same('verified',$row->fresh()->contact_step['state'],'Unsealed local reservation refusal can be freshly admitted');
    }else{
        $mode='ok';$refuse(fn()=>$makeProfiles()->prepare($op,$context()));same($before+($case==='lost'?1:0),$writes,'Terminal creation attempt never replays');
        same($case==='lost'?'unknown':'definitely_unsent',$row->contact_step['execution'],'No response is not local unsent proof');
    }
}
// A valid reply is available to worker A; B expires its seal before A saves the ID.
$op=$claim('profile-late-reply-placeholder.com');$mode='ok';$before=$writes;$money=$nativeMoney();
$afterReply=static function(string $body)use($op,$clock,$grants,$binding,$claims,$profileExchange,$context,$refuse):void {
    $reply=json_decode($body,true,24,JSON_THROW_ON_ERROR);
    same(300,(int)$reply['reply']['code'],'Original worker already has a valid creation reply');
    expect(isset($reply['reply']['contact_id']),'Returned identity exists before competing worker runs');
    $clock->instant=$clock->now()->modify('+31 seconds');
    $other=clone $grants;$other->active=null;$other->reserved=false;$other->consumed=false;
    $workerB=new ProfileContactOperations($binding,$claims,$clock,$other,$profileExchange);
    $refuse(fn()=>$workerB->prepare($op,$context()));
    same('uncertain',$op->fresh()->contact_step['state'],'Worker B expires the dispatched seal without replay');
};
$prepared=true;try{$makeProfiles()->prepare($op,$context());}catch(WriteHeld){$prepared=false;}
$row=$op->fresh();
expect(isset($row->contact_step['provider_id'],$row->contact_step['received_at']),'Late matching reply must retain its ID and receipt after seal expiry');
expect($prepared,'Current parent and exact readback can verify the retained late ID');
same(['verified','sealed','unknown'],[$row->contact_step['state'],$row->contact_step['seal'],$row->contact_step['execution']],'Late receipt retains original seal and uncertain classification evidence');
same($before+1,$writes,'Two workers create only one contact');same($money,$nativeMoney(),'Late receipt preserves native money');
$makeProfiles()->prepare($op,$context());same($before+1,$writes,'Reconstruction never replays late acknowledged creation');
$clock->instant=$clock->now()->modify('-31 seconds');
// Simulate a worker ending after committing its seal, before retaining any response identity.
$op=$claim('profile-sealed-placeholder.com');$grants->cap=true;$refuse(fn()=>$makeProfiles()->prepare($op,$context()));$grants->cap=false;
$row=$op->fresh();
$row->contact_step=[...$row->contact_step,'state'=>'sealed','seal'=>'sealed','send_state'=>'possibly_sent',
    'worker_key'=>bin2hex(random_bytes(16)),'lease_until'=>$clock->now()->modify('+30 seconds')->format(DATE_ATOM)];
DB::table('domains_operations')->where('id',$row->id)->update(['contact_step'=>$row->getAttributes()['contact_step']]);
$before=$writes;$refuse(fn()=>$makeProfiles()->prepare($op,$context()));same('sealed',$row->fresh()->contact_step['state'],'Other worker cannot classify an active send as its own unsent grant');
$clock->instant=$clock->now()->modify('+31 seconds');$refuse(fn()=>$makeProfiles()->prepare($op,$context()));
same('uncertain',$row->fresh()->contact_step['state'],'Expired worker without identity remains uncertain');same($before,$writes,'Worker expiry never authorizes another contactAdd');
$row->contact_step=[];DB::table('domains_operations')->where('id',$row->id)->update(['contact_step'=>$row->getAttributes()['contact_step']]);
commerceReject(fn()=>$makeProfiles()->prepare($op,$context()));same($before,$writes,'Unreadable retained step never becomes ready');
$clock->instant=$clock->now()->modify('-31 seconds');
// Proof lookup measures elapsed freshness; a wall-clock fall-back cannot extend old evidence.
$row=Operation::whereNotNull('profile_fingerprint')->firstOrFail();$op=$row->fresh();$saved=$clock->instant;
$beforeFallback=(new DateTimeImmutable('2026-11-01T08:59:00Z'))->setTimezone(new DateTimeZone('America/Los_Angeles'));
$row->contact_step=[...$row->contact_step,'observed_at'=>$beforeFallback->format(DATE_ATOM)];
DB::table('domains_operations')->where('id',$row->id)->update(['contact_step'=>$row->getAttributes()['contact_step']]);
$clock->instant=(new DateTimeImmutable('2026-11-01T09:01:01Z'))->setTimezone(new DateTimeZone('America/Los_Angeles'));
expect(!$makeProfiles()->hasProof($op),'Fall-back cannot extend the 120-second proof lifetime');
$row->contact_step=[...$row->contact_step,'observed_at'=>$clock->now()->format(DATE_ATOM)];
DB::table('domains_operations')->where('id',$row->id)->update(['contact_step'=>$row->getAttributes()['contact_step']]);
expect($makeProfiles()->hasProof($op),'A later absolute observation can have an earlier wall-clock hour');$clock->instant=$saved;
// Current parent authority is rechecked before allocating any profile ledger entry.
$op=$claim('profile-drift-placeholder.com');$op->fresh()->update(['policy'=>[...$op->policy,'synthetic_drift'=>true]]);
try{$makeProfiles()->prepare($op,$context());throw new LogicException('Expected parent authority refusal');}catch(\Paymenter\Extensions\Servers\Domains\Services\ProfileAuthorityMismatch){}
same(null,$op->fresh()->contact_step,'Stale parent cannot create a ledger authority');
// Duplicate acknowledgements with exact readback cannot claim the same provider identity.
$first=Operation::whereNotNull('profile_fingerprint')->firstOrFail();$providerId=$first->contact_step['provider_id'];
$registration->id=(int)$providerId-1;$duplicate=$claim('profile-duplicate-placeholder.com');$before=$writes;
$refuse(fn()=>$makeProfiles()->prepare($duplicate,$context()));
same(['created',null],[$duplicate->fresh()->contact_step['state'],$duplicate->fresh()->profile_fingerprint],'Duplicate provider identity cannot establish proof');
$refuse(fn()=>$makeProfiles()->prepare($duplicate,$context()));same($before+1,$writes,'Duplicate identity never authorizes another create');
$owner=commerceUser();$cart=commerceCart($owner);$name=placeholderComFixtureName('profile-other-owner-placeholder.com');
commerceAdd($cart,$nsProduct,$name);commerceCheckout($owner,$cart);
$op=\Paymenter\Extensions\Servers\Domains\Models\Domain::where('domain',$name)->sole()->operations()->sole();
DB::table('invoices')->where('id',$op->invoice_id)->update(['status'=>'paid']);
App\Models\InvoiceTransaction::create(['invoice_id'=>$op->invoice_id,'amount'=>$op->amount,'fee'=>'0.00','status'=>'succeeded']);
$op->update(['payload'=>$op->payload+['nameservers'=>['ns1.provider.example','ns2.provider.example'],'privacy'=>false]]);
$op=$claims->claim($op->id)[0];$registration->id=(int)$providerId-1;
$refuse(fn()=>$makeProfiles()->prepare($op,$context()));
same(null,$op->fresh()->profile_fingerprint,'Another owner cannot reserve the same ID');
commerceReject(fn()=>$owner->fresh()->delete());
$registration->id+=100;$next=$claim('profile-rotated-placeholder.com');$makeProfiles()->prepare($next,$context());
expect($next->fresh()->profile_fingerprint!==null,'New identity can be verified after a collision');
// Rotate only after acquisition, because APP_KEY also changes the credential acceptance stamp.
$encrypter=app('encrypter');$key=config('app.key');$rotatedKey=random_bytes(32);
$rotated=new Illuminate\Encryption\Encrypter($rotatedKey,config('app.cipher'));$rotated->previousKeys([$encrypter->getKey()]);
app()->instance('encrypter',$rotated);Illuminate\Database\Eloquent\Model::encryptUsing($rotated);config(['app.key'=>'base64:'.base64_encode($rotatedKey)]);
try {
    $retain=static fn(Operation $op,$id)=>DB::transaction(fn()=>ProfileContactOperations::retainId(Operation::whereKey($op->id)->lockForUpdate()->firstOrFail(),$binding,$id));
    $retain($first,$providerId);commerceReject(fn()=>$retain($duplicate,$providerId));
    same($first->profile_fingerprint,ProfileContactOperations::fingerprint($binding,$providerId),'Rotation preserves the retained index');
} finally {
    app()->instance('encrypter',$encrypter);Illuminate\Database\Eloquent\Model::encryptUsing($encrypter);config(['app.key'=>$key]);
}
Schema::table('domains_operations',static fn($t)=>$t->dropUnique('domains_operations_profile_u'));
try{\Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema::verify();throw new LogicException('Expected retained uniqueness refusal');}
catch(RuntimeException $e){expect(str_contains($e->getMessage(),'schema mismatch'),'Missing uniqueness fails retained verification');}
echo "Dedicated profile operations retain authority, creation outcomes and read-only recovery without domain child rows.\n";
$nativeSuccessful=true;
