<?php
// Native registrar checklist; no registrar call. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/staff-tlds.php';
use Illuminate\Support\Facades\{Auth,DB};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Catalogue\OfferState;
extract(commerceFixture());tldPanel();Auth::login(staffUser(array_keys(Staff::permissions())));
$transfers=new ReflectionMethod(AccountChecklist::class,'transfers');
foreach(['enom','namesilo'] as $registrar){foreach(['test','live'] as $environment){
    $account=new Account(['server_id'=>999,'registrar_key'=>$registrar,'environment'=>$environment]);
    $row=$transfers->invoke(null,$account,null,false,static fn()=> 'Off');
    same('Transfers (Experimental)',$row['label'],$registrar.' '.$environment.' uses one canonical staff label');
}}
$a=Account::where('server_id',$tlds[0]->server_id)->sole();$t=$tlds[0];
Paymenter\Extensions\Servers\Domains\Models\Domain::create(['server_id'=>$a->server_id,'registrar_key'=>$a->registrar_key,'account_fingerprint'=>$a->account_fingerprint,'domain'=>'kept.example','sld'=>'kept','tld'=>'example','user_id'=>Auth::id(),'service_id'=>9999,'authority_generation'=>1,'status'=>'active','billing_managed'=>true]);
$paused=new ReflectionMethod(AccountChecklist::class,'paused');$cause='Turned off by staff. Review transfer readiness, then turn on when ready.';
$live=clone $a;$live->environment='live';
$row=$paused->invoke(null,$live,['label'=>AccountChecklist::TRANSFER_LABEL,'value'=>'Off','tone'=>null,'cause'=>$cause]);
same(null,$row['tone'],'A deliberate transfer Off stays neutral with managed domains');same($cause,$row['cause'],'No managed-domain attention warning is added');
$switch=new ReflectionMethod(AccountChecklist::class,'writeSwitch');$off=$switch->invoke(null,$a,AccountChecklist::TRANSFER_LABEL,'transfer',false,'Transfer help');same($cause,$off['cause'],'Actual switch Off cause matches the mock');same(null,$off['tone'],'The actual switch keeps Off neutral');$on=$switch->invoke(null,$a,AccountChecklist::TRANSFER_LABEL,'transfer',true,'Transfer help');same(null,$on['cause'],'The On switch needs no second line');
$nativeSuccessful=true;echo "Demo C activation UI passed.\n";
