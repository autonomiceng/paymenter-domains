<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Observation;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Services\{ObservationProjection,OwnedDomains};
/** Display evidence only. A failed primary lookup can coexist with an earlier or later incomplete discovery. */
final class ReadProjection
{
    public static function failure(Domain $d, array $job): array
    {
        [$failure,$hold,$family]=self::current($d);
        $time=static fn($at)=>is_int($at)?$at:strtotime($at??'');
        $current=$hold??$failure; $when=max($time($job['read_failed_at']??null),$time($current['at']??null));
        $read=self::cause($d,$job['read_code'],$job['read_cause']??null,($job['read_retry_at']??null)!==null);
        // ReadFailure::detail: a failed read's fixed cause as a staff line, or an unexpected error's class and place. A closed code adds nothing to the reason staff read.
        // A saved detail explains only the failure it was saved with: never a later read that failed for another code. A retryable family
        // hold is the same attempt as the read_failed work it becomes (HoldingReadRetry::result), whatever its own code.
        $same=($current['code']??null)===$job['read_code']||$hold!==null&&$job['read_code']==='read_failed'&&HoldingReadRetry::retryableHold($d);
        $error=$same?$current['detail']??null:null; $reason=HoldingReadRetry::reason($error,$d->registrar_key);
        return ['read_failed_at'=>$when?gmdate(DATE_ATOM,$when):null,'failed_family'=>$family,'read_cause'=>$read['reason'],'hold_reason'=>$hold['reason']??null,
            'primary'=>$failure!==null&&$hold===null,'read_error'=>is_string($error)&&$reason===null?$error:null,'read_reason'=>$reason,'failure_code'=>$read['code']];
    }
    /** What failed and the one reason every reader gets for it, staff and customers alike (P-STA-7), from saved data and the work's own code and
     * cause (HoldingReadRetry). It carries no time. $retries: the work reads again daily by itself, so it did not stop.
     * @return array{code:?string,reason:?string} */
    public static function cause(Domain $d, ?string $workCode, ?string $workCause, bool $retries): array
    {
        [$failure,$hold,$family]=self::current($d); $code=($hold??$failure)['code']??$workCode;
        $reason=match(true) {
            $workCode&&!in_array($workCode,['records_incomplete','read_failed','read_deadline','read_no_evidence','read_exception'],true)=>$workCause,
            $family!==null&&$retries=>"Couldn't read ".self::family($family).' from the registrar.',
            $family!==null=>'The check stopped at '.self::family($family).'.',
            $code==='read_deadline'=>'The registrar read timed out.',
            $code==='read_failed'||$failure!==null&&$hold===null=>'The registrar read failed.',
            $hold!==null=>'The registrar read didn’t finish.',
            default=>$workCause,
        };
        return ['code'=>is_string($code)?$code:null,'reason'=>$reason];
    }
    /** This identity's primary read failure, the record hold when it is newer, and the family that hold failed at.
     * @return array{0:?array,1:?array,2:?string} */
    private static function current(Domain $d): array
    {
        $failure=$d->observation['record_failure']??null;
        if (($failure['identity']??null)!==ObservationRecords::identity($d)) { $failure=null; }
        $hold=ObservationRecords::held($d)?$d->observation['record_hold']:null;
        $time=static fn($at)=>is_int($at)?$at:strtotime($at??'');
        if ($failure && (!$hold || $time($failure['at']??null)>=$time($hold['at']??null))) { $hold=null; }
        return [$failure,$hold,$hold['family']??(($hold['reason']??null)==='glue_unavailable'?'glue':null)];
    }
    public static function family(string $kind): string
    {
        if (in_array($kind,['nameservers','contacts'],true)) { return $kind; }
        return match($kind) { 'srv'=>'SRV records','ds'=>'DNSSEC records','glue'=>'glue records',
            'flags'=>'lock, auto-renew and privacy settings','dns'=>'DNS records',default=>'the domain records' };
    }
    /** The proof for each value travels with its time. A partial discovery advances only the facts it returned. */
    public static function confirmed(Domain $d, \DateTimeImmutable $now, ?array $reads=null): array
    {
        $batch=ObservationRecords::current($d,$now); $proof=[];
        $keep=static function(string $kind, mixed $value, ?string $at, ?int $sequence=null) use (&$proof): void {
            if ($value===null||!$at||!strtotime($at)) { return; }
            $old=$proof[$kind]??null;
            if ($old && ($sequence!==null&&isset($old['sequence'])?$sequence<=$old['sequence']:strtotime($at)<strtotime($old['at']))) { return; }
            $proof[$kind]=compact('value','at','sequence');
        };
        $owner=static fn(array $facts)=>OwnedDomains::owner($facts['contacts']??[]);
        foreach ([...($batch['families']??[]),...($batch['settings']??[])] as $kind=>$row) {
            $complete=($row['state']??null)==='complete';
            $good=$complete?$row:($row['last_good']??[]);
            $at=$good['at']??($complete?$batch['at']:null); $facts=$good['facts']??[];
            $value=match($kind) {
                'nameservers'=>($facts['nameservers']??[])?:null,'contacts'=>$owner($facts),
                'flags'=>array_filter($facts,'is_bool')?:null, default=>$good['records']??null,
            };
            $keep($kind,$value,$at,$complete?$batch['sequence']:null);
            if ($kind==='contacts'&&!$complete) { $keep($kind,$owner($row['facts']??[]),$row['at']??$batch['at']); }
            if ($kind==='flags') { foreach ([$good,$row] as $source) {
                foreach (array_filter($source['facts']??[],'is_bool') as $key=>$flag) { $keep($key,$flag,$source['at']??$batch['at']); }
            } }
        }
        $ns=ObservationProjection::nameservers($d);
        if ($ns?->state==='observed') { $keep('nameservers',$ns->nameservers,$ns->at); }
        $snapshot=$d->observation['facts']??[];
        if (ObservationProjection::matches($d,$snapshot)) {
            foreach (['auto_renew','locked','privacy'] as $key) { $keep($key,$snapshot[$key]??null,$snapshot['at']??null); }
        }
        foreach (['lock'=>'locked','privacy'=>'privacy'] as $section=>$key) {
            $saved=$d->observation['sections'][$section]??[];
            if (!ObservationProjection::matches($d,$saved)) { continue; }
            $facts=$saved['facts']??[];
            $keep($key,$key==='locked'?($facts['locked']??null):($facts['privacy']['enabled']??$facts['enabled']??null),$saved['at']??null);
        }
        $list=$proof['glue']??null; $hosts=array_map(fn($ip)=>['ip'=>$ip,'at'=>$list['at']],$list['value']??[]);
        $glue=$batch['families']['glue']??[];
        $checked=($glue['state']??null)==='partial'&&RegistrarRegistry::namedGlue($d->registrar_key)?array_flip($glue['checked']??[]):[];
        foreach (array_intersect_key($glue['records']??[],$checked) as $host=>$ip) { $hosts[$host]=['ip'=>$ip,'at'=>$glue['at']??$batch['at']]; }
        foreach ($reads??ObservationProjection::confirmedReads($d,display:true)[0] as ['op'=>$op,'read'=>$read]) {
            if (($read['confirmed']??true)!==true) { continue; }
            $facts=$read['facts']; $at=$read['at']; $seq=$read['sequence']??null;
            $kind=match($op->action) { 'ds_add','ds_delete'=>'ds', 'glue_add','glue_delete','glue_update'=>'glue',default=>$op->action };
            if ($kind==='contacts'&&in_array($op->payload['role']??null,['registrant','all'],true)) { $keep($kind,$owner($facts),$at,$seq); }
            if (in_array($kind,['dns','srv','ds'],true)) { $keep($kind,$facts['sequence_preimage']['records']??$facts['records']??null,$at,$seq); }
            if ($kind==='auto_renew_off') { $keep('auto_renew',$facts['auto_renew']??null,$at,$seq); }
            if ($kind==='glue'&&isset($facts['host'])) {
                $prior=isset($checked[$facts['host']])?$batch:$list;
                if (isset($prior['sequence'],$seq)?$seq<=$prior['sequence']:strtotime($at)<strtotime($prior['at']??'')) { continue; }
                if (isset($facts['ip'])) { $hosts[$facts['host']]=['ip'=>$facts['ip'],'at'=>$at]; } else { unset($hosts[$facts['host']]); $removed=$at; }
            }
        }
        if ($hosts||$list) { $proof['glue']=['value'=>$hosts,'at'=>$list['at']??null,'removed'=>$removed??null]; }
        return $proof;
    }
}
