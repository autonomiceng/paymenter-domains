<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;
use Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol;
use Paymenter\Extensions\Servers\Domains\Data\PrivacyMode;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\SavedReconciliation;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationDns;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
/** Deterministic, nonfinancial corrections to frozen details. Sealed requests are only observed. */
final class CorrectionWork
{
    private static function privacy(\Paymenter\Extensions\Servers\Domains\Models\Operation $op,Domain $domain,ManagementProtocol $driver): array
    {
        $desired=$op->action==='transfer'?($op->acquisitionAttempt()?->transferAdmission()['privacy']??null):($op->payload['privacy']??false);
        return $desired===true && $driver->capabilities()->privacy===PrivacyMode::Free
            && \Paymenter\Extensions\Servers\Domains\Staff\Settings\SiteRules::allowsPrivacy($domain->registrar_key,$domain->tld)
            ? [['privacy_enable',[]]] : [];
    }
    public static function produce(Domain $seed,DomainManagement $engine,ManagementProtocol $driver): ?\Paymenter\Extensions\Servers\Domains\Models\Operation
    {
        OperationClaims::outside();$plan=FreshTransaction::run(function()use($seed,$driver):?array{
            $l=HoldingLocks::take($seed);$d=$l['domain'];
            $renewals=RenewalAttempt::loaded($l['operations']);
            foreach($l['operations'] as $original){
                // Unreadable renewal evidence contributes no observed corrections. The safe code can still require its own.
                $observed=$original->action==='renew' ? (($renewals[$original->id]??null)?->readProof()['observed_corrections']??[])
                    : ($original->acquisitionAttempt()?->reconciliation()['observed_corrections']??[]);
                $required=array_unique([...(in_array('provider_auto_renew_unconfirmed',[$original->safe_code,$original->policy['renewal_execution']['reason']??null],true)?['auto_renew']:[]),
                    ...RegistrationDns::corrections($original),
                    ...SavedReconciliation::observedCorrections($original),
                    ...$observed]);
                foreach($required as $section){
                    $inputs=match($section){
                        'auto_renew'=>[['auto_renew_off',[]]],
                        'nameservers'=>[['nameservers',['nameservers'=>RegistrationDns::ordered($original)]]],
                        'contacts'=>array_merge(...array_map(fn($role)=>array_map(fn($action)=>[$action,['role'=>$role,'contact'=>$original->payload['contacts'][$role]??[]]],$driver->contactCorrectionActions()),ContactDetails::ROLES)),
                        // Never turn off protection on the customer's behalf.
                        'privacy'=>self::privacy($original,$d,$driver),
                        default=>[],
                    };
                    foreach($inputs as $index=>[$action,$input]){
                        if(!ManagementCorrections::pending($l,$action,$original->operation_key)){continue;}
                        $nonce=hash('sha256','correction:'.$original->operation_key.':'.$section.':'.$index);
                        $existing=$l['operations']->firstWhere('operation_key','manage:'.$d->id.':'.$nonce);
                        if($existing){
                            if($existing->state==='rejected'||($existing->state==='succeeded'&&ManagementCorrections::resolvedFor($existing,$original,$d))){continue;}
                            return ['existing'=>$existing]; // Refusal/uncertainty never creates a second write.
                        }
                        // Missing frozen details stay unresolved, but cannot starve other proved corrections.
                        try{ManagementCorrections::require($l,$action,$driver->validate($action,$input,$d->domain),$original->operation_key);}
                        catch(\DomainException){continue;}
                        return compact('action','input','nonce','original')+['user'=>$l['user']];
                    }
                }
            }
            return null;
        });
        if(!$plan){return null;}
        try{return $plan['existing']??$engine->request($plan['user'],(int)$seed->id,$plan['action'],$plan['input'],$plan['nonce'],$driver,
            correction:$plan['original']->operation_key);}
        catch(ManagementDeferred){return null;}
    }
}
