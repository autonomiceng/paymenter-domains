<?php
// Namespace cURL fakes: no sockets, synthetic replies only.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\AcquisitionAttempt;
use Paymenter\Extensions\Servers\Domains\Services\LiveReservations;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationAttempts,StepKey};
// When a renewal or purchase seal commits, its unspent attempt must find the durable reservation; that attempt's full
// token is kept for its one physical send, which uses it up. A retry's seal keeps its own token.
$GLOBALS['nsSealChecks']=[];
$nsStep=static fn(Operation $op):?StepKey=>$op->action==='renew'?StepKey::renew():AcquisitionAttempt::key($op->action);
Operation::updated(static function(Operation $op)use($nsStep):void {
    if((int)$op->id!==($GLOBALS['nsOperation']??null)||!($step=$nsStep($op))){return;}
    \Illuminate\Support\Facades\DB::afterCommit(static function()use($op,$step):void{
        $facts=OperationAttempts::current((int)$op->id,$step);
        if(!$facts?->sealed()||$facts->released||$facts->grantConsumedAt!==null||array_key_exists($facts->token->attemptId,$GLOBALS['nsSealChecks'])){return;}
        expect($GLOBALS['nsTransport']->reservation->unconsumed((int)$op->id),'Exact durable reservation must exist when the engine seal commits');
        $GLOBALS['nsSealChecks'][$facts->token->attemptId]=$facts->token;
    });
});
function curl_init(): object {return new \stdClass;}
function curl_setopt_array($h,array $options): bool {$GLOBALS['nsOptions']=array_replace($GLOBALS['nsOptions']??[],$options);return true;}
function curl_exec($h): bool {
    $url=$GLOBALS['nsOptions'][CURLOPT_URL];parse_str(parse_url($url,PHP_URL_QUERY),$p);unset($p['key'],$p['version'],$p['type']);
    $cmd=basename(parse_url($url,PHP_URL_PATH));$GLOBALS['nsPhysical'][]=$cmd;
    $GLOBALS['nsOrigin']='https://ote.namesilo.com/'.basename(dirname(parse_url($url,PHP_URL_PATH))); // The route sent, for the test exchange to check.
    if(AdmittedTransport::feature($cmd)!=='catalogue'){
        $op=Operation::findOrFail($GLOBALS['nsOperation']);$renewal=$op->action==='renew'?\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt::of($op):null;
        $purchase=AcquisitionAttempt::key($op->action)!==null;
        same(true,$renewal?$renewal->sealed():($purchase?$op->acquisitionAttempt()?->sealed():$op->managementAttempt()?->sealed()),'Durable engine seal precedes physical send');
        if($renewal||$purchase){$current=OperationAttempts::current((int)$op->id,$renewal?StepKey::renew():AcquisitionAttempt::key($op->action));
            $kept=$current?($GLOBALS['nsSealChecks'][$current->token->attemptId]??null):null;
            if($current){unset($GLOBALS['nsSealChecks'][$current->token->attemptId]);}
            same([true,true,$current?get_object_vars($current->token):'a current attempt'],[$current?->sealed(),$current?->grantConsumedAt!==null,$kept?get_object_vars($kept):null],
                'The send spends the grant of the current sealed attempt whose seal found its reservation, once');}
        expect($renewal?$renewal->sentAt()!==null:($purchase?$op->acquisitionAttempt()?->sentAt()!==null:$op->managementAttempt()?->sealedAt()!==null),'Dispatch marker precedes physical send');
        same(false,$GLOBALS['nsTransport']->reservation->unconsumed((int)$op->id),'Exact grant consumed at physical handoff');
        if($op->funding_basis==='paid_invoice'){$funded = $op->action === 'renew' ? $renewal?->funded($op) : ($op->acquisitionAttempt()?->sealFunding() !== null);
            expect($funded,'Native funding sealed before paid send');}
        same('https://www.namesilo.com/apibatch/'.$cmd,strtok($url,'?'),'Fixed Live batch mutation route');
    }
    $body=($GLOBALS['nsReply'])($cmd,$p);
    return ($GLOBALS['nsOptions'][CURLOPT_WRITEFUNCTION])($h,$body)===strlen($body);
}
function curl_getinfo($h,int $option): int {return 200;}
function curl_close($h): void {}
function nsWriteTransport($binding,$clock): AdmittedTransport {
    app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
    $a=Account::where('server_id',$binding->serverId)->sole();$GLOBALS['nsAccountKey']='domains.namesilo_live.accounts.'.$a->stable_identity;
    config(['domains.namesilo_live.site'=>rtrim((string)config('app.url'),'/'),$GLOBALS['nsAccountKey']=>[
        'fingerprint'=>$binding->fingerprint,'daily_call_cap'=>1000,'daily_spend_limit_usd'=>'1000.00','currency'=>'USD','balance_funding'=>true],
        'domains.namesilo_live.catalogue'=>true,'domains.namesilo_live.renewal'=>true,'domains.namesilo_live.management'=>true,'domains.provider_send_guard'=>null]);
    $GLOBALS['nsPhysical']=[];
    return $GLOBALS['nsTransport']=new AdmittedTransport($binding,static fn(bool $write)=>['api_key'=>'placeholder-api-key']);
}
function nsUsage($binding): array {return (new LiveReservations(new NameSiloLiveReservationPolicy))->usage($binding);}
