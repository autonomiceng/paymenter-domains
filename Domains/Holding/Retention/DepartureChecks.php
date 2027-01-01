<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Retention;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock,DnsReader};
use Paymenter\Extensions\Servers\Domains\Dns\{QuotaDnsReader,RegistryContext};
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\{PublicDnsQuota, PublicRegistryReader, RdapQuota};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationDns;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementNameservers;
use Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationProjection, ObservationRecords};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalOwnership;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{HoldingObservationWork, HoldingReadRetry};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
/** Read-only departure evidence. The existing holding queue owns the one automatic recheck. */
final class DepartureChecks
{
    public const PAUSED='Registrar changes paused while we check this domain.';
    public const REGISTRAR=['lock','forwarding','auth_code_email','contacts','contact_profile','nameservers','ds_add','ds_delete','glue_add','glue_update','glue_delete'];
    public function __construct(private DnsReader $dns,private Clock $clock,private ?\Closure $factory=null) {}
    public static function suspected(Domain $d): bool
    { return !$d->adoptionPending()&&in_array($d->status,Domain::REGISTERED,true)&&HoldingReadRetry::absent($d); }
    /** Kept departure reads for staff Activity, newest last. */
    public const READS=20;
    /** Called under holding locks after observation writers have saved the final result. $absent: this read itself found
     * the domain missing from our registrar account, so staff Activity lists it. */
    public static function capture(Domain $d,int $now,bool $absent=false): void
    {
        RenewalOwnership::review($d,$now);$p=$d->observation??[];
        if(!self::suspected($d)){if(isset($p['departure_check'])){unset($p['departure_check']);$d->update(['observation'=>$p]);}return;}
        $opened=($p['departure_check']['identity']??null)!==ObservationRecords::identity($d);
        if($opened){$p['departure_check']=['identity'=>ObservationRecords::identity($d),'at'=>$now,'rechecked'=>false];}
        // The read that opens the review is the registrar read; later absent reads are its rechecks.
        if($absent){$reads=is_array($p['departure_reads']??null)?$p['departure_reads']:[];$p['departure_reads']=array_slice([...$reads,['at'=>$now,'recheck'=>!$opened]],-self::READS);}
        if($opened||$absent){$d->update(['observation'=>$p]);}
        HoldingObservationWork::queueInitial($d,(new \DateTimeImmutable())->setTimestamp($now));
        HoldingObservationWork::idle(HoldingObservationWork::current($d),$now)->update(self::schedule($d,$now));
    }
    public static function schedule(Domain $d,int $now): array
    {
        $check=$d->observation['departure_check']??[];
        return !isset($check['registry'])?['safe_code'=>'departure_registry','due_at'=>$now]:
            ['safe_code'=>empty($check['rechecked'])?'departure_recheck':'domain_not_in_account','due_at'=>($check['at']??$now)+86400];
    }
    /** When the check began is saved data. If nobody can read it, the departure still needs a review. */
    public static function attention(Domain $d,int $now): array
    { try{$since=$d->observation['departure_check']['at']??$now;}catch(DecryptException){$since=$now;}
        return ['state'=>$now>=$since+172800?'delayed':'needs_review','expiry'=>$d->provider_expires_at?->format('Y-m-d')]; }
    public const DNS_SAVE_STOPPED='Your DNS changes were not saved. This domain has moved to another registrar.';
    public static function dnsNote(Domain $d): ?string
    {
        if (self::dnsStopped($d) !== null) {
            return 'Set up DNS at your new host.';
        }
        return match(self::dnsCase($d)){
            'registrar'=>"This domain uses our registrar's DNS. Its records stop when the transfer completes, so set up DNS at your new host first.",
            default=>null};
    }
    public static function dnsCase(Domain $d): ?string
    {
        if(!self::suspected($d)||ObservationProjection::nameservers($d)?->state!=='observed'){return null;}
        if(RegistrationDns::registrarDns($d)){return 'registrar';}
        return 'other';
    }
    /** The last read's nameservers when they are the site's own, so staff see them by name. Also read after a confirmed departure. */
    public static function ourHosts(Domain $d): ?array
    {
        $read=ObservationProjection::nameservers($d);
        return $read?->state==='observed'&&RecordFamilies::dnsHost($d,$read->nameservers)!=='other'?$read->nameservers:null;
    }
    /** The staff words for dnsCase(): a short title for the Nameservers row and a sentence for the DNS records row; none for our own nameservers. @return array{0:string,1:string}|null */
    public static function staffDnsCase(Domain $d): ?array
    {
        $product=Profiles::of($d->registrar_key)?->dnsName;
        return match(self::dnsCase($d)){
            'registrar'=>["Our registrar's DNS",($product?'On '.$product.', our':'On our')." registrar's DNS."],
            'other'=>self::ourHosts($d)===null?['Other nameservers','On other nameservers.']:null,
            default=>null};
    }
    /** The public registry's last answer lists a registrar other than this holding's: the transfer completed, so our
     * registrar no longer serves its DNS. No answer, no registrar listed (including a blank name) or a registrar we can't
     * name reads as false. */
    public static function registryListsOther(Domain $d): bool
    { return self::registryOther($d)===true; }
    /** The public registry's last answer still lists this holding's registrar, so no transfer shows there yet. */
    public static function registryListsOurs(Domain $d): bool
    { return self::registryOther($d)===false; }
    /** True when the registry's last answer lists another registrar, false when it lists ours, null when it can't say. */
    private static function registryOther(Domain $d): ?bool
    {
        $registry=$d->observation['departure_check']['registry']??null;
        $ours=Profiles::of($d->registrar_key)?->registryName;
        if(!is_array($registry)||($registry['result']??null)!=='facts'||!is_string($registry['registrar']??null)||$ours===null){return null;}
        $listed=(string)preg_replace('/[^a-z0-9]/','',strtolower($registry['registrar']));
        return $listed===''?null:!str_contains($listed,$ours);
    }
    /** Why DNS records can't be edited: the domain used our registrar's DNS and the registry lists another registrar, so
     * nothing serves those records (mock Decision 1). Null while they may still be served. */
    public static function dnsStopped(Domain $d): ?string
    {
        if(self::dnsCase($d)!=='registrar'||!self::registryListsOther($d)){return null;}
        return ManagementNameservers::registrar($d)." stopped serving them when the transfer completed, so they can't be edited.";
    }
    public function registry(Domain $seed): bool
    {
        OperationClaims::outside();$identity=ObservationRecords::identity($seed);$clock=fn()=>$this->clock->now()->getTimestamp();
        $pool=new PublicDnsQuota();$token=$pool->acquire($clock());if($token===null){return false;}
        try{
            $quota=new RdapQuota();$dns=new QuotaDnsReader($this->dns,$pool,$token,$clock);
            $reader=$this->factory?($this->factory)($dns):new PublicRegistryReader($dns);
            if(!\Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::room(45)){return false;}
            $context=new RegistryContext($clock,fn($url)=>$quota->reserve($url,$clock()),fn($url,$r)=>$quota->complete($url,$r,$clock()));
            $result=$reader->read($seed->domain,$context);if($dns->saturated||($result['reason']??null)==='deferred'){return false;}
            return FreshTransaction::run(function()use($seed,$identity,$result,$clock):bool{
                $d=HoldingLocks::take($seed)['domain'];if(ObservationRecords::identity($d)!==$identity){return false;}
                if(!self::suspected($d)){return true;}
                $p=$d->observation??[];$p['departure_check']??=['identity'=>$identity,'at'=>$clock(),'rechecked'=>false];
                $p['departure_check']['registry']=[...$result,'at'=>$clock()];$d->update(['observation'=>$p]);return true;
            });
        }finally{$pool->release($token);}
    }
}
