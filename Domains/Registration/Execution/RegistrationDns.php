<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Execution;
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationProjection;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementEvidence;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\SavedReconciliation;
/** A DNS correction cannot undo registration. Keep money and contact problems separate. */
final class RegistrationDns
{
    /** The nameservers the order asked the registrar for: a transfer's are saved with the attempt that sent them. */
    public static function ordered(Operation $op): array
    { return $op->acquisitionAttempt()?->transferAdmission()['nameservers'] ?? $op->payload['nameservers'] ?? []; }
    public static function corrections(Operation $op,array $observed=[]): array
    {
        $sections=$observed;
        $attempt=$op->acquisitionAttempt();
        foreach([$attempt?->decision()['evidence']['corrections']??$attempt?->reply()['evidence']['corrections']??[],$attempt?->reply()['evidence']['evidence']['registration']['corrections']??[]] as $saved){
            array_push($sections,...(array_is_list($saved)?$saved:array_keys($saved)));
        }
        return array_values(array_unique($sections));
    }
    public static function pending(?Operation $op,Domain $d): bool
    {
        if(!$op || $op->action!=='register' || $op->state!=='succeeded'
            || !in_array('nameservers',self::corrections($op,SavedReconciliation::observedCorrections($op)),true)){return false;}
        try{
            $actual=ObservationProjection::nameservers($d);
            if($actual?->state!=='observed'||empty($op->payload['nameservers'])){return false;}
            $desired=$op->payload['nameservers'];$current=$actual->nameservers;sort($desired);sort($current);
            if($desired===$current){return false;}
        }catch(\Illuminate\Contracts\Encryption\DecryptException){return false;}
        // A later explicit customer or staff choice replaces the original registration's DNS intent.
        return !$d->operations()->where('id','>',$op->id)->where('action','nameservers')->where('state','succeeded')
            ->where('authority_generation',$d->authority_generation)->where('account_fingerprint',$d->account_fingerprint)->orderByDesc('id')->limit(100)->get()
            ->contains(fn($peer)=>!isset($peer->policy['management']['correction'])&&ManagementEvidence::resolved($peer,$d));
    }
    /** Whether the registrar's own nameservers answer for this domain: null while nobody read them, or when only some of them are the registrar's. */
    public static function registrarDns(Domain $d): ?bool
    {
        $actual=ObservationProjection::nameservers($d);if ($actual?->state!=='observed') { return null; }
        return self::delegation($d->registrar_key,$actual->nameservers);
    }
    public static function delegation(string $registrar,array $nameservers): ?bool
    {
        $uses=array_unique(array_map(fn($host)=>Profiles::of($registrar)?->hostsDns([$host])??false,$nameservers));
        return count($uses)===1?reset($uses):null;
    }
    /** Whether a new DS record would break the domain: the nameservers last read include one nobody signs. */
    public static function unsigned(Domain $d): bool
    {
        $actual=ObservationProjection::nameservers($d);
        return $actual?->state==='observed'&&(Profiles::of($d->registrar_key)?->unsigned($actual->nameservers)??false);
    }
}
