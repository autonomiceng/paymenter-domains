<?php
// Reuses the genuine funded renewal and staff release; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$writer->guardAccount(new Paymenter\Extensions\Servers\Domains\Data\RequestContext($binding,
    Paymenter\Extensions\Servers\Domains\Data\RequestOrigin::Background,$clock->now()->modify('+25 seconds'),
    new Paymenter\Extensions\Servers\Domains\Data\RequestBudget(0),$clock));
$releaseGuard=static function()use($staff,$renewal,$clock,$user):void {
    $fresh=$renewal->fresh();if($fresh->state!=='held'){return;}
    Illuminate\Support\Facades\Auth::login($staff);
    $review=Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::class;
    $ticket=$review::ticket($staff->id,$fresh->domain_id,$fresh->id,'release',$review::stamp($fresh,$fresh->domain->fresh()),$clock);
    (new Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations($clock))->run($staff,$fresh->domain_id,$fresh->id,'release',$ticket,'Review account configuration');
    Illuminate\Support\Facades\Auth::login($user);
};
$runGuard=static function($case)use($releaseGuard,$engine,$writer,$renewal,&$writes){
    $releaseGuard();Illuminate\Support\Facades\Cache::flush();
    $result=$engine->run($renewal->id,$writer);
    if($result->state==='held'){
        $sent=$writes;
        same('held',$engine->run($renewal->id,$writer)->state,'Held account guard is not retried automatically');
        same($sent,$writes,'Held account refusal sends no paid request');
    }
    return $result;
};
// This account is locally enrolled; corrupt each credential authority independently instead.
$server=App\Models\Server::findOrFail($binding->serverId);
foreach(['domains_credentials','domains_verified_credentials',\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\LocalAccountEnrollment::KEY] as $key){
    $releaseGuard();$saved=$server->settings()->where('key',$key)->sole()->getRawOriginal();
    $financial=nativeFinancialSnapshot($renewal);$sent=$writes;$reads=$wire->calls;
    Illuminate\Support\Facades\DB::table('settings')->where('id',$saved['id'])->update(['value'=>'synthetic-invalid-ciphertext','encrypted'=>true]);
    try{
        same(false,$bindings->configurationAvailable($binding->serverId),'Corrupt local configuration is unavailable: '.$key);
        try{
            $writer->guardAccount(new Paymenter\Extensions\Servers\Domains\Data\RequestContext($binding,
                Paymenter\Extensions\Servers\Domains\Data\RequestOrigin::Background,$clock->now()->modify('+25 seconds'),
                new Paymenter\Extensions\Servers\Domains\Data\RequestBudget(0),$clock));
            expect(false,'Corrupt local configuration must refuse the account guard');
        }catch(\Paymenter\Extensions\Servers\Domains\Operations\WriteHeld $error){same('namesilo_account_guard',$error->reason,'Local configuration refuses through the typed account guard');}
        $held=$runGuard($key);
        same(['queued','renewal_acceptance_required'],[$held->state,$held->safe_code],'Renewal configuration refusal stays retryable before admission');
        expect(Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationAttempts::current((int)$held->id,Paymenter\Extensions\Servers\Domains\Operations\Authority\StepKey::renew())===null,'Unavailable local configuration creates no renewal admission');
        same($sent,$writes,'Local configuration refusal sends no paid request');same($reads,$wire->calls,'Local configuration refusal performs no provider reads');
        expect(\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt::of($held)->unsealed(),'Local configuration refusal creates no possible-send seal');
        same($financial,nativeFinancialSnapshot($renewal),'Local configuration refusal preserves native finance and holding state');
    }finally{Illuminate\Support\Facades\DB::table('settings')->where('id',$saved['id'])->update($saved);}
}
$releaseGuard();Illuminate\Support\Facades\Cache::flush();$wire->commands=[];
echo "NameSilo local configuration renewal refusals and staff release passed.\n";
